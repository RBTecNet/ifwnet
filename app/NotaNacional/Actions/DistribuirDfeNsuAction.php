<?php

namespace App\NotaNacional\Actions;

use App\Models\Cedente;
use App\Models\NsuSincronizacao;
use App\NotaNacional\API\NotaNacionalApiClient;
use App\NotaNacional\Exceptions\NfseTransporteException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Loop de distribuição de DFe por NSU de um cedente.
 *
 * Persiste o cursor `ultimo_nsu` a cada página (resumabilidade). O cap `maxPaginas` distribui
 * a primeira carga (histórico grande) ao longo dos ciclos do scheduler.
 */
class DistribuirDfeNsuAction
{
    public function __construct(
        private readonly Factory $http,
        private readonly RegistrarDfeRecebidoAction $registrar,
    ) {}

    public function execute(Cedente $cedente, int $maxPaginas = 0): NsuSincronizacao
    {
        $maxPaginas = $maxPaginas > 0
            ? $maxPaginas
            : max(1, (int) config('nfse_nacional.nsu_max_paginas', 30));

        // Pausa educada entre requisições ao ADN: não "sugar" o serviço e evitar HTTP 429.
        $intervaloUs = max(0, (int) config('nfse_nacional.nsu_intervalo_ms', 1000)) * 1000;

        $sinc = NsuSincronizacao::firstOrCreate(['cedente_id' => $cedente->id]);
        if ($sinc->proxima_execucao_em && now()->lt($sinc->proxima_execucao_em)) {
            return $sinc;
        }
        $sinc->update(['proxima_execucao_em' => now()->addMinutes(1)]);
        $sinc->update([
            'status' => NsuSincronizacao::STATUS_EXECUTANDO,
            'ultima_execucao_em' => now(),
            'ultima_mensagem_erro' => null,
        ]);

        $cnpj = preg_replace('/\D/', '', (string) $cedente->cnpj) ?? '';
        $client = NotaNacionalApiClient::forCedente($cedente, $this->http);

        $paginas = 0;
        $recebidosCiclo = 0;

        try {
            while (true) {
                $resposta = $client->distribuirDfe($sinc->ultimo_nsu + 1, $cnpj);
                $status = strtoupper((string) $this->campo($resposta, 'StatusProcessamento'));

                if ($status === 'NENHUM_DOCUMENTO_LOCALIZADO') {
                    break;
                }

                if ($status === 'REJEICAO') {
                    $sinc->update([
                        'status' => NsuSincronizacao::STATUS_ERRO,
                        'ultima_mensagem_erro' => Str::limit($this->mensagemErros($resposta), 480),
                    ]);

                    return $sinc->fresh();
                }

                $lote = $this->campo($resposta, 'LoteDFe');

                if (! is_array($lote) || $lote === []) {
                    break;
                }

                usort($lote, fn (array $a, array $b): int => (int) $this->campo($a, 'NSU') <=> (int) $this->campo($b, 'NSU'));

                $maxNsu = $sinc->ultimo_nsu;

                foreach ($lote as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $this->registrar->execute($cedente, $item);
                    $recebidosCiclo++;

                    $nsuItem = (int) $this->campo($item, 'NSU');

                    if ($nsuItem > $maxNsu) {
                        $maxNsu = $nsuItem;
                    }
                }

                // Persistir o cursor A CADA página (resumabilidade).
                $sinc->update([
                    'ultimo_nsu' => $maxNsu,
                    'documentos_total' => $sinc->documentos_total + count($lote),
                ]);

                $paginas++;

                if ($paginas >= $maxPaginas) {
                    break;
                }

                if ($intervaloUs > 0) {
                    usleep($intervaloUs); // pausa educada entre requisições de página
                }
            }
        } catch (RuntimeException $exception) {
            $mensagem = $exception->getMessage();
            $rateLimited = str_contains($mensagem, 'status 429');

            // 404: fim de ciclo OK sem avançar cursor (ver swaggerNSU.json).
            // 429: limite de requisições atingido — encerra o ciclo educadamente; o cursor já
            // persistido garante que o próximo ciclo do scheduler retoma do ponto exato.
            if (! str_contains($mensagem, 'status 404') && ! $rateLimited) {
                $sinc->update([
                    'status' => NsuSincronizacao::STATUS_ERRO,
                    'ultima_mensagem_erro' => Str::limit($mensagem, 480),
                ]);

                throw new NfseTransporteException($mensagem, previous: $exception);
            }

            if ($rateLimited) {
                Log::warning('Sincronização NSU pausada por HTTP 429 (limite de requisições do ADN).', [
                    'cedente_id' => $cedente->id,
                    'ultimo_nsu' => $sinc->ultimo_nsu,
                ]);
            }
        }

        $sinc->update([
            'status' => NsuSincronizacao::STATUS_OCIOSO,
            'documentos_ultimo_ciclo' => $recebidosCiclo,
            'ultima_sincronizacao_ok_em' => now(),
            'ultima_mensagem_erro' => null,
        ]);

        return $sinc->fresh();
    }

    /**
     * Leitura tolerante a caixa das chaves do envelope do ADN.
     *
     * @param  array<string, mixed>  $dados
     */
    private function campo(array $dados, string $chave): mixed
    {
        if (array_key_exists($chave, $dados)) {
            return $dados[$chave];
        }

        $alvo = strtolower($chave);

        foreach ($dados as $k => $v) {
            if (is_string($k) && strtolower($k) === $alvo) {
                return $v;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $resposta
     */
    private function mensagemErros(array $resposta): string
    {
        $erros = $this->campo($resposta, 'Erros');

        if (is_array($erros) && $erros !== []) {
            $mensagens = [];

            array_walk_recursive($erros, function (mixed $valor) use (&$mensagens): void {
                if (is_scalar($valor) && trim((string) $valor) !== '') {
                    $mensagens[] = (string) $valor;
                }
            });

            if ($mensagens !== []) {
                return implode(' | ', $mensagens);
            }
        }

        return 'Distribuição rejeitada pelo ADN da NFS-e Nacional.';
    }
}
