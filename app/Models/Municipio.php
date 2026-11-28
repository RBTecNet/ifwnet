<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Municipio extends Model
{
    protected $table = 'municipios';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [];
    }
}
