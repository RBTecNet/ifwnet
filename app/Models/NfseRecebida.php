<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * NFS-e recebida via distribuição de DFe por NSU (ADN da NFS-e Nacional).
 *
 * @property int $cedente_id
 * @property int $nsu
 * @property string $chave_acesso
 * @property string $direcao
 * @property string $situacao
 */
class NfseRecebida extends Model
{
    protected $hidden = ['xml'];

    use HasFactory;

    public const DIRECAO_EMITIDA = 'emitida';

    public const DIRECAO_TOMADA = 'tomada';

    public const SITUACAO_NORMAL = 'normal';

    public const SITUACAO_CANCELADA = 'cancelada';

    public const SITUACAO_SUBSTITUIDA = 'substituida';

    public const SITUACAO_BLOQUEADA = 'bloqueada';

    protected $fillable = [
        'cedente_id',
        'nsu',
        'chave_acesso',
        'direcao',
        'situacao',
        'numero_nfse',
        'serie_nfse',
        'codigo_verificacao',
        'data_emissao',
        'data_geracao_nsu',
        'prestador_documento',
        'prestador_nome',
        'tomador_documento',
        'tomador_nome',
        'valor_servico',
        'valor_iss',
        'valor_liquido',
        'xml',
    ];

    protected function casts(): array
    {
        return [
            'cedente_id' => 'integer',
            'nsu' => 'integer',
            'data_emissao' => 'datetime',
            'data_geracao_nsu' => 'datetime',
            'valor_servico' => 'decimal:2',
            'valor_iss' => 'decimal:2',
            'valor_liquido' => 'decimal:2',
        ];
    }

    public function cedente(): BelongsTo
    {
        return $this->belongsTo(Cedente::class);
    }

    /**
     * Eventos da nota, vinculados pela chave de acesso composta (D2 — sem FK de id).
     *
     * ATENÇÃO: a constraint por `cedente_id` usa o valor da linha corrente. Isso funciona no
     * carregamento LAZY (`$nota->eventos`, com o model já hidratado), mas NÃO em eager-load
     * (`->with('eventos')`) — no eager-load a relação é montada sobre uma instância vazia e
     * `cedente_id` fica nulo. A tela Fiscal usa lazy load por linha (dataset já restrito a um
     * cedente e página pequena).
     */
    public function eventos(): HasMany
    {
        return $this->hasMany(NfseRecebidaEvento::class, 'chave_acesso', 'chave_acesso')
            ->where('cedente_id', $this->cedente_id)
            ->orderBy('data_evento');
    }

    public function estaCancelada(): bool
    {
        return $this->situacao === self::SITUACAO_CANCELADA;
    }

    public function ultimoEvento(): ?NfseRecebidaEvento
    {
        return $this->eventos()->reorder()->orderByDesc('data_evento')->orderByDesc('sequencia')->first();
    }
}
