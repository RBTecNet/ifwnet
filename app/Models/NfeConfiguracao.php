<?php

namespace App\Models;

use App\Enums\Fiscal\AmbienteNfe;
use App\Enums\Fiscal\RegimeTributario;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Configuracao da nota de venda de um cedente.
 *
 * O ambiente aqui e independente do ambiente da nota de servico, e o regime tributario (CRT)
 * e escolhido explicitamente para a NF-e — nunca herdado de `cedentes.regime_tributario`.
 */
class NfeConfiguracao extends Model
{
    use HasFactory;

    protected $table = 'nfe_configuracoes';

    protected $attributes = [
        'ambiente_nfe' => 'homologacao',
        'nfe_habilitada' => false,
        'serie' => 1,
    ];

    protected $fillable = [
        'cedente_id',
        'nfe_habilitada',
        'ambiente_nfe',
        'crt',
        'serie',
        'natureza_operacao_padrao_id',
        'informacoes_complementares',
    ];

    protected function casts(): array
    {
        return [
            'nfe_habilitada' => 'boolean',
            'ambiente_nfe' => AmbienteNfe::class,
            'serie' => 'integer',
        ];
    }

    public function cedente(): BelongsTo
    {
        return $this->belongsTo(Cedente::class);
    }

    public function naturezaPadrao(): BelongsTo
    {
        return $this->belongsTo(NfeNaturezaOperacao::class, 'natureza_operacao_padrao_id');
    }

    /**
     * Regime tributario usado na nota de venda.
     *
     * Sem cast de enum de proposito: um valor invalido gravado a mao nao pode derrubar a tela —
     * ele vira null e o checklist de emissao cobra a correcao.
     */
    public function regimeTributario(): ?RegimeTributario
    {
        return RegimeTributario::tentarDe($this->crt);
    }

    public function isProducao(): bool
    {
        return $this->ambiente_nfe === AmbienteNfe::Producao;
    }
}
