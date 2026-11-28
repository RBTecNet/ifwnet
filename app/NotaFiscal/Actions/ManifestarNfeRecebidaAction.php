<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\ManifestacaoDestinatario;
use App\Models\NfeRecebida;
use App\Models\NfeRecebidaEvento;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\Exceptions\NfeGatewayException;
use App\NotaFiscal\Support\RejeicoesSefaz;

/**
 * Responde a Receita sobre uma nota emitida contra a empresa.
 *
 * Uma resposta definitiva (confirmar, desconhecer, nao realizada) NAO pode ser trocada depois —
 * por isso o sistema recusa reescreve-la, mesmo que a tela peca.
 */
class ManifestarNfeRecebidaAction
{
    public const MINIMO_JUSTIFICATIVA = 15;

    public function __construct(private readonly NfeGatewayContract $gateway) {}

    public function execute(
        NfeRecebida $recebida,
        ManifestacaoDestinatario $manifestacao,
        string $justificativa = '',
        ?int $userId = null,
    ): NfeRecebida {
        if (blank($recebida->chave_acesso)) {
            throw new NfeGatewayException('Esta nota não tem chave de acesso e não pode ser respondida.');
        }

        if (! $recebida->podeManifestar()) {
            throw new NfeGatewayException(
                'Esta nota já recebeu uma resposta definitiva e ela não pode ser trocada.',
            );
        }

        $justificativa = trim($justificativa);

        if ($manifestacao->exigeJustificativa() && mb_strlen($justificativa) < self::MINIMO_JUSTIFICATIVA) {
            throw new NfeGatewayException(
                sprintf('Explique o motivo com pelo menos %d letras.', self::MINIMO_JUSTIFICATIVA),
            );
        }

        $resposta = $this->gateway->manifestar(
            $recebida->cedente,
            (string) $recebida->chave_acesso,
            $manifestacao,
            $justificativa,
        );

        $registrado = in_array($resposta->codigo, [
            RejeicoesSefaz::CANCELAMENTO_HOMOLOGADO,
            RejeicoesSefaz::EVENTO_REGISTRADO_VINCULADO,
        ], true);

        NfeRecebidaEvento::query()->create([
            'nfe_recebida_id' => $recebida->id,
            'tipo' => $manifestacao->value,
            'descricao' => $manifestacao->label(),
            'protocolo' => $resposta->protocolo,
            'codigo_retorno' => $resposta->codigo,
            'motivo_retorno' => $resposta->motivo,
            'user_id' => $userId,
        ]);

        if (! $registrado) {
            throw new NfeGatewayException($resposta->motivoAmigavel());
        }

        $recebida->update([
            'manifestacao' => $manifestacao,
            'manifestada_em' => now(),
        ]);

        return $recebida->fresh();
    }
}
