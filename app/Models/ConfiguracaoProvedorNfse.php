<?php

namespace App\Models;

use App\NotaNacional\Support\ProvedorUrlGuard;
use Illuminate\Database\Eloquent\Model;

class ConfiguracaoProvedorNfse extends Model
{
    protected $table = 'configuracao_provedores_nfse';

    protected $fillable = [
        'ambiente',
        'adn_recepcao_url',
        'adn_distribuicao_url',
        'sefin_url',
        'timeout',
        'connect_timeout',
        'tentativas_retry',
        'ativo',
    ];

    protected $casts = [
        'ativo' => 'boolean',
        'timeout' => 'integer',
        'connect_timeout' => 'integer',
        'tentativas_retry' => 'integer',
    ];

    /**
     * M7: valida as URLs contra a allowlist de domínios governamentais ao salvar. Auditoria de
     * alteração (quem/quando) é coberta pela trilha de timestamps + logs do ProvedorUrlGuard.
     */
    protected static function booted(): void
    {
        static::saving(function (self $config): void {
            ProvedorUrlGuard::assertPermitida($config->adn_recepcao_url, 'adn_recepcao_url');
            ProvedorUrlGuard::assertPermitida($config->adn_distribuicao_url, 'adn_distribuicao_url');
            ProvedorUrlGuard::assertPermitida($config->sefin_url, 'sefin_url');
        });
    }

    /**
     * Busca a configuração ativa para o ambiente informado.
     *
     * O tenant pode ser dito explicitamente: em fila e console não há usuário autenticado,
     * e sem o filtro a consulta devolveria a configuração de OUTRA empresa — endereço de
     * transmissão fiscal trocado é o tipo de erro que não pode depender do contexto.
     */
    public static function paraAmbiente(string $ambiente, ?int $tenantId = null): ?self
    {
        return self::query()
            ->when($tenantId !== null, fn ($query) => $query
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId))
            ->where('ambiente', $ambiente)
            ->where('ativo', true)
            ->first();
    }
}
