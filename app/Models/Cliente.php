<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Cliente extends Model
{
    protected $table = 'clientes';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [];
    }

    public function documentoNumerico(): string
    {
        return preg_replace('/\D/', '', $this->cnpj ?: $this->cpf ?: '');
    }

    public function indicadorInscricaoEstadual(): int
    {
        return $this->indicador_ie ?? (filled($this->ie) && strtoupper($this->ie) !== 'ISENTO' ? 1 : 9);
    }
}
