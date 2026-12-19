<?php

namespace App\NotaNacional\API;

use App\Models\Cedente;
use App\Models\Fiscal;
use App\NotaNacional\Exceptions\NfseHttpException;
use App\NotaNacional\Support\AmbienteNfse;
use App\NotaNacional\Support\ProvedorUrlGuard;
use App\Support\Integracoes\EndpointsIntegracoes;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;

class NotaNacionalApiClient
{
    /**
     * @var list<string>
     */
    private array $temporaryFiles = [];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly Factory $http,
    ) {}

    public function __destruct()
    {
        $this->cleanupTemporaryFiles();
    }

    /**
     * Cria uma instância do client configurada com o certificado do Cedente e configurações do banco.
     */
    public static function forCedente(Cedente $cedente, Factory $http, ?string $ambiente = null, ?string $versao = null): self
    {
        $cedente->loadMissing('fiscal');
        $fiscal = $cedente->fiscal;
        $ambiente ??= AmbienteNfse::paraCedente($cedente);

        $config = array_merge(config('nfse_nacional', []), EndpointsIntegracoes::nfse($ambiente, $versao ?? config('nfse_nacional.versoes_padrao.'.$ambiente)));
        $config['ambiente'] = $ambiente;

        if ($fiscal instanceof Fiscal && $fiscal->possuiCertificadoValido()) {
            $config['cert_path'] = $fiscal->getCertificadoAbsolutePath();
            $config['cert_password'] = $fiscal->certificado_senha;
        }

        return new self($config, $http);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(string $uri, array $payload = []): array
    {
        if ($this->shouldUseNativeMtlsTransport()) {
            return $this->sendNativeJson(
                method: 'POST',
                uri: $uri,
                baseUrl: $this->baseUrlRecepcao(),
                payload: $payload,
            );
        }

        return $this->send(
            method: 'POST',
            uri: $uri,
            baseUrl: $this->baseUrlRecepcao(),
            callback: fn (PendingRequest $request, string $normalizedUri): Response => $request
                ->asJson()
                ->post($normalizedUri, $payload),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function postSefin(string $uri, array $payload = []): array
    {
        if ($this->shouldUseNativeMtlsTransport()) {
            return $this->sendNativeJson(
                method: 'POST',
                uri: $uri,
                baseUrl: $this->baseUrlSefin(),
                payload: $payload,
            );
        }

        return $this->send(
            method: 'POST',
            uri: $uri,
            baseUrl: $this->baseUrlSefin(),
            callback: fn (PendingRequest $request, string $normalizedUri): Response => $request
                ->asJson()
                ->post($normalizedUri, $payload),
        );
    }

    /**
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>
     */
    public function get(string $uri, array $query = []): array
    {
        if ($this->shouldUseNativeMtlsTransport()) {
            return $this->sendNativeJson(
                method: 'GET',
                uri: $uri,
                baseUrl: $this->baseUrlDistribuicao(),
                query: $query,
            );
        }

        return $this->send(
            method: 'GET',
            uri: $uri,
            baseUrl: $this->baseUrlDistribuicao(),
            callback: fn (PendingRequest $request, string $normalizedUri): Response => $request
                ->get($normalizedUri, $query),
        );
    }

    /** Consulta de nota e DPS pertence à SEFIN; NSU pertence ao ADN. */
    public function getSefin(string $uri, array $query = []): array
    {
        if ($this->shouldUseNativeMtlsTransport()) {
            return $this->sendNativeJson(
                method: 'GET',
                uri: $uri,
                baseUrl: $this->baseUrlSefin(),
                query: $query,
            );
        }

        return $this->send(
            method: 'GET',
            uri: $uri,
            baseUrl: $this->baseUrlSefin(),
            callback: fn (PendingRequest $request, string $normalizedUri): Response => $request
                ->get($normalizedUri, $query),
        );
    }

    /**
     * Consulta a distribuição de DFe por NSU (ADN da NFS-e Nacional).
     *
     * Retorna um lote de até 100 DFe a partir do NSU informado (inclusive). Fino sobre o
     * `get()` existente, que já aplica mTLS, retry idempotente e a URL de distribuição.
     *
     * @return array<string, mixed>
     */
    public function distribuirDfe(int $nsu, string $cnpjConsulta): array
    {
        return $this->get(sprintf('DFe/%d', $nsu), [
            'cnpjConsulta' => $cnpjConsulta,
            'lote' => 'true',
        ]);
    }

    /**
     * @param  array<string, scalar|null>  $query
     */
    public function download(string $uri, array $query = []): string
    {
        if ($this->shouldUseNativeMtlsTransport()) {
            return $this->downloadNative($uri, $query);
        }

        $normalizedUri = $this->normalizeUri($uri);

        try {
            $response = $this->request($this->baseUrlDistribuicao(), 'GET')->get($normalizedUri, $query)->throw();
        } catch (ConnectionException $exception) {
            throw new RuntimeException(
                sprintf('Falha na comunicação com a NFS-e Nacional [GET %s]: erro de conexão.', $normalizedUri)
                    .$this->detalheConexao($exception),
                previous: $exception,
            );
        } catch (RequestException $exception) {
            $status = $exception->response?->status();
            $body = $exception->response?->body();

            $message = $this->mensagemFalhaHttp('GET', $normalizedUri, $status, (string) $body);

            throw new NfseHttpException($message, $status ?? 0, (string) $body, previous: $exception);
        } finally {
            $this->cleanupTemporaryFiles();
        }

        return $response->body();
    }

    /**
     * @param  string  $method  Método HTTP. O retry automático de transporte só é aplicado a
     *                          requisições idempotentes (GET). Emissões (POST) NUNCA sofrem
     *                          retry de transporte: um POST reenviado após timeout de resposta
     *                          pode duplicar a NFS-e na SEFIN (E0014). O retry lógico de POST é
     *                          responsabilidade do job, que classifica o erro antes de reenviar.
     */
    private function request(string $baseUrl, string $method = 'GET'): PendingRequest
    {
        $retry = strtoupper($method) === 'GET'
            ? (int) ($this->config['tentativas_retry'] ?? 0)
            : 0;

        $request = $this->http
            ->baseUrl($baseUrl)
            ->acceptJson()
            ->timeout((int) ($this->config['timeout'] ?? 30))
            ->connectTimeout((int) ($this->config['connect_timeout'] ?? 10));

        if ($retry > 0) {
            $request = $request->retry($retry, 100);
        }

        $certPath = trim((string) ($this->config['cert_path'] ?? ''));

        if ($certPath === '') {
            return $request;
        }

        $certPassword = $this->config['cert_password'] ?? null;
        $extension = strtolower(pathinfo($certPath, PATHINFO_EXTENSION));

        if (in_array($extension, ['pfx', 'p12'], strict: true)) {
            return $this->withPkcs12Certificate($request, $certPath, $certPassword);
        }

        $options = [
            'cert' => $certPassword !== null && $certPassword !== ''
                ? [$certPath, (string) $certPassword]
                : $certPath,
        ];

        $keyPath = trim((string) ($this->config['key_path'] ?? ''));

        if ($keyPath !== '') {
            $options['ssl_key'] = $keyPath;
        }

        return $request->withOptions($options);
    }

    protected function shouldUseNativeMtlsTransport(): bool
    {
        $certPath = trim((string) ($this->config['cert_path'] ?? ''));

        return $certPath !== '' && ! $this->curlExtensionLoaded();
    }

    protected function curlExtensionLoaded(): bool
    {
        return extension_loaded('curl');
    }

    private function withPkcs12Certificate(PendingRequest $request, string $certPath, mixed $certPassword): PendingRequest
    {
        $temporaryCertificateFiles = $this->extractPkcs12CertificateFiles(
            $certPath,
            $certPassword === null ? '' : (string) $certPassword,
        );

        return $request->withOptions([
            'cert' => $temporaryCertificateFiles['cert'],
            'ssl_key' => $temporaryCertificateFiles['key'],
        ]);
    }

    /**
     * @return array{cert: string, key: string}
     */
    private function extractPkcs12CertificateFiles(string $certPath, string $certPassword): array
    {
        if (! is_file($certPath) || ! is_readable($certPath)) {
            throw new RuntimeException(sprintf('Certificado PKCS12 da NFS-e Nacional não encontrado ou sem permissão de leitura: %s', $certPath));
        }

        $pkcs12Contents = file_get_contents($certPath);

        if ($pkcs12Contents === false) {
            throw new RuntimeException(sprintf('Não foi possível ler o certificado PKCS12 da NFS-e Nacional: %s', $certPath));
        }

        $certificateBag = [];

        if (! openssl_pkcs12_read($pkcs12Contents, $certificateBag, $certPassword)) {
            throw new RuntimeException('Falha ao carregar o certificado PKCS12 da NFS-e Nacional.');
        }

        $certificate = trim((string) ($certificateBag['cert'] ?? ''));
        $privateKey = trim((string) ($certificateBag['pkey'] ?? ''));

        if ($certificate === '' || $privateKey === '') {
            throw new RuntimeException('Certificado PKCS12 da NFS-e Nacional inválido ou incompleto.');
        }

        $extraCertificates = $certificateBag['extracerts'] ?? [];
        $certificateChain = $certificate;

        if (is_array($extraCertificates) && $extraCertificates !== []) {
            $certificateChain .= PHP_EOL.implode(PHP_EOL, array_filter($extraCertificates, 'is_string'));
        } elseif (is_string($extraCertificates) && trim($extraCertificates) !== '') {
            $certificateChain .= PHP_EOL.$extraCertificates;
        }

        return [
            'cert' => $this->createTemporaryFile('nfse-cert-', $certificateChain),
            'key' => $this->createTemporaryFile('nfse-key-', $privateKey),
        ];
    }

    private function createTemporaryFile(string $prefix, string $contents): string
    {
        // A3: grava cert/chave privada em diretório dedicado 0700 (não no /tmp global compartilhado),
        // reduzindo a superfície de exposição e permitindo limpeza dirigida de órfãos.
        $path = tempnam($this->temporaryCertificateDirectory(), $prefix);

        if ($path === false) {
            throw new RuntimeException('Não foi possível criar arquivo temporário para o certificado da NFS-e Nacional.');
        }

        if (file_put_contents($path, $contents) === false) {
            @unlink($path);

            throw new RuntimeException('Não foi possível gravar arquivo temporário para o certificado da NFS-e Nacional.');
        }

        @chmod($path, 0600);

        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function temporaryCertificateDirectory(): string
    {
        $directory = (string) config('filesystems.temporary_roots.nfse_certificates');

        if (! is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }

        return $directory;
    }

    private function cleanupTemporaryFiles(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $this->temporaryFiles = [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>
     */
    private function sendNativeJson(string $method, string $uri, string $baseUrl, array $payload = [], array $query = []): array
    {
        $normalizedUri = $this->normalizeUri($uri);

        try {
            $response = $this->performNativeHttpRequest($method, $normalizedUri, $baseUrl, $payload, $query);
        } catch (RuntimeException $exception) {
            \Log::error('NFS-e Nacional API native transport error', [
                'method' => $method,
                'uri' => $normalizedUri,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        } finally {
            $this->cleanupTemporaryFiles();
        }

        $this->logResposta($method, $normalizedUri, $response['status'], $response['body']);

        if ($response['status'] >= 400) {
            $message = $this->mensagemFalhaHttp($method, $normalizedUri, $response['status'], $response['body']);

            throw new NfseHttpException($message, $response['status'], $response['body']);
        }

        $decoded = json_decode($response['body'], true);
        $data = is_array($decoded) ? $decoded : [];
        $data['_http_status'] = $response['status'];
        $data['_raw_response_body'] = $response['body'];

        return $data;
    }

    /**
     * @param  array<string, scalar|null>  $query
     */
    private function downloadNative(string $uri, array $query = []): string
    {
        $normalizedUri = $this->normalizeUri($uri);

        try {
            $response = $this->performNativeHttpRequest('GET', $normalizedUri, $this->baseUrlDistribuicao(), query: $query);
        } finally {
            $this->cleanupTemporaryFiles();
        }

        if ($response['status'] >= 400) {
            $message = $this->mensagemFalhaHttp('GET', $normalizedUri, $response['status'], $response['body']);

            throw new NfseHttpException($message, $response['status'], $response['body']);
        }

        return $response['body'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, scalar|null>  $query
     * @return array{status: int, headers: array<int, string>, body: string}
     */
    protected function performNativeHttpRequest(
        string $method,
        string $normalizedUri,
        string $baseUrl,
        array $payload = [],
        array $query = [],
    ): array {
        $url = $this->buildAbsoluteUrl($baseUrl, $normalizedUri, $query);
        // Retry de transporte apenas para GET (idempotente). POST de emissão nunca é
        // re-tentado no transporte: um reenvio após falha de leitura da resposta pode
        // duplicar a NFS-e na SEFIN (E0014). Ver NotaNacionalApiClient::request().
        $retry = strtoupper($method) === 'GET'
            ? max(0, (int) ($this->config['tentativas_retry'] ?? 0))
            : 0;
        $attempt = 0;
        $lastException = null;

        // A3: extrai o PKCS12 (cert + chave privada) UMA vez, fora do loop de retry, evitando
        // acumular arquivos temporários a cada tentativa.
        $temporaryCertificateFiles = $this->resolveTemporaryCertificateFiles();

        while ($attempt <= $retry) {
            try {
                return $this->performNativeHttpRequestOnce($method, $url, $payload, $temporaryCertificateFiles);
            } catch (RuntimeException $exception) {
                $lastException = $exception;

                if ($attempt >= $retry) {
                    throw $exception;
                }

                usleep(100000);
                $attempt++;
            }
        }

        throw $lastException ?? new RuntimeException(
            sprintf('Falha na comunicação com a NFS-e Nacional [%s %s]: erro de conexão.', $method, $normalizedUri),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, headers: array<int, string>, body: string}
     */
    private function performNativeHttpRequestOnce(string $method, string $url, array $payload = [], ?array $temporaryCertificateFiles = null): array
    {
        $jsonPayload = $payload === []
            ? ''
            : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $headers = [
            'Accept: application/json',
            'Connection: close',
        ];

        if ($method !== 'GET') {
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Content-Length: '.strlen($jsonPayload);
        }

        $sslOptions = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'peer_name' => (string) parse_url($url, PHP_URL_HOST),
            // A2: fixa TLS >= 1.2 (evita que o stream PHP negocie TLS 1.0/1.1 conforme o OpenSSL do host).
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];

        if ($temporaryCertificateFiles !== null) {
            $sslOptions['local_cert'] = $temporaryCertificateFiles['cert'];
            $sslOptions['local_pk'] = $temporaryCertificateFiles['key'];
        }

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'timeout' => (int) ($this->config['timeout'] ?? 30),
                'protocol_version' => 1.1,
                'content' => $jsonPayload,
            ],
            'ssl' => $sslOptions,
        ]);

        $capturedError = null;
        $previousHandler = set_error_handler(static function (int $severity, string $message) use (&$capturedError): bool {
            $capturedError = $message;

            return true;
        });

        try {
            $body = file_get_contents($url, false, $context);
        } finally {
            restore_error_handler();
        }

        if ($body === false) {
            $message = sprintf('Falha na comunicação com a NFS-e Nacional [%s %s]: erro de conexão.', $method, $this->stripBaseUrlFromAbsoluteUrl($url));

            if (filled($capturedError)) {
                $message .= ' '.$capturedError;
            }

            throw new RuntimeException($message);
        }

        $responseHeaders = function_exists('http_get_last_response_headers')
            ? (array) http_get_last_response_headers()
            : [];
        $status = $this->extractHttpStatusFromHeaders($responseHeaders);

        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => $body,
        ];
    }

    /**
     * @param  array<string, scalar|null>  $query
     */
    private function buildAbsoluteUrl(string $baseUrl, string $normalizedUri, array $query = []): string
    {
        $url = rtrim($baseUrl, '/').'/'.$normalizedUri;
        $queryString = http_build_query(array_filter($query, static fn (mixed $value): bool => $value !== null));

        if ($queryString === '') {
            return $url;
        }

        return $url.'?'.$queryString;
    }

    private function stripBaseUrlFromAbsoluteUrl(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $normalized = ltrim($path, '/');

        if ($query !== '') {
            $normalized .= '?'.$query;
        }

        return $normalized;
    }

    /**
     * @return array{cert: string, key: string}|null
     */
    private function resolveTemporaryCertificateFiles(): ?array
    {
        $certPath = trim((string) ($this->config['cert_path'] ?? ''));

        if ($certPath === '') {
            return null;
        }

        $certPassword = $this->config['cert_password'] ?? null;
        $extension = strtolower(pathinfo($certPath, PATHINFO_EXTENSION));

        if (in_array($extension, ['pfx', 'p12'], strict: true)) {
            return $this->extractPkcs12CertificateFiles(
                $certPath,
                $certPassword === null ? '' : (string) $certPassword,
            );
        }

        $keyPath = trim((string) ($this->config['key_path'] ?? ''));

        if ($keyPath === '') {
            return [
                'cert' => $certPath,
                'key' => $certPath,
            ];
        }

        return [
            'cert' => $certPath,
            'key' => $keyPath,
        ];
    }

    /**
     * @param  array<int, string>  $headers
     */
    private function extractHttpStatusFromHeaders(array $headers): int
    {
        foreach ($headers as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $header, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return 0;
    }

    /**
     * @param  callable(PendingRequest, string): Response  $callback
     * @return array<string, mixed>
     */
    private function send(string $method, string $uri, string $baseUrl, callable $callback): array
    {
        $normalizedUri = $this->normalizeUri($uri);

        try {
            $response = $callback($this->request($baseUrl, $method), $normalizedUri)->throw();
        } catch (ConnectionException $exception) {
            \Log::error('NFS-e Nacional API connection error', [
                'method' => $method,
                'uri' => $normalizedUri,
                'error' => $exception->getMessage(),
            ]);

            throw new RuntimeException(
                sprintf('Falha na comunicação com a NFS-e Nacional [%s %s]: erro de conexão.', $method, $normalizedUri)
                    .$this->detalheConexao($exception),
                previous: $exception,
            );
        } catch (RequestException $exception) {
            $status = $exception->response?->status();
            $body = $exception->response?->body();

            \Log::error('NFS-e Nacional API HTTP error', [
                'method' => $method,
                'uri' => $normalizedUri,
                'status' => $status,
                'body' => $this->redigirCorpo((string) $body),
            ]);

            $message = $this->mensagemFalhaHttp($method, $normalizedUri, $status, (string) $body);

            throw new NfseHttpException($message, $status ?? 0, (string) $body, previous: $exception);
        } finally {
            $this->cleanupTemporaryFiles();
        }

        $this->logResposta($method, $normalizedUri, $response->status(), $response->body());

        $json = $response->json();
        $data = is_array($json) ? $json : [];
        $data['_http_status'] = $response->status();
        $data['_raw_response_body'] = $response->body();

        return $data;
    }

    private function mensagemFalhaHttp(string $method, string $uri, ?int $status, string $body): string
    {
        $mensagem = sprintf('Falha na comunicação com a NFS-e Nacional [%s %s] com status %s.', $method, $uri, $status ?? 'desconhecido');

        if ($status === 403) {
            $ambiente = ($this->config['ambiente'] ?? '') === 'producao' ? 'produção' : 'homologação';

            return $mensagem." O serviço negou o acesso ao ambiente de {$ambiente}. Verifique a autorização do certificado nesse ambiente ou tente novamente mais tarde.";
        }

        return filled($body) ? $mensagem.' Resposta: '.$body : $mensagem;
    }

    private function baseUrlRecepcao(): string
    {
        $url = trim((string) ($this->config['adn_recepcao_url'] ?? $this->config['base_url'] ?? ''));

        if ($url === '') {
            throw new RuntimeException('Configuração obrigatória ausente para a NFS-e Nacional: adn_recepcao_url');
        }

        ProvedorUrlGuard::assertPermitida($url, 'adn_recepcao_url');

        // Trailing slash obrigatório: Guzzle/RFC 3986 descarta o path do base_uri
        // se a URI relativa começar com '/', resultando em URL errada (ex: /adn/DFe → /DFe)
        return rtrim($url, '/').'/';
    }

    private function baseUrlSefin(): string
    {
        $url = trim((string) ($this->config['sefin_url'] ?? ''));

        if ($url === '') {
            throw new RuntimeException('Configuração obrigatória ausente para a NFS-e Nacional: sefin_url');
        }

        ProvedorUrlGuard::assertPermitida($url, 'sefin_url');

        return rtrim($url, '/').'/';
    }

    private function baseUrlDistribuicao(): string
    {
        $url = trim((string) ($this->config['adn_distribuicao_url'] ?? $this->config['base_url'] ?? ''));

        if ($url === '') {
            throw new RuntimeException('Configuração obrigatória ausente para a NFS-e Nacional: adn_distribuicao_url');
        }

        ProvedorUrlGuard::assertPermitida($url, 'adn_distribuicao_url');

        return rtrim($url, '/').'/';
    }

    private function normalizeUri(string $uri): string
    {
        return ltrim($uri, '/');
    }

    /**
     * Detalhe técnico da falha de conexão (ex.: "cURL error 60: SSL certificate problem...").
     *
     * Sem isso, o operador recebe apenas "erro de conexão" e não consegue distinguir handshake
     * mTLS recusado, DNS, timeout ou saída de rede bloqueada — todos caem no mesmo texto.
     */
    private function detalheConexao(ConnectionException $exception): string
    {
        $detalhe = trim($exception->getMessage());

        if ($detalhe === '') {
            return '';
        }

        return ' '.Str::limit($this->redigirDocumentos($detalhe), 500);
    }

    /**
     * A1: em produção NÃO logamos corpo/headers completos da resposta (XML com CPF/CNPJ, endereço
     * e e-mail do tomador). Em info: apenas status, uri e tamanho do corpo. O corpo completo
     * (redigido) só vai para debug — desligado em produção. O corpo bruto, quando necessário, já
     * é persistido em NfseTransmissaoLog/xml_nfse.
     */
    private function logResposta(string $method, string $normalizedUri, int $status, string $body): void
    {
        \Log::info('NFS-e Nacional API response', [
            'method' => $method,
            'uri' => $normalizedUri,
            'status' => $status,
            'tamanho_corpo' => strlen($body),
        ]);

        \Log::debug('NFS-e Nacional API response body', [
            'method' => $method,
            'uri' => $normalizedUri,
            'status' => $status,
            'body' => $this->redigirCorpo($body),
        ]);
    }

    /**
     * Trunca e redige CPF/CNPJ do corpo para logs de erro/diagnóstico.
     */
    private function redigirCorpo(string $body): string
    {
        return $this->redigirDocumentos(Str::limit($body, 2000));
    }

    private function redigirDocumentos(string $texto): string
    {
        // CNPJ (14 dígitos, formatado ou não) e CPF (11 dígitos) → mascarados.
        $texto = preg_replace('/\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}/', '**CNPJ-REDIGIDO**', $texto) ?? $texto;

        return preg_replace('/\d{3}\.?\d{3}\.?\d{3}-?\d{2}/', '**CPF-REDIGIDO**', $texto) ?? $texto;
    }
}
