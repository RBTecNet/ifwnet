<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cancelamento ou carta de correcao de uma nota autorizada.
 */
class NfeEvento extends Model
{
    use HasFactory;

    public const TIPO_CANCELAMENTO = 'cancelamento';

    public const TIPO_CARTA_CORRECAO = 'carta_correcao';

    public const STATUS_PENDENTE = 'pendente';

    public const STATUS_REGISTRADO = 'registrado';

    public const STATUS_RECUSADO = 'recusado';

    protected $table = 'nfe_eventos';

    protected $fillable = [
        'nfe_id',
        'tipo',
        'sequencia',
        'texto',
        'status',
        'protocolo',
        'codigo_retorno',
        'motivo_retorno',
        'motivo_amigavel',
        'xml_path',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'sequencia' => 'integer',
        ];
    }

    public function nfe(): BelongsTo
    {
        return $this->belongsTo(Nfe::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function tipoLabel(): string
    {
        return match ($this->tipo) {
            self::TIPO_CANCELAMENTO => 'Cancelamento',
            self::TIPO_CARTA_CORRECAO => 'Carta de correção',
            default => $this->tipo,
        };
    }
}
