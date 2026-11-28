<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aliquotas internas de ICMS por estado.
 *
 * Usadas apenas por emitentes do Regime Normal (CRT 3), que destacam o imposto na nota.
 * Emitentes do Simples Nacional nao destacam ICMS e nunca leem esta tabela.
 * As aliquotas interestaduais (4%, 7% e 12%) sao regra fixa da legislacao e ficam no codigo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('icms_aliquotas', function (Blueprint $table) {
            $table->id();
            $table->char('uf', 2)->unique();
            $table->decimal('aliquota_interna', 5, 2);
            $table->timestamps();
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('icms_aliquotas');
    }
};
