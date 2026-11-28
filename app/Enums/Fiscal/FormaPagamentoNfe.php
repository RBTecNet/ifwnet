<?php

namespace App\Enums\Fiscal;

/**
 * Como o cliente paga. O codigo (tPag) e exigido pela NF-e; o usuario so ve o nome.
 */
enum FormaPagamentoNfe: string
{
    case Dinheiro = '01';
    case Cheque = '02';
    case CartaoCredito = '03';
    case CartaoDebito = '04';
    case Boleto = '15';
    case Pix = '17';
    case Transferencia = '18';
    case SemPagamento = '90';

    public function label(): string
    {
        return match ($this) {
            self::Dinheiro => 'Dinheiro',
            self::Cheque => 'Cheque',
            self::CartaoCredito => 'Cartão de crédito',
            self::CartaoDebito => 'Cartão de débito',
            self::Boleto => 'Boleto',
            self::Pix => 'PIX',
            self::Transferencia => 'Transferência bancária',
            self::SemPagamento => 'Sem pagamento (brinde, remessa)',
        };
    }

    /**
     * Formas que fazem sentido numa venda a prazo (geram as parcelas da nota).
     */
    public function aceitaPrazo(): bool
    {
        return in_array($this, [self::Boleto, self::CartaoCredito, self::Cheque, self::Transferencia, self::Pix], true);
    }

    /**
     * @return array<int, self>
     */
    public static function paraSelect(): array
    {
        return self::cases();
    }
}
