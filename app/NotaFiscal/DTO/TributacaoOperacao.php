<?php

namespace App\NotaFiscal\DTO;

/**
 * A operacao inteira ja resolvida: codigos da nota e itens com imposto calculado.
 */
readonly class TributacaoOperacao
{
    /**
     * @param  array<int, TributacaoItem>  $itens
     */
    public function __construct(
        public string $cfop,
        /** 1 = dentro do estado, 2 = para outro estado. */
        public int $destinoOperacao,
        /** 1 = contribuinte, 2 = isento, 9 = nao contribuinte. */
        public int $indicadorIeDestinatario,
        public bool $consumidorFinal,
        public array $itens,
        public string $informacoesComplementares,
    ) {}

    public function valorProdutos(): float
    {
        return round(array_sum(array_map(
            fn (TributacaoItem $item) => round($item->quantidade * $item->valorUnitario, 2),
            $this->itens,
        )), 2);
    }

    public function valorDesconto(): float
    {
        return round(array_sum(array_map(fn (TributacaoItem $item) => $item->valorDesconto, $this->itens)), 2);
    }

    public function valorIcms(): float
    {
        return round(array_sum(array_map(fn (TributacaoItem $item) => $item->icmsValor, $this->itens)), 2);
    }

    public function valorIcmsBase(): float
    {
        return round(array_sum(array_map(fn (TributacaoItem $item) => $item->icmsBase, $this->itens)), 2);
    }

    /**
     * Total da nota: o que o cliente paga pelos produtos, ja com desconto, mais o frete.
     *
     * O ICMS NAO entra aqui: no Regime Normal ele ja esta dentro do preco (imposto "por dentro"),
     * somá-lo cobraria o imposto duas vezes do cliente.
     */
    public function valorTotal(float $frete = 0.0): float
    {
        $produtos = round(array_sum(array_map(fn (TributacaoItem $item) => $item->valorTotal, $this->itens)), 2);

        return round($produtos + $frete, 2);
    }
}
