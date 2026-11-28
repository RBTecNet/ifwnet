<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cursor da consulta de notas recebidas.
 *
 * A Receita entrega os documentos em ordem, numerados (NSU). Guardamos onde paramos para nunca
 * pedir de novo o que ja temos — e porque ela limita quem consulta demais.
 */
class NfeNsuSincronizacao extends Model
{
    use HasFactory;

    public const STATUS_OCIOSO = 'ocioso';

    public const STATUS_EXECUTANDO = 'executando';

    public const STATUS_ERRO = 'erro';

    protected $table = 'nfe_nsu_sincronizacoes';

    protected $fillable = [
        'cedente_id',
        'ultimo_nsu',
        'maximo_nsu',
        'documentos_ultimo_ciclo',
        'documentos_total',
        'status',
        'ultima_execucao_em',
        'ultima_sincronizacao_ok_em',
        'proxima_execucao_em',
        'ultimo_erro',
        'ultima_mensagem',
    ];

    protected function casts(): array
    {
        return [
            'ultimo_nsu' => 'integer',
            'maximo_nsu' => 'integer',
            'documentos_ultimo_ciclo' => 'integer',
            'documentos_total' => 'integer',
            'ultima_execucao_em' => 'datetime',
            'ultima_sincronizacao_ok_em' => 'datetime',
            'proxima_execucao_em' => 'datetime',
        ];
    }

    public function cedente(): BelongsTo
    {
        return $this->belongsTo(Cedente::class);
    }

    /**
     * A Receita pune consulta repetida quando nao ha nada novo. Enquanto a janela de espera nao
     * fecha, nem tentamos.
     */
    public function podeConsultarAgora(): bool
    {
        return $this->proxima_execucao_em === null || $this->proxima_execucao_em->isPast();
    }
}
