<?php

namespace App\NotaFiscal\Services;

use App\Models\Municipio;

/**
 * Diz se um codigo de municipio serve para a nota.
 *
 * Nao basta ter 7 digitos: o codigo precisa existir de verdade na tabela do IBGE, senao a SEFAZ
 * rejeita a nota depois de o usuario ja achar que estava tudo certo.
 */
class MunicipioIbgeValidator
{
    /** @var array<string, bool> */
    private array $cache = [];

    public function pareceValido(?string $codigo): bool
    {
        $limpo = preg_replace('/\D/', '', (string) $codigo) ?? '';

        if (strlen($limpo) !== 7) {
            return false;
        }

        if (array_key_exists($limpo, $this->cache)) {
            return $this->cache[$limpo];
        }

        return $this->cache[$limpo] = Municipio::query()->where('codigo_ibge', $limpo)->exists();
    }
}
