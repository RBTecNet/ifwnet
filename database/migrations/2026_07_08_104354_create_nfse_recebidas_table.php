<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfse_recebidas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('cedente_id')->constrained('cedentes');

            // Controle de distribuição
            $table->unsignedBigInteger('nsu');                    // NSU que entregou a nota
            $table->string('chave_acesso', 50);
            $table->string('direcao', 10);                        // emitida | tomada (D4)
            $table->string('situacao', 20)->default('normal');    // normal|cancelada|substituida|bloqueada (D5)

            // Identificação interna da nota
            $table->string('numero_nfse', 20)->nullable();
            $table->string('serie_nfse', 10)->nullable();
            $table->string('codigo_verificacao', 40)->nullable();
            $table->dateTime('data_emissao')->nullable();         // infDPS/dhEmi (fallback infNFSe/dhProc)
            $table->dateTime('data_geracao_nsu')->nullable();     // DataHoraGeracao do envelope

            // Prestador
            $table->string('prestador_documento', 14);
            $table->string('prestador_nome')->nullable();

            // Tomador (pode não existir)
            $table->string('tomador_documento', 14)->nullable();
            $table->string('tomador_nome')->nullable();

            // Valores
            $table->decimal('valor_servico', 15, 2)->nullable();
            $table->decimal('valor_iss', 15, 2)->nullable();
            $table->decimal('valor_liquido', 15, 2)->nullable();

            // XML bruto devolvido pelo webservice (já descompactado)
            $table->longText('xml');

            $table->timestamps();

            $table->unique(['cedente_id', 'chave_acesso']);
            $table->unique(['cedente_id', 'nsu']);
            $table->index(['cedente_id', 'direcao', 'data_emissao']); // filtros da tela Fiscal
            $table->index(['cedente_id', 'numero_nfse']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_recebidas');
    }
};
