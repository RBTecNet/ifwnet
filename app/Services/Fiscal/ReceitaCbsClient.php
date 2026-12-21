<?php

namespace App\Services\Fiscal;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ReceitaCbsClient
{
    private function http(): PendingRequest
    {
        return Http::withoutRedirecting()->timeout(30)->connectTimeout(8);
    }

    /** @param array{client_id: string, client_secret: string, ni_consumidor: string} $credencial */
    public function token(array $credencial): string
    {
        $resposta = $this->http()->asForm()->post(config('services.apuracao_cbs.token'), [
            'grant_type' => 'client_credentials',
            'client_id' => $credencial['client_id'],
            'client_secret' => $credencial['client_secret'],
        ]);

        return $this->campo($resposta, 'access_token');
    }

    public function abrir(string $ambiente, string $recurso, string $raiz, string $token): Response
    {
        return $this->http()->withToken($token)->acceptJson()->post(
            config('services.apuracao_cbs.'.$ambiente)."/{$recurso}/{$raiz}",
            ['urlRetorno' => ''],
        );
    }

    public function situacao(object $coleta, string $token): string
    {
        return $this->campo($this->consultar($coleta, 'situacao', $token), 'situacao');
    }

    private function consultar(object $coleta, string $rota, string $token): Response
    {
        $base = config('services.apuracao_cbs.'.$coleta->ambiente);

        return $this->http()->withToken($token)->acceptJson()->get($base.'/'.$rota.'/'.rawurlencode($coleta->tiquete));
    }

    public function baixar(object $coleta, string $token): string
    {
        $resposta = $this->consultar($coleta, 'download', $token);
        $url = $this->campo($resposta, 'urlAssinada');
        $expira = $resposta->json('urlAssinadaExpiraEm');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_USER) !== null || ! in_array(parse_url($url, PHP_URL_PORT), [null, 443], true)
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw ValidationException::withMessages(['download' => 'URL de download inválida. Confira o provedor.']);
        }
        if (! str_ends_with($host, '.receitafederal.gov.br') && ! str_ends_with($host, '.serpro.gov.br')
            && ! in_array($host, config('services.apuracao_cbs.hosts_download'), true)) {
            throw ValidationException::withMessages(['download' => 'Host bloqueado. Confirme o domínio com a Receita antes de configurar CBS_HOSTS_DOWNLOAD: '.substr($host, 0, 140)]);
        }

        if ($expira !== null && (! is_string($expira) || strtotime($expira) <= now()->timestamp)) {
            throw new RuntimeException('Link de download expirado.');
        }

        /** A URL assinada já autoriza a leitura. Não encaminhar o Bearer da Receita. */
        $download = $this->http()->withOptions(['stream' => true])->get($url);
        if (! $download->ok()) {
            throw new RuntimeException('Download indisponível.');
        }
        $stream = $download->toPsrResponse()->getBody();
        $json = '';
        try {
            while (! $stream->eof()) {
                $parte = $stream->read(65536);
                if ($parte === '' && ! $stream->eof()) {
                    throw new RuntimeException('Download interrompido.');
                }
                $json .= $parte;
                if (strlen($json) > ArquivoApuracao::LIMITE) {
                    throw ValidationException::withMessages(['download' => 'O arquivo ultrapassa o limite de 8 MiB.']);
                }
            }
        } finally {
            $stream->close();
        }

        return $json;
    }

    private function campo(Response $resposta, string $nome): string
    {
        $valor = $resposta->json($nome);
        if (! $resposta->successful() || ! is_string($valor) || trim($valor) === '') {
            throw new RuntimeException('Resposta inválida da Receita Federal.');
        }

        return $valor;
    }
}
