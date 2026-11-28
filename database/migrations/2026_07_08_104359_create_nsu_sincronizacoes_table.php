<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nsu_sincronizacoes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('cedente_id')->unique()->constrained('cedentes');
            $table->unsignedBigInteger('ultimo_nsu')->default(0);   // maior NSU já processado
            $table->string('status', 20)->default('ocioso');        // ocioso|executando|erro
            $table->dateTime('ultima_execucao_em')->nullable();
            $table->dateTime('ultima_sincronizacao_ok_em')->nullable();
            $table->unsignedInteger('documentos_ultimo_ciclo')->default(0);
            $table->unsignedBigInteger('documentos_total')->default(0);
            $table->text('ultima_mensagem_erro')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nsu_sincronizacoes');
    }
};
