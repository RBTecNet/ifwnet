<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\Services\NfeXmlStorage;
use NFePHP\NFe\Complements;

/**
 * Busca o resultado de uma nota que a SEFAZ recebeu mas ainda nao respondeu.
 *
 * Quando a Receita esta congestionada ela devolve so um recibo e manda voltar depois. Sem esta
 * consulta, a nota ficaria eternamente "enviando" — e, pior, alguem poderia achar que ela falhou
 * e emitir outra.
 */
class ConsultarReciboNfeAction
{
    public function __construct(
        private readonly NfeGatewayContract $gateway,
        private readonly NfeXmlStorage $armazenamento,
    ) {}

    public function execute(Nfe $nfe): Nfe
    {
        if ($nfe->status === NfeStatus::Cancelada || blank($nfe->recibo)) {
            return $nfe;
        }

        $resposta = $this->gateway->consultarRecibo($nfe->emitenteFiscal(), (string) $nfe->recibo);

        /** Ainda processando: deixa como esta e tenta de novo no proximo ciclo. */
        if ($resposta->aguardandoProcessamento()) {
            return $nfe;
        }

        if ($resposta->autorizada()) {
            $nfe->update([
                'status' => NfeStatus::Autorizada,
                'chave_acesso' => $resposta->chave,
                'protocolo' => $resposta->protocolo,
                'codigo_retorno' => $resposta->codigo,
                'motivo_retorno' => $resposta->motivo,
                'motivo_amigavel' => null,
                'autorizada_em' => now(),
            ]);

            $nfe->refresh();

            if ($resposta->xmlProtocolado !== null || ($resposta->xmlBruto && $this->armazenamento->ler($nfe->xml_path))) {
                $nfe->update(['xml_path' => $this->armazenamento->guardarNota($nfe, $resposta->xmlProtocolado ?? Complements::toAuthorize($this->armazenamento->ler($nfe->xml_path), $resposta->xmlBruto))]);
            }

            return $nfe->fresh();
        }

        $nfe->update([
            'status' => $resposta->denegada() ? NfeStatus::Denegada : NfeStatus::Rejeitada,
            'codigo_retorno' => $resposta->codigo,
            'motivo_retorno' => $resposta->motivo,
            'motivo_amigavel' => $resposta->motivoAmigavel(),
        ]);

        return $nfe->fresh();
    }
}
