<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Como o cliente paga. O layout 4.00 da NF-e exige esta informacao — nota sem forma de
 * pagamento e rejeitada.
 *
 * Venda a prazo tambem gera as parcelas (duplicatas) no XML, montadas a partir daqui.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfe_pagamentos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('nfe_id')->constrained('nfes')->cascadeOnDelete();

            $table->string('forma', 2);
            $table->boolean('a_prazo')->default(false);
            $table->decimal('valor', 15, 2);
            $table->timestamps();
        });

        Schema::create('nfe_parcelas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('nfe_id')->constrained('nfes')->cascadeOnDelete();
            $table->unsignedSmallInteger('numero');
            $table->date('vencimento');
            $table->decimal('valor', 15, 2);
            $table->timestamps();

            $table->index(['nfe_id', 'numero']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfe_parcelas');
        Schema::dropIfExists('nfe_pagamentos');
    }
};
