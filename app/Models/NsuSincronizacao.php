<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Controle/cursor da sincronização de DFe por NSU de um cedente.
 *
 * O cursor `ultimo_nsu` é persistido a cada página processada, garantindo resumabilidade:
 * uma falha no meio de um ciclo retoma do ponto exato no próximo agendamento.
 *
 * @property int $cedente_id
 * @property int $ultimo_nsu
 * @property string $status
 */
class NsuSincronizacao extends Model
{
    use HasFactory;

    protected $table = 'nsu_sincronizacoes';

    public const STATUS_OCIOSO = 'ocioso';

    public const STATUS_EXECUTANDO = 'executando';

    public const STATUS_ERRO = 'erro';

    protected $fillable = [
        'proxima_execucao_em',
        'cedente_id',
        'ultimo_nsu',
        'status',
        'ultima_execucao_em',
        'ultima_sincronizacao_ok_em',
        'documentos_ultimo_ciclo',
        'documentos_total',
        'ultima_mensagem_erro',
    ];

    protected function casts(): array
    {
        return [
            'proxima_execucao_em' => 'datetime',
            'cedente_id' => 'integer',
            'ultimo_nsu' => 'integer',
            'documentos_ultimo_ciclo' => 'integer',
            'documentos_total' => 'integer',
            'ultima_execucao_em' => 'datetime',
            'ultima_sincronizacao_ok_em' => 'datetime',
        ];
    }

    public function cedente(): BelongsTo
    {
        return $this->belongsTo(Cedente::class);
    }
}
