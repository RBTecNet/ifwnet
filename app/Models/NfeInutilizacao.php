<?php

namespace App\Models;

use App\Enums\Fiscal\AmbienteNfe;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Inutilizacao de numeracao: avisa a Receita que uma faixa de numeros nunca virou nota.
 *
 * Serve para explicar buracos na sequencia. A Receita cobra explicacao para numero que sumiu.
 */
class NfeInutilizacao extends Model
{
    use HasFactory;

    public const STATUS_PENDENTE = 'pendente';

    public const STATUS_REGISTRADA = 'registrada';

    public const STATUS_RECUSADA = 'recusada';

    protected $table = 'nfe_inutilizacoes';

    protected $fillable = [
        'modelo',
        'cedente_id',
        'ambiente',
        'serie',
        'numero_inicial',
        'numero_final',
        'justificativa',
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
            'modelo' => 'integer',
            'ambiente' => AmbienteNfe::class,
            'serie' => 'integer',
            'numero_inicial' => 'integer',
            'numero_final' => 'integer',
        ];
    }

    public function cedente(): BelongsTo
    {
        return $this->belongsTo(Cedente::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function faixaFormatada(): string
    {
        return $this->numero_inicial === $this->numero_final
            ? "Nota {$this->numero_inicial}"
            : "Notas {$this->numero_inicial} a {$this->numero_final}";
    }
}
