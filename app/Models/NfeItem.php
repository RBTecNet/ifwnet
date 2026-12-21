<?php

namespace App\Models;

use App\Enums\Fiscal\OrigemMercadoria;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Item da nota — fotografia do produto no momento da emissao.
 */
class NfeItem extends Model
{
    use HasFactory;

    protected $table = 'nfe_itens';

    protected $fillable = [
        'nfe_id',
        'produto_id',
        'ordem',
        'codigo',
        'descricao',
        'ncm',
        'cest',
        'gtin',
        'unidade',
        'cfop',
        'origem',
        'cst_csosn',
        'quantidade',
        'valor_unitario',
        'valor_seguro',
        'outras_despesas',
        'valor_frete',
        'valor_desconto',
        'valor_total',
        'icms_base',
        'icms_aliquota',
        'icms_valor',
    ];

    protected function casts(): array
    {
        return [
            'origem' => OrigemMercadoria::class,
            'quantidade' => 'decimal:4',
            'valor_unitario' => 'decimal:4',
            'valor_seguro' => 'decimal:2',
            'outras_despesas' => 'decimal:2',
            'valor_frete' => 'decimal:2',
            'valor_desconto' => 'decimal:2',
            'valor_total' => 'decimal:2',
            'icms_base' => 'decimal:2',
            'icms_aliquota' => 'decimal:2',
            'icms_valor' => 'decimal:2',
        ];
    }

    public function nfe(): BelongsTo
    {
        return $this->belongsTo(Nfe::class);
    }

    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
    }

    /**
     * A NF-e exige um valor no campo de codigo de barras mesmo quando o produto nao tem um.
     */
    public function gtinParaNota(): string
    {
        $gtin = preg_replace('/\D/', '', (string) $this->gtin) ?? '';

        return in_array(strlen($gtin), [8, 12, 13, 14], true) ? $gtin : 'SEM GTIN';
    }
}
