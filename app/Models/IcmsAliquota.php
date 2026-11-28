<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Aliquota interna de ICMS de um estado. Só é lida por emitentes do Regime Normal.
 */
class IcmsAliquota extends Model
{
    use HasFactory;

    protected $table = 'icms_aliquotas';

    protected $fillable = [
        'uf',
        'aliquota_interna',
    ];

    protected function casts(): array
    {
        return [
            'aliquota_interna' => 'decimal:2',
        ];
    }
}
