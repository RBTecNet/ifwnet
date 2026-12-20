<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Proximo numero de nota disponivel para um cedente, serie e ambiente.
 * Quem incrementa e o SequenciaNfeService, sempre sob lock.
 */
class NfeNumeracao extends Model
{
    use HasFactory;

    protected $table = 'nfe_numeracoes';

    protected $fillable = [
        'modelo',
        'cedente_id',
        'serie',
        'ambiente',
        'proximo_numero',
    ];

    protected function casts(): array
    {
        return [
            'modelo' => 'integer',
            'serie' => 'integer',
            'proximo_numero' => 'integer',
        ];
    }

    public function cedente(): BelongsTo
    {
        return $this->belongsTo(Cedente::class);
    }
}
