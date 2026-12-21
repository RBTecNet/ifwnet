<?php

namespace App\NotaFiscal\Actions;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Nfe;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\DTO\RespostaSefaz;
use App\NotaFiscal\Exceptions\NfeNaoEditavelException;
use App\NotaFiscal\Services\NfeXmlStorage;
use App\NotaFiscal\Support\ComposicaoNfe;
use App\Services\Fiscal\RateioFinanceiro;
use App\Services\Fiscal\SequenciaNfeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use NFePHP\NFe\Complements;

/**
 * Envia a nota para a SEFAZ e interpreta a resposta.
 *
 * As regras que evitam prejuizo de verdade estao todas aqui:
 *
 * 1. O numero da nota so e consumido AQUI, e uma unica vez. Se a nota for recusada, ela
 *    GUARDA o numero — a mesma nota corrigida volta com o mesmo numero. Numero abandonado vira
 *    buraco na sequencia, e buraco so se resolve com inutilizacao junto a Receita.
 * 2. SEFAZ fora do ar nao e recusa: a nota volta para a fila sem marcar erro nenhum.
 * 3. Duplicidade nao gera outra nota: buscamos a original na Receita e adotamos os dados dela.
 */
class TransmitirNfeAction
{
    public function __construct(
        private readonly NfeGatewayContract $gateway,
        private readonly PrepararNfeAction $preparar,
        private readonly SequenciaNfeService $sequencia,
        private readonly NfeXmlStorage $armazenamento,
        private readonly AtualizarCodigosIcmsNfeAction $atualizarCodigos,
        private readonly PrepararDebitoEncargoAction $debito,
    ) {}

    public function execute(Nfe $nfe): Nfe
    {
        return $this->transmitir($nfe->fresh());
    }

    private function transmitir(Nfe $nfe): Nfe
    {
        $nfe = DB::transaction(function () use ($nfe): Nfe {
            $nota = Nfe::query()->lockForUpdate()->findOrFail($nfe->id);
            if (! $nota->status->isEditavel()) {
                throw new NfeNaoEditavelException('Esta nota não pode ser enviada no estado atual.');
            }
            if ($nota->encargo_id !== null) {
                $this->debito->validarTransmissao($nota);
            } elseif (! $nota->xml_path && $nota->modelo === 55) {
                foreach (ComposicaoNfe::DESPESAS as $campo => $tag) {
                    $soma = $nota->itens->sum(fn ($item): int => RateioFinanceiro::centavos($item->$campo ?? 0));
                    abort_if($soma !== RateioFinanceiro::centavos($nota->$campo ?? 0), 422,
                        "O total de {$tag} diverge dos itens. Atualize o rascunho para recalcular despesas e impostos.");
                }
            }
            $this->reservarNumero($nota);
            $nota->update([
                'status' => NfeStatus::Transmitindo,
                'transmitida_em' => $nota->transmitida_em ?? now(),
                'tentativas' => $nota->tentativas + 1,
            ]);

            return $nota;
        });

        $cedente = $nfe->emitenteFiscal();
        $xmlAssinado = $this->armazenamento->ler($nfe->xml_path);
        if ($xmlAssinado === null) {
            try {
                if ($nfe->encargo_id === null) {
                    $this->atualizarCodigos->execute($nfe);
                }
                $xml = $this->preparar->execute($nfe->fresh(['cedente.fiscal', 'cliente', 'naturezaOperacao', 'itens', 'pagamentos', 'parcelas']));
                $xmlAssinado = $this->gateway->assinar($cedente, $xml);
            } catch (\Throwable $e) {
                $nfe->update(['status' => NfeStatus::Rejeitada]);
                throw $e;
            }
        }

        $key = $this->chaveDoXml($xmlAssinado);
        $nfe->update(['chave_acesso' => $key, 'xml_path' => $this->armazenamento->guardarNota($nfe, $xmlAssinado)]);
        $resposta = $this->gateway->transmitir($cedente, $xmlAssinado);

        return $this->interpretar($nfe, $resposta, $xmlAssinado);
    }

    /**
     * O numero e reservado uma vez so. Uma nota recusada ja tem numero e o mantem no reenvio.
     */
    private function reservarNumero(Nfe $nfe): void
    {
        if ($nfe->numero !== null) {
            return;
        }

        DB::transaction(function () use ($nfe): void {
            $numero = $this->sequencia->proximoNumero(
                (int) $nfe->cedente_id,
                (int) $nfe->serie,
                $nfe->ambiente,
                $nfe->modelo,
            );

            $nfe->update(['numero' => $numero]);
        });
    }

