<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('configuracao_provedores_nfse', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->enum('ambiente', ['homologacao', 'producao'])->index();
            $table->string('adn_recepcao_url');
            $table->string('adn_distribuicao_url');
            $table->string('sefin_url')->nullable();
            $table->unsignedSmallInteger('timeout')->default(30);
            $table->unsignedSmallInteger('connect_timeout')->default(10);
            $table->boolean('ativo')->default(true);
            $table->timestamps();

            // Regra de unicidade: Apenas 1 configuração ativa por ambiente
            $table->unique(['ambiente', 'ativo'], 'uk_provedor_ambiente_ativo_unico');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('configuracao_provedores_nfse');
    }
};
