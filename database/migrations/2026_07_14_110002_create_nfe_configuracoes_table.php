<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configuracao da nota de venda, uma por cedente.
 *
 * Existe separada de `fiscals` (que e da nota de servico) por dois motivos de seguranca:
 *
 * 1. `ambiente_nfe` e INDEPENDENTE de `fiscals.ambiente_nfse`. Uma empresa pode ja emitir nota
 *    de servico em producao e ainda estar testando a nota de venda em homologacao.
 * 2. `crt` e o regime tributario PARA A NOTA DE VENDA. Nao reaproveita `cedentes.regime_tributario`,
 *    cujos numeros significam coisas diferentes no cadastro e no motor de NFS-e — heranca que faria
 *    uma empresa do Lucro Real emitir nota como se fosse do Simples, com imposto errado.
 *
 * Enquanto `nfe_habilitada` for falso, o modulo inteiro fica invisivel para o cedente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfe_configuracoes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('cedente_id')->unique()->constrained('cedentes')->cascadeOnDelete();

            $table->boolean('nfe_habilitada')->default(false);
            $table->string('ambiente_nfe', 20)->default('homologacao');

            /** CRT: 1 Simples, 2 Simples acima do sublimite, 3 Regime Normal, 4 MEI. */
            $table->unsignedTinyInteger('crt')->nullable();

            $table->unsignedSmallInteger('serie')->default(1);
            $table->foreignId('natureza_operacao_padrao_id')->nullable()
                ->constrained('nfe_naturezas_operacao')->nullOnDelete();

            $table->text('informacoes_complementares')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfe_configuracoes');
    }
};
