<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\Models\NfeEvento;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\DTO\RespostaSefaz;
use App\NotaFiscal\Exceptions\NfeGatewayException;
use App\NotaFiscal\Services\NfeXmlStorage;
use App\NotaFiscal\Support\RegraCancelamentoNfe;
use App\NotaFiscal\Support\RejeicoesSefaz;
use Illuminate\Support\Facades\DB;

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

    public const CODIGOS_CONFIRMADOS = ['101', RejeicoesSefaz::CANCELAMENTO_HOMOLOGADO, '151', '155', RejeicoesSefaz::NFE_JA_CANCELADA];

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

        $evento = DB::transaction(function () use ($nfe, $justificativa, $userId): NfeEvento {
            $nota = Nfe::query()->lockForUpdate()->findOrFail($nfe->id);
            abort_unless($nota->status === NfeStatus::Autorizada, 409, 'A nota não está mais autorizada.');
            abort_if($nota->eventos()->where('tipo', NfeEvento::TIPO_CANCELAMENTO)
                ->where('status', NfeEvento::STATUS_PENDENTE)->exists(), 409, 'Já existe um cancelamento pendente de confirmação.');

            return $nota->eventos()->create([
                'tipo' => NfeEvento::TIPO_CANCELAMENTO,
                'sequencia' => 1,
                'texto' => $justificativa,
                'status' => NfeEvento::STATUS_PENDENTE,
                'user_id' => $userId,
            ]);
        });

        $resposta = $this->gateway->cancelar(
            $nfe->emitenteFiscal(),
            (string) $nfe->chave_acesso,
            $justificativa,
            (string) $nfe->protocolo,
        );

        $status = match (true) {
            in_array($resposta->codigo, self::CODIGOS_CONFIRMADOS, true) => NfeEvento::STATUS_REGISTRADO,
            $resposta->codigo === '136' => NfeEvento::STATUS_PENDENTE,
            default => NfeEvento::STATUS_RECUSADO,
        };
        $caminho = $resposta->xmlBruto !== null
            ? $this->armazenamento->guardarEvento($nfe, 'cancelamento', 1, $resposta->xmlBruto)
            : null;

        DB::transaction(function () use ($evento, $status, $resposta, $caminho, $nfe): void {
            $evento->update([
                'status' => $status,
                'protocolo' => $resposta->protocolo,
                'codigo_retorno' => $resposta->codigo,
                'motivo_retorno' => $resposta->motivo,
                'motivo_amigavel' => $status === NfeEvento::STATUS_REGISTRADO ? null : $resposta->motivoAmigavel(),
                'xml_path' => $caminho,
            ]);

            if ($status === NfeEvento::STATUS_REGISTRADO) {
                $nfe->update([
                    'status' => NfeStatus::Cancelada,
                    'cancelada_em' => now(),
                ]);
            }
        });

        return $evento->fresh();
    }

    public function confirmarPorConsulta(Nfe $nota, RespostaSefaz $consulta): void
    {
        if ($consulta->chave !== $nota->chave_acesso || ! in_array($consulta->codigo, ['101', '151'], true)) {
            return;
        }

        DB::transaction(function () use ($nota, $consulta): void {
            $origem = Nfe::query()->lockForUpdate()->findOrFail($nota->id);
            $pendente = $origem->eventos()->where('tipo', NfeEvento::TIPO_CANCELAMENTO)
                ->where('status', NfeEvento::STATUS_PENDENTE)->latest('id')->first();
            if ($pendente === null || $origem->status !== NfeStatus::Autorizada) {
                return;
            }

            $pendente->update([
                'status' => NfeEvento::STATUS_REGISTRADO,
                'codigo_retorno' => $consulta->codigo,
                'motivo_retorno' => $consulta->motivo,
                'motivo_amigavel' => null,
            ]);
            $origem->update(['status' => NfeStatus::Cancelada, 'cancelada_em' => now()]);
        });
    }
}
