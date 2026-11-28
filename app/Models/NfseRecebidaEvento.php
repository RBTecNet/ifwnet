<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Evento de uma NFS-e recebida (cancelamento, confirmação, bloqueio etc.).
 *
 * @property int $cedente_id
 * @property int $nsu
 * @property string $chave_acesso
 * @property string $tipo_evento
 */
class NfseRecebidaEvento extends Model
{
    use HasFactory;

    /**
     * Rótulos pt-BR de cada TipoEvento do envelope do ADN (README §3.5).
     *
     * @var array<string, string>
     */
    public const ROTULOS = [
        'CANCELAMENTO' => 'Cancelamento',
        'SOLICITACAO_CANCELAMENTO_ANALISE_FISCAL' => 'Solicitação de cancelamento (análise fiscal)',
        'CANCELAMENTO_POR_SUBSTITUICAO' => 'Cancelamento por substituição',
        'CANCELAMENTO_DEFERIDO_ANALISE_FISCAL' => 'Cancelamento deferido (análise fiscal)',
        'CANCELAMENTO_INDEFERIDO_ANALISE_FISCAL' => 'Cancelamento indeferido (análise fiscal)',
        'CONFIRMACAO_PRESTADOR' => 'Confirmação do prestador',
        'REJEICAO_PRESTADOR' => 'Rejeição do prestador',
        'CONFIRMACAO_TOMADOR' => 'Confirmação do tomador',
        'REJEICAO_TOMADOR' => 'Rejeição do tomador',
        'CONFIRMACAO_INTERMEDIARIO' => 'Confirmação do intermediário',
        'REJEICAO_INTERMEDIARIO' => 'Rejeição do intermediário',
        'CONFIRMACAO_TACITA' => 'Confirmação tácita',
        'ANULACAO_REJEICAO' => 'Anulação de rejeição',
        'CANCELAMENTO_POR_OFICIO' => 'Cancelamento por ofício',
        'BLOQUEIO_POR_OFICIO' => 'Bloqueio por ofício',
        'DESBLOQUEIO_POR_OFICIO' => 'Desbloqueio por ofício',
        'INCLUSAO_NFSE_DAN' => 'Inclusão de NFS-e no DAN',
        'TRIBUTOS_NFSE_RECOLHIDOS' => 'Tributos da NFS-e recolhidos',
    ];

    protected $fillable = [
        'cedente_id',
        'nsu',
        'chave_acesso',
        'tipo_evento',
        'codigo_evento',
        'sequencia',
        'data_evento',
        'motivo',
        'xml',
    ];

    protected function casts(): array
    {
        return [
            'cedente_id' => 'integer',
            'nsu' => 'integer',
            'sequencia' => 'integer',
            'data_evento' => 'datetime',
        ];
    }

    public function cedente(): BelongsTo
    {
        return $this->belongsTo(Cedente::class);
    }

    public function rotulo(): string
    {
        return self::ROTULOS[$this->tipo_evento] ?? $this->tipo_evento;
    }
}
