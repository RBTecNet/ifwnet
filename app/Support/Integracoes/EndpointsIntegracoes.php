<?php

namespace App\Support\Integracoes;

use InvalidArgumentException;

final class EndpointsIntegracoes
{
    public static function nfse(string $ambiente): array
    {
        $urls = config('integracoes.nfse.'.$ambiente);
        if (! is_array($urls)) {
            throw new InvalidArgumentException('Ambiente NFS-e inválido.');
        }

        return $urls;
    }
}
