<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Item da nota.
 *
 * Tudo aqui e FOTOGRAFIA do produto no instante da emissao (descricao, NCM, origem, preco,
 * codigo tributario). O produto pode ser renomeado ou reclassificado depois; a nota autorizada
 * precisa continuar contando a mesma historia que foi enviada a SEFAZ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfe_itens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('nfe_id')->constrained('nfes')->cascadeOnDelete();
            $table->foreignId('produto_id')->nullable()->constrained('produtos')->nullOnDelete();

            $table->unsignedSmallInteger('ordem');

            $table->string('codigo', 60);
            $table->string('descricao', 255);
            $table->string('ncm', 8);
            $table->string('cest', 7)->nullable();
            $table->string('gtin', 14)->nullable();
            $table->string('unidade', 6);
            $table->char('cfop', 4);
            $table->unsignedTinyInteger('origem');
            $table->string('cst_csosn', 4);

            $table->decimal('quantidade', 15, 4);
            $table->decimal('valor_unitario', 15, 4);
            $table->decimal('valor_desconto', 15, 2)->default(0);
            $table->decimal('valor_total', 15, 2);

            $table->decimal('icms_base', 15, 2)->default(0);
            $table->decimal('icms_aliquota', 5, 2)->default(0);
            $table->decimal('icms_valor', 15, 2)->default(0);

            $table->timestamps();

            $table->index(['nfe_id', 'ordem']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfe_itens');
    }
};
