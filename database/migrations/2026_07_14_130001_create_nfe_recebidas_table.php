<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas emitidas CONTRA o CNPJ da empresa (as compras dela).
 *
 * Serve a dois propositos: ver o que os fornecedores emitiram, e — mais importante — descobrir
 * nota emitida indevidamente contra a empresa, que so aparece por aqui.
 *
 * A Receita entrega primeiro um RESUMO da nota; o XML completo so e liberado depois que a
 * empresa se manifesta dizendo que esta ciente da operacao.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfe_nsu_sincronizacoes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('cedente_id')->unique()->constrained('cedentes')->cascadeOnDelete();

            /** Cursor: o ultimo numero sequencial que a Receita ja nos entregou. */
            $table->unsignedBigInteger('ultimo_nsu')->default(0);
            $table->unsignedBigInteger('maximo_nsu')->default(0);

            $table->string('status', 20)->default('ocioso');
            $table->timestamp('ultima_execucao_em')->nullable();
            /**
             * Quando a Receita responde "nenhum documento" (cStat 137), ela pune quem volta a
             * consultar antes da hora. Este campo guarda quando podemos tentar de novo.
             */
            $table->timestamp('proxima_execucao_em')->nullable();
            $table->text('ultimo_erro')->nullable();

            $table->timestamps();
        });

        Schema::create('nfe_recebidas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('cedente_id')->constrained('cedentes')->cascadeOnDelete();

            $table->unsignedBigInteger('nsu');
            $table->char('chave_acesso', 44)->nullable();

            /** resumo = só os dados principais; completo = o XML inteiro já liberado. */
            $table->string('tipo', 20)->default('resumo');

            $table->string('cnpj_emitente', 14)->nullable();
            $table->string('nome_emitente', 120)->nullable();
            $table->decimal('valor_total', 15, 2)->nullable();
            $table->timestamp('emitida_em')->nullable();

            /** O que a empresa respondeu à Receita sobre esta nota (a "manifestação"). */
            $table->string('manifestacao', 30)->nullable();
            $table->timestamp('manifestada_em')->nullable();

            $table->string('situacao', 20)->nullable();
            $table->string('xml_path', 500)->nullable();

            $table->timestamps();

            $table->unique(['cedente_id', 'nsu']);
            $table->index(['cedente_id', 'chave_acesso']);
        });

        Schema::create('nfe_recebida_eventos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('nfe_recebida_id')->constrained('nfe_recebidas')->cascadeOnDelete();

            $table->string('tipo', 40);
            $table->string('descricao', 255)->nullable();
            $table->string('protocolo', 30)->nullable();
            $table->string('codigo_retorno', 5)->nullable();
            $table->text('motivo_retorno')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfe_recebida_eventos');
        Schema::dropIfExists('nfe_recebidas');
        Schema::dropIfExists('nfe_nsu_sincronizacoes');
    }
};
