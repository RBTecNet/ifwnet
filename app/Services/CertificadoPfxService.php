<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use NFePHP\Common\Certificate\Asn1;

class CertificadoPfxService
{
    public function informacoes(array $leitura): ?array
    {
        $pem = $leitura['certificados']['cert'] ?? null;
        $chave = $leitura['certificados']['pkey'] ?? null;
        if (! is_string($pem) || ! is_string($chave) || ! openssl_x509_check_private_key($pem, $chave)) {
            return null;
        }
        $info = openssl_x509_parse($pem);
        if (! $info || ! isset($info['validFrom_time_t'], $info['validTo_time_t'])) {
            return null;
        }
        $der = preg_replace('/-----[^\r\n]+-----|\s+/', '', $pem);
        try {
            $cnpj = strtoupper((string) Asn1::getCNPJ($der));
        } catch (\Throwable) {
            $cnpj = '';
        }
        $cnpj = preg_replace('/[^A-Z0-9]/', '', $cnpj);
        $titular = $info['subject']['CN'] ?? $info['subject']['O'] ?? '';

        return [
            'titular' => Str::limit(is_array($titular) ? implode(' · ', $titular) : (string) $titular, 180),
            'cnpj' => preg_match('/^[A-Z0-9]{12}[0-9]{2}$/', $cnpj) ? $cnpj : null,
            'inicio_timestamp' => (int) $info['validFrom_time_t'],
            'validade_timestamp' => (int) $info['validTo_time_t'],
        ];
    }

    /**
     * Lê um arquivo PFX/PKCS#12 e retorna os certificados extraídos.
     *
     * PFX encriptados com algoritmos legados (RC2-40-CBC/3DES-SHA1, comuns em
     * certificados de ACs brasileiras) não são aceitos pelo provider padrão do
     * OpenSSL 3. Nesses casos o conteúdo é convertido para AES-256-CBC +
     * PBKDF2/SHA-256 via CLI do OpenSSL (flag -legacy, sem alterar a
     * configuração global) e o binário modernizado é devolvido em 'conteudo'
     * para ser persistido no lugar do original.
     *
     * @return array{certificados: array, conteudo: string, convertido: bool}|null null quando a senha está incorreta ou o arquivo é inválido
     */
    public function ler(string $pfxConteudo, string $senha): ?array
    {
        $certificados = [];

        if (openssl_pkcs12_read($pfxConteudo, $certificados, $senha)) {
            return ['certificados' => $certificados, 'conteudo' => $pfxConteudo, 'convertido' => false];
        }

        $conteudoModerno = $this->converterLegadoParaModerno($pfxConteudo, $senha);

        if ($conteudoModerno === null || ! openssl_pkcs12_read($conteudoModerno, $certificados, $senha)) {
            return null;
        }

        return ['certificados' => $certificados, 'conteudo' => $conteudoModerno, 'convertido' => true];
    }

    /**
     * Re-empacota um PFX legado com algoritmos modernos usando o CLI do OpenSSL.
     *
     * A senha trafega por variável de ambiente (nunca em argumento, visível no
     * ps) e os arquivos temporários ficam em diretório 0700 removido ao final.
     * O `pkcs12 -export` lê o PEM de entrada duas vezes, o que impede o uso de
     * pipe; por isso o PEM intermediário passa pelo disco com permissão 0600.
     *
     * @return string|null null quando a senha está incorreta, o arquivo é inválido ou o OpenSSL CLI indisponível
     */
    private function converterLegadoParaModerno(string $pfxConteudo, string $senha): ?string
    {
        $diretorio = sys_get_temp_dir().'/pfx-conversao-'.Str::random(20);

        if (! mkdir($diretorio, 0700)) {
            return null;
        }

        $entrada = $diretorio.'/entrada.pfx';
        $pem = $diretorio.'/intermediario.pem';
        $saida = $diretorio.'/saida.pfx';

        try {
            file_put_contents($entrada, $pfxConteudo);
            chmod($entrada, 0600);

            $ambiente = ['PFX_SENHA' => $senha];

            $decodificacao = Process::env($ambiente)->timeout(30)->run([
                'openssl', 'pkcs12',
                '-in', $entrada,
                '-passin', 'env:PFX_SENHA',
                '-legacy',
                '-nodes',
                '-out', $pem,
            ]);

            if ($decodificacao->failed()) {
                return null;
            }

            chmod($pem, 0600);

            $exportacao = Process::env($ambiente)->timeout(30)->run([
                'openssl', 'pkcs12', '-export',
                '-in', $pem,
                '-passout', 'env:PFX_SENHA',
                '-keypbe', 'AES-256-CBC',
                '-certpbe', 'AES-256-CBC',
                '-macalg', 'sha256',
                '-out', $saida,
            ]);

            if ($exportacao->failed()) {
                Log::warning('Falha ao re-exportar certificado PFX legado', [
                    'erro' => Str::limit($exportacao->errorOutput(), 200),
                ]);

                return null;
            }

            $conteudoModerno = file_get_contents($saida);

            return $conteudoModerno === false ? null : $conteudoModerno;
        } finally {
            foreach ([$entrada, $pem, $saida] as $arquivo) {
                if (is_file($arquivo)) {
                    unlink($arquivo);
                }
            }

            rmdir($diretorio);
        }
    }
}
