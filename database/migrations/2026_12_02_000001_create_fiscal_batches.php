<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users');
            $t->string('tipo');
            $t->string('acao');
            $t->string('status')->default('pendente');
            $t->json('itens');
            $t->json('resultados')->nullable();
            $t->string('arquivo')->nullable();
            $t->timestamps();
        });
        Schema::create('dfe_inbox', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cedente_id')->constrained('cedentes');
            $t->string('tipo');
            $t->string('ambiente');
            $t->unsignedBigInteger('nsu');
            $t->longText('conteudo');
            $t->timestamps();
            $t->unique(['cedente_id', 'tipo', 'ambiente', 'nsu']);
        });
        Schema::table('nsu_sincronizacoes', fn (Blueprint $t) => $t->timestamp('proxima_execucao_em')->nullable());
    }

    public function down(): void
    {
        Schema::table('nsu_sincronizacoes', fn (Blueprint $t) => $t->dropColumn('proxima_execucao_em'));
        Schema::dropIfExists('dfe_inbox');
        Schema::dropIfExists('fiscal_batches');
    }
};
