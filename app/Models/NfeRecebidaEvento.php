<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NfeRecebidaEvento extends Model
{
    use HasFactory;

    protected $table = 'nfe_recebida_eventos';

    protected $fillable = [
        'nfe_recebida_id',
        'tipo',
        'descricao',
        'protocolo',
        'codigo_retorno',
        'motivo_retorno',
        'user_id',
    ];

    public function nfeRecebida(): BelongsTo
    {
        return $this->belongsTo(NfeRecebida::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
