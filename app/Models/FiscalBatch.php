<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FiscalBatch extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['arquivo'];

    protected function casts(): array
    {
        return ['itens' => 'array', 'resultados' => 'array'];
    }
}
