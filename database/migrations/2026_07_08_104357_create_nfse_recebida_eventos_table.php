<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfse_recebida_eventos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('cedente_id')->constrained('cedentes');
            $table->unsignedBigInteger('nsu');
            $table->string('chave_acesso', 50);          // vínculo lógico com a nota (D2)
            $table->string('tipo_evento', 60);            // enum do envelope (TipoEvento)
            $table->string('codigo_evento', 10)->nullable();   // tpEvento do XML (ex: 101101)
            $table->unsignedInteger('sequencia')->nullable();  // nSeqEvento
            $table->dateTime('data_evento')->nullable();       // dhEvento
            $table->string('motivo', 500)->nullable();         // xMotivo (se houver)
            $table->longText('xml');
            $table->timestamps();

            $table->unique(['cedente_id', 'nsu']);
            $table->index(['cedente_id', 'chave_acesso']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_recebida_eventos');
    }
};
