<?php

namespace App\Models;

use App\Enums\Fiscal\ManifestacaoDestinatario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Nota emitida contra o CNPJ da empresa (uma compra dela).
 */
class NfeRecebida extends Model
{
    protected $hidden = ['xml_path'];

    use HasFactory;

    public const TIPO_RESUMO = 'resumo';

    public const TIPO_COMPLETO = 'completo';

    protected $table = 'nfe_recebidas';

    protected $fillable = [
        'cedente_id',
        'nsu',
        'chave_acesso',
        'tipo',
        'cnpj_emitente',
        'nome_emitente',
        'valor_total',
        'emitida_em',
        'manifestacao',
        'manifestada_em',
        'situacao',
        'xml_path',
    ];

    protected function casts(): array
    {
        return [
            'nsu' => 'integer',
            'valor_total' => 'decimal:2',
            'emitida_em' => 'datetime',
            'manifestada_em' => 'datetime',
            'manifestacao' => ManifestacaoDestinatario::class,
        ];
    }

    public function cedente(): BelongsTo
    {
        return $this->belongsTo(Cedente::class);
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(NfeRecebidaEvento::class);
    }

    /**
     * Notas que a empresa ainda nao respondeu. Sao as que merecem atencao: entre elas pode estar
     * uma nota emitida indevidamente contra o CNPJ.
     *
     * @param  Builder<NfeRecebida>  $query
     */
    public function scopeSemManifestacao(Builder $query): void
    {
        $query->whereNull('manifestacao');
    }

    /**
     * A Receita so libera o XML completo depois que a empresa se manifesta.
     */
    public function temXmlCompleto(): bool
    {
        return $this->tipo === self::TIPO_COMPLETO && filled($this->xml_path);
    }

    /**
     * Uma resposta definitiva (confirmar, desconhecer, não realizada) nao pode ser trocada depois.
     */
    public function podeManifestar(): bool
    {
        return $this->manifestacao === null || ! $this->manifestacao->isDefinitiva();
    }
}
