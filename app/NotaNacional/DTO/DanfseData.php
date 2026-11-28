<?php

namespace App\NotaNacional\DTO;

use App\NotaNacional\Support\DanfseDataFactory;

/**
 * Dados prontos para o layout do DANFSe.
 *
 * Mantém o array de campos que o layout (métodos desenhar* do gerador) consome — a lista
 * completa é produzida por {@see DanfseDataFactory}. Acrescenta o
 * estado de cancelamento/substituição/bloqueio para a tarja (doc 05).
 */
final class DanfseData
{
    /**
     * @param  array<string, mixed>  $campos
     */
    public function __construct(
        public readonly array $campos,
        public readonly bool $cancelada = false,
        public readonly ?string $textoTarja = null,
    ) {}

    public function campo(string $chave, mixed $default = ''): mixed
    {
        return $this->campos[$chave] ?? $default;
    }
}
