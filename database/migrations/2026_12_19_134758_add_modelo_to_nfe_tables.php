<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nfes', function (Blueprint $table): void {
            $table->unsignedTinyInteger('modelo')->default(55);
            $table->unsignedBigInteger('cliente_id')->nullable()->change();
        });
        Schema::table('nfes', function (Blueprint $table): void {
            $table->unique(['cedente_id', 'ambiente', 'modelo', 'serie', 'numero'], 'nfes_modelo_numeracao_unica');
            $table->dropUnique('nfes_numeracao_unica');
        });
        Schema::table('nfe_numeracoes', function (Blueprint $table): void {
            $table->unsignedTinyInteger('modelo')->default(55);
            $table->unique(['cedente_id', 'serie', 'ambiente', 'modelo'], 'nfe_numeracoes_modelo_unica');
            $table->dropUnique(['cedente_id', 'serie', 'ambiente']);
        });
        Schema::table('nfe_pagamentos', function (Blueprint $table): void {
            $table->json('integracao')->nullable();
        });
        Schema::table('nfe_inutilizacoes', function (Blueprint $table): void {
            $table->unsignedTinyInteger('modelo')->default(55);
        });
    }

    public function down(): void
    {
        foreach (['nfes', 'nfe_numeracoes', 'nfe_inutilizacoes'] as $tabela) {
            if (DB::table($tabela)->where('modelo', 65)->exists()) {
                throw new RuntimeException('A reversão perderia dados de NFC-e.');
            }
        }

        Schema::table('nfe_pagamentos', function (Blueprint $table): void {
            $table->dropColumn('integracao');
        });
        Schema::table('nfes', function (Blueprint $table): void {
            $table->unique(['cedente_id', 'ambiente', 'serie', 'numero'], 'nfes_numeracao_unica');
            $table->dropUnique('nfes_modelo_numeracao_unica');
            $table->dropColumn('modelo');
            $table->unsignedBigInteger('cliente_id')->nullable(false)->change();
        });
        Schema::table('nfe_numeracoes', function (Blueprint $table): void {
            $table->unique(['cedente_id', 'serie', 'ambiente']);
            $table->dropUnique('nfe_numeracoes_modelo_unica');
            $table->dropColumn('modelo');
        });
        Schema::table('nfe_inutilizacoes', function (Blueprint $table): void {
            $table->dropColumn('modelo');
        });
    }
};
