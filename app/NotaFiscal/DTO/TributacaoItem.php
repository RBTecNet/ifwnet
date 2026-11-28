<?php

namespace App\NotaFiscal\DTO;

use App\Enums\Fiscal\OrigemMercadoria;
use App\Models\Produto;

/**
 * Um item da nota ja com o imposto calculado.
 */
readonly class TributacaoItem
{
    public function __construct(
        public int $ordem,
        public Produto $produto,
        public string $cfop,
        public OrigemMercadoria $origem,
        /** CSOSN (Simples) ou CST (Regime Normal). */
        public string $cstCsosn,
        public float $quantidade,
        public float $valorUnitario,
        public float $valorDesconto,
        public float $valorTotal,
        public float $icmsBase,
        public float $icmsAliquota,
        public float $icmsValor,
    ) {}
}
