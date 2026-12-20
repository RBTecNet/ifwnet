<?php

namespace App\Support\Integracoes;

use InvalidArgumentException;

final class EndpointsIntegracoes
{
    public static function nfse(string $ambiente, string $versao = '1.02'): array
    {
        $urls = config('integracoes.nfse.'.$ambiente);
        if (! is_array($urls)) {
            throw new InvalidArgumentException('Ambiente NFS-e inválido.');
        }

        if (! in_array($versao, ['1.01', '1.02'], true)) {
            throw new InvalidArgumentException('Versão da NFS-e não suportada.');
        }

        if ($ambiente === 'producao' && $versao === '1.01') {
            $urls['sefin_url'] = $urls['sefin_legacy_url'];
            $urls['adn_recepcao_url'] = $urls['adn_recepcao_legacy_url'];
        }

        return $urls;
    }
}
