<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class WuzApiClient
{
    /** @return array{conectado: bool, autenticado: bool} */
    public function status(): array
    {
        $dados = $this->requisicao('session/status');

        return [
            'conectado' => ($dados['connected'] ?? $dados['Connected'] ?? false) === true,
            'autenticado' => ($dados['loggedIn'] ?? $dados['LoggedIn'] ?? false) === true,
        ];
    }

    public function conectar(): void
    {
        $this->requisicao('session/connect', ['Immediate' => true]);
    }

    public function qr(): string
    {
        $qr = $this->requisicao('session/qr')['QRCode'] ?? null;
        abort_unless(is_string($qr) && $qr !== '', 409, 'QR Code indisponível. Confira o estado da sessão.');

        return $qr;
    }

    public function mensagem(string $telefone, string $mensagem): string
    {
        return $this->enviar('text', ['Phone' => $telefone, 'Body' => $mensagem]);
    }

    public function documento(string $telefone, string $legenda, string $nome, string $conteudo): string
    {
        $mime = str_ends_with($nome, '.pdf') ? 'application/pdf' : 'application/xml';

        return $this->enviar('document', [
            'Phone' => $telefone,
            'FileName' => $nome,
            'MimeType' => $mime,
            'Document' => 'data:application/octet-stream;base64,'.base64_encode($conteudo),
            'Caption' => $legenda,
        ]);
    }

    /** @param array<string, string> $payload */
    private function enviar(string $tipo, array $payload): string
    {
        $dados = $this->requisicao('chat/send/'.$tipo, $payload);
        $id = $dados['Id'] ?? $dados['id'] ?? null;
        abort_unless(is_string($id) && $id !== '', 502, 'O WuzAPI não confirmou o envio. Confira a conversa antes de reenviar.');

        return $id;
    }

    /**
     * @param  array<string, string|bool>|null  $payload
     * @return array<string, mixed>
     */
    private function requisicao(string $caminho, ?array $payload = null): array
    {
        $url = rtrim((string) config('services.wuzapi.url'), '/');
        $token = trim((string) config('services.wuzapi.token'));
        abort_unless($token !== '' && filter_var($url, FILTER_VALIDATE_URL)
            && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true), 422, 'Configure WUZAPI_URL e WUZAPI_TOKEN.');

        $http = Http::acceptJson()->withHeaders(['token' => $token])
            ->connectTimeout(5)->timeout(config('services.wuzapi.timeout'))->withoutRedirecting();
        $destino = $url.'/'.$caminho;
        try {
            $resposta = $payload === null ? $http->get($destino) : $http->post($destino, $payload);
        } catch (ConnectionException) {
            abort(504, 'Sem confirmação do WuzAPI. Confira a sessão antes de repetir a operação.');
        }

        abort_unless($resposta->successful() && $resposta->json('success') === true && is_array($resposta->json('data')),
            502, 'O WuzAPI não confirmou a operação. Confira a configuração e a sessão.');

        return $resposta->json('data');
    }
}
