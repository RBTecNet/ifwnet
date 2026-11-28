<?php

namespace App\NotaFiscal\Actions;

use App\Models\Cedente;
use App\Models\NfeNsuSincronizacao;
use App\Models\NfeRecebida;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\DTO\DocumentoDistribuido;
use App\NotaFiscal\DTO\RespostaDistribuicaoDfe;
use App\Services\Fiscal\HabilitacaoNsuService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Busca na Receita as notas emitidas contra o CNPJ da empresa.
 *
 * A Receita entrega os documentos numerados em sequencia (NSU) e guarda quem consultou. Duas
 * regras vem dai e sao respeitadas aqui:
 *
 * 1. O cursor NUNCA retrocede. Pedir de novo o que ja temos e consumo indevido.
 * 2. Quando ela responde "nao ha nada novo" (cStat 137), so se pode voltar depois de uma hora.
 *    Insistir antes disso e o caminho para a empresa ser bloqueada no servico.
 */
class SincronizarNfesRecebidasAction
{
    public function __construct(private readonly NfeGatewayContract $gateway) {}

    /**
     * @return int quantidade de documentos novos gravados
     */
    public function execute(Cedente $cedente): int
    {
        $cedente = $cedente->fresh(['fiscal', 'configuracaoNfe']);
        if ($cedente === null || ! app(HabilitacaoNsuService::class)->habilitada($cedente, 'nfe')) {
            return 0;
        }

        $sincronizacao = NfeNsuSincronizacao::query()->firstOrCreate(
            ['cedente_id' => $cedente->id],
            ['ultimo_nsu' => 0, 'maximo_nsu' => 0],
        );

        if (! $sincronizacao->podeConsultarAgora()) {
            return 0;
        }

        $sincronizacao->update([
            'status' => NfeNsuSincronizacao::STATUS_EXECUTANDO,
            'ultima_execucao_em' => now(),
        ]);

        $maxPaginas = (int) config('nfe.nsu.max_paginas_por_ciclo', 10);
        $pausaMs = (int) config('nfe.nsu.pausa_entre_paginas_ms', 1000);
        $intervaloMinimo = max(60, (int) config('nfe.nsu.intervalo_minimo_minutos', 60));

        $novos = 0;
        $resposta = null;

        try {
            for ($pagina = 0; $pagina < $maxPaginas; $pagina++) {
                $resposta = $this->gateway->distribuirDfe($cedente, $sincronizacao->ultimo_nsu);

                if ($resposta->nenhumDocumento()) {
                    break;
                }

                foreach ($resposta->documentos as $documento) {
                    if ($this->registrar($cedente, $documento)) {
                        $novos++;
                    }
                }

                /** O cursor só avança: nunca voltamos a pedir o que a Receita já entregou. */
                $sincronizacao->update([
                    'ultimo_nsu' => max($sincronizacao->ultimo_nsu, $resposta->ultimoNsu),
                    'maximo_nsu' => max($sincronizacao->maximo_nsu, $resposta->maximoNsu),
                ]);

                $sincronizacao->refresh();

                if (! $resposta->temMaisPaginas()) {
                    break;
                }

                if ($pausaMs > 0) {
                    usleep($pausaMs * 1000);
                }
            }

            $this->encerrarCiclo($sincronizacao, $novos, $intervaloMinimo, $resposta);
        } catch (\Throwable $e) {
            $sincronizacao->update([
                'status' => NfeNsuSincronizacao::STATUS_ERRO,
                'ultimo_erro' => $e->getMessage(),
                'proxima_execucao_em' => now()->addMinutes($intervaloMinimo),
            ]);

            Log::error('Falha ao sincronizar notas de compra na Receita', [
                'cedente_id' => $cedente->id,
                'erro' => $e->getMessage(),
            ]);

            throw $e;
        }

        return $novos;
    }

    /**
     * Fecha o ciclo guardando o que a Receita de fato respondeu.
     *
     * Antes, qualquer resposta sem documentos terminava igual — em silêncio, sem erro e sem
     * mensagem. Ficávamos cegos: "137 — nenhum documento" e uma rejeição de verdade (656 —
     * consumo indevido, por exemplo) eram indistinguíveis na tela.
     */
    private function encerrarCiclo(
        NfeNsuSincronizacao $sincronizacao,
        int $novos,
        int $intervaloMinimo,
        ?RespostaDistribuicaoDfe $resposta,
    ): void {
        $mensagem = $resposta !== null && trim($resposta->motivo) !== ''
            ? trim($resposta->codigo.' — '.$resposta->motivo)
            : null;

        $sincronizacao->update([
            'status' => NfeNsuSincronizacao::STATUS_OCIOSO,
            'documentos_ultimo_ciclo' => $novos,
            'documentos_total' => $sincronizacao->documentos_total + $novos,
            'ultima_sincronizacao_ok_em' => now(),
            'proxima_execucao_em' => now()->addMinutes($intervaloMinimo),
            'ultima_mensagem' => $mensagem,
            'ultimo_erro' => null,
        ]);
    }

    /**
     * @return bool true quando o documento é novo
     */
    private function registrar(Cedente $cedente, DocumentoDistribuido $documento): bool
    {
        DB::table('dfe_inbox')->updateOrInsert(['cedente_id' => $cedente->id, 'tipo' => 'nfe', 'ambiente' => $cedente->configuracaoNfe->ambiente_nfe->value, 'nsu' => $documento->nsu], ['conteudo' => encrypt($documento->xml), 'created_at' => now(), 'updated_at' => now()]);
        if ($documento->tipo === 'evento') {
            return false;
        }
        $existente = NfeRecebida::query()
            ->where('cedente_id', $cedente->id)
            ->where('nsu', $documento->nsu)
            ->first();

        if ($existente !== null) {
            return false;
        }

        $caminho = null;

        if ($documento->xml !== '') {
            $caminho = "nfe-recebidas/{$cedente->id}/{$documento->nsu}.xml";
            Storage::disk('local')->put($caminho, $documento->xml);
        }

        /**
         * O documento pode chegar como resumo agora e completo depois (após a manifestação). Se a
         * versão completa da MESMA nota chegar num NSU novo, atualizamos a linha original em vez de
         * duplicá-la — senão a mesma compra apareceria duas vezes para o usuário.
         */
        if ($documento->tipo === 'completo' && $documento->chave !== null) {
            $anterior = NfeRecebida::query()
                ->where('cedente_id', $cedente->id)
                ->where('chave_acesso', $documento->chave)
                ->first();

            if ($anterior !== null) {
                $anterior->update([
                    'nsu' => $documento->nsu,
                    'tipo' => NfeRecebida::TIPO_COMPLETO,
                    'xml_path' => $caminho,
                ]);

                return false;
            }
        }

        NfeRecebida::query()->create([
            'cedente_id' => $cedente->id,
            'nsu' => $documento->nsu,
            'chave_acesso' => $documento->chave,
            'tipo' => $documento->tipo === 'completo' ? NfeRecebida::TIPO_COMPLETO : NfeRecebida::TIPO_RESUMO,
            'cnpj_emitente' => $documento->cnpjEmitente,
            'nome_emitente' => $documento->nomeEmitente,
            'valor_total' => $documento->valorTotal,
            'emitida_em' => $documento->dataEmissao,
            'situacao' => $documento->situacao,
            'xml_path' => $caminho,
        ]);

        return true;
    }
}
