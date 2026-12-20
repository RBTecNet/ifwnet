<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\AmbienteNfe;
use App\Models\Cedente;
use App\Models\Nfe;
use App\Models\NfeInutilizacao;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\Exceptions\NfeGatewayException;
use App\NotaFiscal\Support\RejeicoesSefaz;

/**
 * Avisa a Receita que uma faixa de numeros nunca virou nota.
 *
 * A numeracao das notas precisa ser continua. Quando um numero se perde (por exemplo, uma nota
 * abandonada), a Receita cobra explicacao — e inutilizar e a explicacao.
 *
 * Nunca inutilizamos um numero que ja pertence a uma nota existente: isso apagaria do mapa uma
 * nota que a Receita ja conhece.
 */
class InutilizarNumeracaoAction
{
    public const MINIMO_JUSTIFICATIVA = 15;

    public function __construct(private readonly NfeGatewayContract $gateway) {}

    public function execute(
        Cedente $cedente,
        AmbienteNfe $ambiente,
        int $serie,
        int $numeroInicial,
        int $numeroFinal,
        string $justificativa,
        ?int $userId = null,
    ): NfeInutilizacao {
        $justificativa = trim($justificativa);

        if (mb_strlen($justificativa) < self::MINIMO_JUSTIFICATIVA) {
            throw new NfeGatewayException(
                sprintf('Explique o motivo com pelo menos %d letras.', self::MINIMO_JUSTIFICATIVA),
            );
        }

        if ($numeroInicial > $numeroFinal) {
            throw new NfeGatewayException('O número inicial não pode ser maior que o final.');
        }

        $emUso = Nfe::query()
            ->where('cedente_id', $cedente->id)
            ->where('ambiente', $ambiente->value)
            ->where('modelo', $cedente->modeloNfe)
            ->where('serie', $serie)
            ->whereBetween('numero', [$numeroInicial, $numeroFinal])
            ->exists();

        if ($emUso) {
            throw new NfeGatewayException(
                'Existe nota emitida dentro dessa faixa de números. Só é possível inutilizar números que nunca viraram nota.',
            );
        }

        $inutilizacao = NfeInutilizacao::query()->create([
            'cedente_id' => $cedente->id,
            'ambiente' => $ambiente,
            'modelo' => $cedente->modeloNfe,
            'serie' => $serie,
            'numero_inicial' => $numeroInicial,
            'numero_final' => $numeroFinal,
            'justificativa' => $justificativa,
            'status' => NfeInutilizacao::STATUS_PENDENTE,
            'user_id' => $userId,
        ]);

        $resposta = $this->gateway->inutilizar($cedente, $serie, $numeroInicial, $numeroFinal, $justificativa);

        $homologada = $resposta->codigo === RejeicoesSefaz::INUTILIZACAO_HOMOLOGADA;

        $inutilizacao->update([
            'status' => $homologada ? NfeInutilizacao::STATUS_REGISTRADA : NfeInutilizacao::STATUS_RECUSADA,
            'protocolo' => $resposta->protocolo,
            'codigo_retorno' => $resposta->codigo,
            'motivo_retorno' => $resposta->motivo,
            'motivo_amigavel' => $homologada ? null : $resposta->motivoAmigavel(),
        ]);

        return $inutilizacao->fresh();
    }
}
