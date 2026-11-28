<?php

namespace App\Models;

use App\Enums\Fiscal\OrigemMercadoria;
use App\Enums\UnidadeMedida;
use Illuminate\Database\Eloquent\Model;

class Produto extends Model
{
    protected $table = 'produtos';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['origem' => OrigemMercadoria::class, 'unidade' => UnidadeMedida::class, 'ativo' => 'boolean'];
    }
}
