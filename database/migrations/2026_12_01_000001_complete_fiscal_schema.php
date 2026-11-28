<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nfes', fn (Blueprint $t) => $t->unsignedBigInteger('cobranca_id')->nullable());
        Schema::table('nfe_nsu_sincronizacoes', function (Blueprint $t) {
            $t->unsignedInteger('documentos_ultimo_ciclo')->default(0);
            $t->unsignedBigInteger('documentos_total')->default(0);
            $t->text('ultima_mensagem')->nullable();
            $t->timestamp('ultima_sincronizacao_ok_em')->nullable();
        });
        Schema::create('nfse_dps_sequencias', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cedente_id')->constrained('cedentes');
            $t->string('ambiente');
            $t->unsignedInteger('serie');
            $t->unsignedBigInteger('proximo_numero')->default(1);
            $t->unique(['cedente_id', 'ambiente', 'serie']);
        });
        Schema::create('api_operations', function (Blueprint $t) {
            $t->id();
            $t->string('scope');
            $t->string('key');
            $t->string('hash', 64);
            $t->string('state')->default('processing');
            $t->unsignedSmallInteger('status')->nullable();
            $t->longText('response')->nullable();
            $t->timestamps();
            $t->unique(['scope', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_operations');
        Schema::dropIfExists('nfse_dps_sequencias');
        Schema::table('nfe_nsu_sincronizacoes', fn (Blueprint $t) => $t->dropColumn(['documentos_ultimo_ciclo', 'documentos_total', 'ultima_mensagem']));
        Schema::table('nfes', fn (Blueprint $t) => $t->dropColumn('cobranca_id'));
    }
};
