<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sequencia de numeracao da NF-e, por cedente, serie e ambiente.
 *
 * Mesmo padrao de `nfse_dps_sequencias`: o proximo numero e obtido com SELECT ... FOR UPDATE
 * dentro de transacao, para dois workers nunca gerarem o mesmo numero (o que a SEFAZ recusa
 * como duplicidade).
 *
 * O ambiente entra na chave porque homologacao e producao tem numeracoes independentes — as
 * notas de teste nao podem consumir os numeros das notas de verdade.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfe_numeracoes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('cedente_id')->constrained('cedentes')->cascadeOnDelete();
            $table->unsignedSmallInteger('serie');
            $table->string('ambiente', 20);
            $table->unsignedInteger('proximo_numero')->default(1);
            $table->timestamps();

            $table->unique(['cedente_id', 'serie', 'ambiente']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfe_numeracoes');
    }
};
