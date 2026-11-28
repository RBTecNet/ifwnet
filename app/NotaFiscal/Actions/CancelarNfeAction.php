<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\Models\NfeEvento;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\Exceptions\NfeGatewayException;
use App\NotaFiscal\Services\NfeXmlStorage;
use App\NotaFiscal\Support\RegraCancelamentoNfe;
use App\NotaFiscal\Support\RejeicoesSefaz;

/**
 * Cancela uma nota junto a Receita.
 *
 * Cancelar nao e apagar: a nota continua existindo, agora com um evento de cancelamento colado
 * nela. Por isso a tentativa fica registrada mesmo quando a Receita recusa.
 */
class CancelarNfeAction
{
    /** A SEFAZ exige justificativa com no minimo 15 caracteres. */
    public const MINIMO_JUSTIFICATIVA = 15;

    public function __construct(
        private readonly NfeGatewayContract $gateway,
        private readonly NfeXmlStorage $armazenamento,
        private readonly RegraCancelamentoNfe $regraCancelamento,
    ) {}

    public function execute(Nfe $nfe, string $justificativa, ?int $userId = null): NfeEvento
    {
        if ($motivo = $this->regraCancelamento->motivoBloqueio($nfe)) {
            throw new NfeGatewayException($motivo);
        }
        if ($nfe->status !== NfeStatus::Autorizada) {
            throw new NfeGatewayException('Só é possível cancelar uma nota que foi autorizada.');
        }

        $justificativa = trim($justificativa);

        if (mb_strlen($justificativa) < self::MINIMO_JUSTIFICATIVA) {
            throw new NfeGatewayException(
                sprintf('Explique o motivo do cancelamento com pelo menos %d letras.', self::MINIMO_JUSTIFICATIVA),
            );
        }

        if (blank($nfe->chave_acesso) || blank($nfe->protocolo)) {
            throw new NfeGatewayException('Esta nota não tem os dados da autorização e não pode ser cancelada.');
        }

        $evento = $nfe->eventos()->create([
            'tipo' => NfeEvento::TIPO_CANCELAMENTO,
            'sequencia' => 1,
            'texto' => $justificativa,
            'status' => NfeEvento::STATUS_PENDENTE,
            'user_id' => $userId,
        ]);

        $resposta = $this->gateway->cancelar(
            $nfe->emitenteFiscal(),
            (string) $nfe->chave_acesso,
            $justificativa,
            (string) $nfe->protocolo,
        );

        $registrado = in_array($resposta->codigo, [
            RejeicoesSefaz::CANCELAMENTO_HOMOLOGADO,
            RejeicoesSefaz::EVENTO_REGISTRADO_VINCULADO,
            '151', '155',
            /** A Receita avisa que ja estava cancelada: para o usuario, o efeito e o mesmo. */
            RejeicoesSefaz::NFE_JA_CANCELADA,
        ], true);

        $evento->update([
            'status' => $registrado ? NfeEvento::STATUS_REGISTRADO : NfeEvento::STATUS_RECUSADO,
            'protocolo' => $resposta->protocolo,
            'codigo_retorno' => $resposta->codigo,
            'motivo_retorno' => $resposta->motivo,
            'motivo_amigavel' => $registrado ? null : $resposta->motivoAmigavel(),
            'xml_path' => $resposta->xmlBruto !== null
                ? $this->armazenamento->guardarEvento($nfe, 'cancelamento', 1, $resposta->xmlBruto)
                : null,
        ]);

        if ($registrado) {
            $nfe->update([
                'status' => NfeStatus::Cancelada,
                'cancelada_em' => now(),
            ]);
        }

        return $evento->fresh();
    }
}
