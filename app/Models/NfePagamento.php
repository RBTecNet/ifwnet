<?php

namespace App\Models;

use App\Enums\Fiscal\FormaPagamentoNfe;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NfePagamento extends Model
{
    use HasFactory;

    protected $table = 'nfe_pagamentos';

    protected $fillable = [
        'nfe_id',
        'forma',
        'integracao',
        'a_prazo',
        'valor',
    ];

    protected function casts(): array
    {
        return [
            'integracao' => 'array',
            'forma' => FormaPagamentoNfe::class,
            'a_prazo' => 'boolean',
            'valor' => 'decimal:2',
        ];
    }

    public function nfe(): BelongsTo
    {
        return $this->belongsTo(Nfe::class);
    }
}
