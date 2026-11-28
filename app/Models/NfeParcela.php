<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NfeParcela extends Model
{
    use HasFactory;

    protected $table = 'nfe_parcelas';

    protected $fillable = [
        'nfe_id',
        'numero',
        'vencimento',
        'valor',
    ];

    protected function casts(): array
    {
        return [
            'vencimento' => 'date',
            'valor' => 'decimal:2',
        ];
    }

    public function nfe(): BelongsTo
    {
        return $this->belongsTo(Nfe::class);
    }
}
