<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tributo_credenciais', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cedente_id')->constrained('cedentes')->restrictOnDelete();
            $table->string('ambiente', 20);
            $table->char('raiz', 8);
            $table->char('identificador', 64);
            $table->text('credencial');
            $table->timestamps();
            $table->unique(['cedente_id', 'ambiente']);
        });

        Schema::create('tributo_coletas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cedente_id')->constrained('cedentes')->restrictOnDelete();
            $table->char('raiz', 8);
            $table->string('ambiente', 20);
            $table->string('tributo', 3);
            $table->string('recurso', 24);
            $table->string('fonte', 12);
            $table->string('status', 24);
            $table->char('credencial_id', 64)->nullable();
            $table->string('tiquete')->nullable();
            $table->string('erro')->nullable();
            $table->unsignedInteger('registros')->default(0);
            $table->timestamp('proxima_consulta')->nullable();
            $table->timestamp('concluida_em')->nullable();
            $table->longText('arquivo')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->timestamps();
            $table->index(['credencial_id', 'recurso', 'created_at'], 'coleta_cota');
            $table->index(['status', 'proxima_consulta']);
            $table->index(['cedente_id', 'ambiente', 'tributo', 'recurso'], 'coleta_empresa');
        });

        Schema::create('tributo_registros', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('coleta_id')->constrained('tributo_coletas')->restrictOnDelete();
            $table->foreignId('cedente_id')->constrained('cedentes')->restrictOnDelete();
            $table->char('raiz', 8);
            $table->string('ambiente', 20);
            $table->string('tributo', 3);
            $table->string('recurso', 24);
            $table->string('competencia', 7);
            $table->char('identidade', 64)->unique();
            $table->string('chave', 100)->nullable();
            $table->string('atualizacao', 32);
            $table->boolean('credito');
            $table->boolean('debito');
            $table->json('detalhes');
            $table->json('valores');
            $table->timestamps();
            $table->index(['cedente_id', 'ambiente', 'tributo', 'competencia', 'recurso'], 'apuracao_periodo');
            $table->index(['cedente_id', 'chave']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tributo_registros');
        Schema::dropIfExists('tributo_coletas');
        Schema::dropIfExists('tributo_credenciais');
    }
};