    private function interpretar(Nfe $nfe, RespostaSefaz $resposta, string $xmlAssinado): Nfe
    {
        if ($resposta->autorizada()) {
            return $this->autorizar($nfe, $resposta, $xmlAssinado);
        }

        /**
         * SEFAZ fora do ar: a nota esta correta. Ela volta a ser editavel (e reenviavel) sem
         * marcar nenhuma recusa, e sem perder o numero ja reservado.
         */
        if ($resposta->servicoIndisponivel()) {
            $nfe->update([
                'status' => NfeStatus::Rejeitada,
                'codigo_retorno' => $resposta->codigo,
                'motivo_retorno' => $resposta->motivo,
                'motivo_amigavel' => $resposta->motivoAmigavel(),
            ]);

            Log::warning('SEFAZ indisponível ao transmitir nota de venda', [
                'nfe_id' => $nfe->id,
                'codigo' => $resposta->codigo,
            ]);

            return $nfe->fresh();
        }

        /** A SEFAZ recebeu mas responde depois: o watchdog vai buscar o resultado. */
        if ($resposta->aguardandoProcessamento()) {
            $nfe->update([
                'status' => NfeStatus::AguardandoRetorno,
                'recibo' => $resposta->recibo,
                'codigo_retorno' => $resposta->codigo,
                'motivo_retorno' => $resposta->motivo,
                'motivo_amigavel' => $resposta->motivoAmigavel(),
            ]);

            return $nfe->fresh();
        }

        /**
         * A nota ja existe na Receita. Reenviar criaria uma segunda nota com a mesma chave —
         * o certo e ir buscar a original e adota-la.
         */
        if ($resposta->duplicidade()) {
            return $this->reconciliarDuplicidade($nfe, $resposta, $this->chaveDoXml($xmlAssinado));
        }

        if ($resposta->denegada()) {
            $nfe->update([
                'status' => NfeStatus::Denegada,
                'codigo_retorno' => $resposta->codigo,
                'motivo_retorno' => $resposta->motivo,
                'motivo_amigavel' => $resposta->motivoAmigavel(),
            ]);

            return $nfe->fresh();
        }

        $nfe->update([
            'status' => NfeStatus::Rejeitada,
            'codigo_retorno' => $resposta->codigo,
            'motivo_retorno' => $resposta->motivo,
            'motivo_amigavel' => $resposta->motivoAmigavel(),
        ]);

        return $nfe->fresh();
    }

    private function autorizar(Nfe $nfe, RespostaSefaz $resposta, string $xmlAssinado): Nfe
    {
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

        /** O XML autorizado (com o protocolo dentro) e o que a lei manda guardar por 5 anos. */
        $caminho = $this->armazenamento->guardarNota($nfe, ($resposta->xmlProtocolado ?? ($resposta->xmlBruto && $xmlAssinado !== '' ? Complements::toAuthorize($xmlAssinado, $resposta->xmlBruto) : $xmlAssinado)));

        $nfe->update(['xml_path' => $caminho]);

        return $nfe->fresh();
    }

    /**
     * Busca na Receita a nota que ja existe e adota os dados dela, em vez de emitir outra.
     */
    private function reconciliarDuplicidade(Nfe $nfe, RespostaSefaz $duplicidade, ?string $chaveEnviada): Nfe
    {
        /**
         * A recusa por duplicidade nem sempre devolve a chave. Como o codigo numerico da nota e
         * fixo, a chave que MONTAMOS e exatamente a mesma de todo envio anterior — ela serve de
         * consulta confiavel para achar a nota original.
         */
        $chave = $duplicidade->chave ?? $chaveEnviada;

        if ($chave === null) {
            $nfe->update([
                'status' => NfeStatus::Rejeitada,
                'codigo_retorno' => $duplicidade->codigo,
                'motivo_retorno' => $duplicidade->motivo,
                'motivo_amigavel' => $duplicidade->motivoAmigavel(),
            ]);

            Log::warning('Duplicidade de NF-e sem chave para reconciliar', ['nfe_id' => $nfe->id]);

            return $nfe->fresh();
        }

        $consulta = $this->gateway->consultarChave($nfe->emitenteFiscal(), $chave);

        if (! $consulta->autorizada()) {
            $nfe->update([
                'status' => NfeStatus::Rejeitada,
                'codigo_retorno' => $consulta->codigo,
                'motivo_retorno' => $consulta->motivo,
                'motivo_amigavel' => $consulta->motivoAmigavel(),
            ]);

            return $nfe->fresh();
        }

        Log::info('Nota de venda reconciliada a partir de duplicidade na SEFAZ', [
            'nfe_id' => $nfe->id,
            'chave' => $chave,
        ]);

        return $this->autorizar($nfe, $consulta, $consulta->xmlProtocolado ?? $this->armazenamento->ler($nfe->xml_path) ?? '');
    }

    /**
     * Le a chave de acesso que a propria nota carrega no XML assinado.
     */
    private function chaveDoXml(string $xml): ?string
    {
        if (preg_match('/Id="NFe(\d{44})"/', $xml, $encontrado) === 1) {
            return $encontrado[1];
        }

        return null;
    }
}
