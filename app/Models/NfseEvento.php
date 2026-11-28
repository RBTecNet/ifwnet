<?php

namespace App\Models;

use Database\Factories\NfseEventoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NfseEvento extends Model
{
    protected $hidden = ['xml_pedido', 'xml_evento'];

    /** @use HasFactory<NfseEventoFactory> */
    use HasFactory;

    protected $fillable = ['nfse_id', 'user_id', 'tipo', 'status', 'motivo_codigo', 'motivo', 'protocolo', 'xml_pedido', 'xml_evento', 'retorno'];

    protected function casts(): array
    {
        return ['nfse_id' => 'integer', 'user_id' => 'integer', 'retorno' => 'array'];
    }

    public function nfse(): BelongsTo
    {
        return $this->belongsTo(Nfse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
