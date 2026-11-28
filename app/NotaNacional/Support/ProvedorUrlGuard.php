<?php

namespace App\NotaNacional\Support;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * M7: allowlist de domínios para as URLs de transmissão da NFS-e.
 *
 * As URLs do provedor vêm do banco (ConfiguracaoProvedorNfse). Sem validação, quem edita a tabela
 * poderia redirecionar transmissões — com o certificado do cliente (mTLS)! — para um host arbitrário.
 * Aqui validamos os hosts contra uma allowlist de domínios governamentais. O bloqueio (throw) é
 * gated por config para não quebrar homologação/testes; mesmo desligado, registra alerta de auditoria.
 */
class ProvedorUrlGuard
{
    /**
     * @return array<int, string>
     */
    public static function dominiosPermitidos(): array
    {
        return array_values(array_filter(array_map(
            static fn ($dominio): string => strtolower(trim(ltrim((string) $dominio, '*.'))),
            (array) config('nfse_nacional.dominios_permitidos', []),
        )));
    }

    public static function enforcar(): bool
    {
        return (bool) config('nfse_nacional.enforcar_dominio', false);
    }

    /**
     * Transmissão de NFS-e é mTLS: sem TLS o certificado do cliente nunca é apresentado e o XML da
     * DPS (com CPF/CNPJ e endereço do tomador) trafegaria em claro. Na prática a SEFIN sequer atende
     * na porta 80, então um `http://` gravado na tabela vira timeout de conexão sem explicação —
     * foi exatamente assim que um lote inteiro falhou. Aqui falha na hora, dizendo o motivo.
     *
     * Este bloqueio NÃO é gated por `enforcar_dominio`: não existe caso legítimo de transmitir
     * nota fiscal com certificado sem TLS.
     */
    private static function assertHttps(string $url, string $campo): void
    {
        $esquema = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if ($esquema === 'https') {
            return;
        }

        throw new RuntimeException(sprintf(
            'URL de transmissão de NFS-e inválida para "%s": exige https, recebido "%s".',
            $campo,
            $esquema === '' ? $url : $esquema.'://',
        ));
    }

    public static function permitida(string $url): bool
    {
        $dominios = self::dominiosPermitidos();

        if ($dominios === []) {
            return true;
        }

        $host = strtolower((string) parse_url(trim($url), PHP_URL_HOST));

        if ($host === '') {
            return false;
        }

        foreach ($dominios as $dominio) {
            if ($host === $dominio || str_ends_with($host, '.'.$dominio)) {
                return true;
            }
        }

        return false;
    }

    public static function assertPermitida(?string $url, string $campo): void
    {
        $url = trim((string) $url);

        if ($url === '') {
            return;
        }

        self::assertHttps($url, $campo);

        if (self::permitida($url)) {
            return;
        }

        $host = (string) parse_url($url, PHP_URL_HOST);

        Log::warning('URL de provedor NFS-e fora da allowlist de domínios governamentais.', [
            'campo' => $campo,
            'host' => $host,
            'enforcado' => self::enforcar(),
        ]);

        if (self::enforcar()) {
            throw new RuntimeException(sprintf(
                'URL de transmissão de NFS-e não permitida para "%s": host "%s" fora da allowlist.',
                $campo,
                $host,
            ));
        }
    }
}
