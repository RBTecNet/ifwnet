<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Nfse extends Model
{
    protected $hidden = ['xml_dps', 'xml_assinado', 'xml_envio', 'xml_nfse'];

    use HasFactory;

    public const STATUS_PENDENTE = 'pendente';

    public const STATUS_PROCESSANDO = 'processando';

    public const STATUS_AUTORIZADA = 'autorizada';

    public const STATUS_REJEITADA = 'rejeitada';

    public const STATUS_CANCELADA = 'cancelada';

    public const STATUS_SUBSTITUIDA = 'substituida';

    protected $fillable = [
        'project_id',
        'cedente_id',
        'cobranca_id',
        'parcela_id',
        'chave_parcela',
        'chave_emissao_cobranca',
        'substitui_nfse_id',
        'status',
        'ambiente',
        'versao_schema',
        'processado_em',
        'tentativas_consulta',
        'chave_acesso',
        'numero_nfse',
        'serie_nfse',
        'codigo_verificacao',
        'data_emissao',
        'numero_dps',
        'serie_dps',
        'competencia',
        'xml_dps',
        'xml_assinado',
        'xml_envio',
        'xml_nfse',
        'mensagens_erro',
        'mensagens_alerta',
        'prestador_cnpj',
        'prestador_inscricao_municipal',
        'prestador_razao_social',
        'tomador_documento',
        'tomador_nome',
        'tomador_email',
        'tomador_telefone',
        'tomador_endereco',
        'descricao_servico',
        'codigo_tributacao_nacional',
        'codigo_tributacao_municipal',
        'codigo_nbs',
        'codigo_municipio_prestacao',
        'valor_servico',
        'nsu',
        'protocolo',
        'iss_retido',
        'valor_iss',
        'valor_pis',
        'valor_cofins',
        'valor_csll',
        'valor_liquido',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDENTE,
        'tentativas_consulta' => 0,
        'iss_retido' => false,
    ];

    protected function casts(): array
    {
        return [
            'cobranca_id' => 'integer',
            'chave_emissao_cobranca' => 'integer',
            'parcela_id' => 'integer',
            'chave_parcela' => 'integer',
            'substitui_nfse_id' => 'integer',
            'processado_em' => 'datetime',
            'data_emissao' => 'datetime',
            'competencia' => 'date',
            'tentativas_consulta' => 'integer',
            'nsu' => 'integer',
            'mensagens_erro' => 'array',
            'mensagens_alerta' => 'array',
            'iss_retido' => 'boolean',
            'valor_servico' => 'decimal:2',
            'valor_iss' => 'decimal:2',
            'valor_pis' => 'decimal:2',
            'valor_cofins' => 'decimal:2',
            'valor_csll' => 'decimal:2',
            'valor_liquido' => 'decimal:2',
        ];
    }

    public function cedente(): BelongsTo
    {
        return $this->belongsTo(Cedente::class);
    }

    /**
     * Parcela da nota, quando a cobrança emite NFS-e por parcela. Nula na nota da cobrança.
     */
    public function eventos(): HasMany
    {
        return $this->hasMany(NfseEvento::class);
    }

    public function nfseSubstituida(): BelongsTo
    {
        return $this->belongsTo(self::class, 'substitui_nfse_id');
    }

    public function nfseSubstituta(): HasOne
    {
        return $this->hasOne(self::class, 'substitui_nfse_id');
    }

    public function isPendente(): bool
    {
        return $this->status === self::STATUS_PENDENTE;
    }

    public function isAutorizada(): bool
    {
        return $this->status === self::STATUS_AUTORIZADA;
    }

    public function isRejeitada(): bool
    {
        return $this->status === self::STATUS_REJEITADA;
    }

    public function isCancelada(): bool
    {
        return $this->status === self::STATUS_CANCELADA;
    }

    public function isSubstituida(): bool
    {
        return $this->status === self::STATUS_SUBSTITUIDA;
    }
}
