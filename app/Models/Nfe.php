<?php

namespace App\Models;

use App\Enums\Fiscal\AmbienteNfe;
use App\Enums\Fiscal\NfeStatus;
use App\Enums\Fiscal\RegimeTributario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Nota de venda (NF-e 55 ou NFC-e 65).
 */
class Nfe extends Model
{
    protected $hidden = ['xml_path'];

    use HasFactory;
    use SoftDeletes;

    protected $table = 'nfes';

    protected $fillable = [
        'project_id',
        'modelo',
        'cedente_id',
        'cliente_id',
        'natureza_operacao_id',
        'orcamento_id',
        'cobranca_id',
        'status',
        'ambiente',
        'serie',
        'numero',
        'chave_acesso',
        'codigo_numerico',
        'crt',
        'indicador_ie_destinatario',
        'destino_operacao',
        'consumidor_final',
        'cfop',
        'valor_produtos',
        'valor_seguro',
        'outras_despesas',
        'valor_desconto',
        'valor_frete',
        'valor_icms',
        'valor_icms_base',
        'valor_total',
        'modalidade_frete',
        'informacoes_complementares',
        'chave_referenciada',
        'xml_path',
        'protocolo',
        'recibo',
        'codigo_retorno',
        'motivo_retorno',
        'motivo_amigavel',
        'tentativas',
        'transmitida_em',
        'autorizada_em',
        'cancelada_em',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'modelo' => 'integer',
            'nfce_origem_id' => 'integer',
            'encargo_id' => 'integer',
            'dados_debito' => 'array',
            'status' => NfeStatus::class,
            'ambiente' => AmbienteNfe::class,
            'consumidor_final' => 'boolean',
            'valor_produtos' => 'decimal:2',
            'valor_seguro' => 'decimal:2',
            'outras_despesas' => 'decimal:2',
            'valor_desconto' => 'decimal:2',
            'valor_frete' => 'decimal:2',
            'valor_icms' => 'decimal:2',
            'valor_icms_base' => 'decimal:2',
            'valor_total' => 'decimal:2',
            'transmitida_em' => 'datetime',
            'autorizada_em' => 'datetime',
            'cancelada_em' => 'datetime',
        ];
    }

    public function emitenteFiscal(): Cedente
    {
        $emitente = $this->cedente->noAmbienteNfe($this->ambiente, $this->modelo ?? 55);
        $emitente->debitoEncargo = $this->encargo_id !== null;

        return $emitente;
    }

    public function cedente(): BelongsTo
    {
        return $this->belongsTo(Cedente::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function naturezaOperacao(): BelongsTo
    {
        return $this->belongsTo(NfeNaturezaOperacao::class, 'natureza_operacao_id');
    }

    public function itens(): HasMany
    {
        return $this->hasMany(NfeItem::class)->orderBy('ordem');
    }

    public function pagamentos(): HasMany
    {
        return $this->hasMany(NfePagamento::class);
    }

    public function parcelas(): HasMany
    {
        return $this->hasMany(NfeParcela::class)->orderBy('numero');
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(NfeEvento::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @param  Builder<Nfe>  $query
     */
    public function scopeAutorizadas(Builder $query): void
    {
        $query->where('status', NfeStatus::Autorizada->value);
    }

    /**
     * Notas que a SEFAZ recebeu mas ainda nao respondeu. O watchdog vai atras delas.
     *
     * @param  Builder<Nfe>  $query
     */
    public function scopeAguardandoResposta(Builder $query): void
    {
        $query->whereIn('status', [
            NfeStatus::Transmitindo->value,
            NfeStatus::AguardandoRetorno->value,
        ]);
    }

    public function regimeTributario(): ?RegimeTributario
    {
        return RegimeTributario::tentarDe($this->crt);
    }

    public function isEditavel(): bool
    {
        return $this->status->isEditavel();
    }

    /**
     * A SEFAZ so aceita cancelamento dentro de um prazo (24h na maioria dos estados).
     * O aviso e informativo: quem decide se aceita e a SEFAZ, nao nos.
     */
    public function dentroDoPrazoDeCancelamento(): bool
    {
        if ($this->autorizada_em === null) {
            return false;
        }

        return $this->autorizada_em->diffInHours(now()) < 24;
    }

    public function podeSerCancelada(): bool
    {
        return $this->status === NfeStatus::Autorizada;
    }

    /**
     * Numero como aparece na nota impressa.
     */
    public function numeroFormatado(): string
    {
        if ($this->numero === null) {
            return 'Sem número';
        }

        return sprintf('%s / %d', str_pad((string) $this->numero, 9, '0', STR_PAD_LEFT), $this->serie);
    }

    public static function permissionPrefix(): string
    {
        return 'fiscal.nfe';
    }

    /**
     * Emitir e cancelar tem pesos diferentes, e mexer na configuracao muda o imposto de todas
     * as notas seguintes — por isso cada acao e uma permissao propria.
     *
     * @return array<int, string>
     */
    public static function extraPermissions(): array
    {
        return ['transmitir', 'cancelar', 'configurar'];
    }
}
