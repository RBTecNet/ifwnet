<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Eventos posteriores a autorizacao: cancelamento e carta de correcao.
 *
 * Sao gravados mesmo quando falham — a tentativa de cancelar uma nota e informacao fiscal
 * relevante, e a justificativa precisa ficar registrada para auditoria.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfe_eventos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('nfe_id')->constrained('nfes')->cascadeOnDelete();

            /** cancelamento | carta_correcao */
            $table->string('tipo', 20);
            $table->unsignedSmallInteger('sequencia')->default(1);

            /** Justificativa do cancelamento ou texto da correcao. */
            $table->text('texto');

            $table->string('status', 20)->default('pendente');
            $table->string('protocolo', 30)->nullable();
            $table->string('codigo_retorno', 5)->nullable();
            $table->text('motivo_retorno')->nullable();
            $table->text('motivo_amigavel')->nullable();
            $table->string('xml_path', 500)->nullable();

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['nfe_id', 'tipo']);
        });

        Schema::create('nfe_inutilizacoes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('cedente_id')->constrained('cedentes')->restrictOnDelete();

            $table->string('ambiente', 20);
            $table->unsignedSmallInteger('serie');
            $table->unsignedInteger('numero_inicial');
            $table->unsignedInteger('numero_final');
            $table->text('justificativa');

            $table->string('status', 20)->default('pendente');
            $table->string('protocolo', 30)->nullable();
            $table->string('codigo_retorno', 5)->nullable();
            $table->text('motivo_retorno')->nullable();
            $table->text('motivo_amigavel')->nullable();
            $table->string('xml_path', 500)->nullable();

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfe_inutilizacoes');
        Schema::dropIfExists('nfe_eventos');
    }
};
