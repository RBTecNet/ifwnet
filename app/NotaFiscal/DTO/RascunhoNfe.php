<?php

namespace App\NotaFiscal\DTO;

use App\Enums\Fiscal\FormaPagamentoNfe;

/**
 * O que o usuario escolheu no assistente de emissao, antes de virar nota.
 */
readonly class RascunhoNfe
{
    /**
     * @param  array<int, array{produto_id: int, quantidade: float, valor_unitario: float, desconto?: float, valor_frete?: string, valor_seguro?: string, outras_despesas?: string}>  $itens
     * @param  array{tpIntegra: int|string, CNPJ?: string, tBand?: string, cAut?: string, CNPJReceb?: string, idTermPag?: string}|null  $integracao
     * @param  array<int, array{vencimento: string, valor: float}>  $parcelas
     */
    public function __construct(
        public int $cedenteId,
        public ?int $clienteId,
        public int $naturezaOperacaoId,
        public array $itens,
        public FormaPagamentoNfe $formaPagamento,
        public bool $aPrazo = false,
        public array $parcelas = [],
        public float $valorFrete = 0.0,
        /** 9 = sem frete (o padrao), 0 = por conta do emitente, 1 = por conta do cliente. */
        public int $modalidadeFrete = 9,
        public ?string $chaveReferenciada = null,
        public ?int $orcamentoId = null,
        public ?int $userId = null,
        public int $modelo = 55,
        public ?int $serieNfce = null,
        public ?array $integracao = null,
        public float $valorSeguro = 0.0,
        public float $outrasDespesas = 0.0,
    ) {}
}
