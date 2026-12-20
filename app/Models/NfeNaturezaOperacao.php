<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * O "tipo de venda" que o usuario escolhe. Guarda os codigos tecnicos da nota para que
 * ninguem precise decorar CFOP.
 */
class NfeNaturezaOperacao extends Model
{
    use HasFactory;

    protected $table = 'nfe_naturezas_operacao';

    protected $fillable = [
        'project_id',
        'nome',
        'descricao',
        'cfop_dentro_estado',
        'cfop_fora_estado',
        'csosn_padrao',
        'cst_padrao',
        'informacoes_complementares',
        'movimenta_estoque',
        'exige_nota_referenciada',
        'exige_substituicao_tributaria',
        'exige_ipi',
        'ativo',
    ];

    protected function casts(): array
    {
        return [
            'movimenta_estoque' => 'boolean',
            'exige_nota_referenciada' => 'boolean',
            'exige_substituicao_tributaria' => 'boolean',
            'exige_ipi' => 'boolean',
            'ativo' => 'boolean',
        ];
    }

    /**
     * @param  Builder<NfeNaturezaOperacao>  $query
     */
    public function scopeAtivas(Builder $query): void
    {
        $query->where('ativo', true);
    }

    /**
     * CFOP correto conforme a venda fique dentro ou saia do estado do emitente.
     */
    public function cfopPara(string $ufEmitente, string $ufDestinatario): string
    {
        return strtoupper(trim($ufEmitente)) === strtoupper(trim($ufDestinatario))
            ? $this->cfop_dentro_estado
            : $this->cfop_fora_estado;
    }

    /**
     * Naturezas que dependem de imposto ainda nao suportado pelo modulo.
     */
    public function foraDoEscopoAtual(): bool
    {
        return $this->exige_substituicao_tributaria || $this->exige_ipi;
    }
}
