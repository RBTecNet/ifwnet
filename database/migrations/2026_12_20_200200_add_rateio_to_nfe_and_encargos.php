<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nfes', function (Blueprint $table): void {
            $table->decimal('valor_seguro', 15, 2)->default(0);
            $table->decimal('outras_despesas', 15, 2)->default(0);
        });
        Schema::table('nfe_itens', function (Blueprint $table): void {
            $table->decimal('valor_frete', 15, 2)->default(0);
            $table->decimal('valor_seguro', 15, 2)->default(0);
            $table->decimal('outras_despesas', 15, 2)->default(0);
        });
        Schema::table('encargos', function (Blueprint $table): void {
            $table->string('recebimento_grupo', 100)->nullable();
            $table->index(['cedente_id', 'recebimento_grupo']);
        });
    }

    public function down(): void
    {
        Schema::table('encargos', function (Blueprint $table): void {
            $table->dropIndex(['cedente_id', 'recebimento_grupo']);
            $table->dropColumn('recebimento_grupo');
        });
        Schema::table('nfe_itens', function (Blueprint $table): void {
            $table->dropColumn(['valor_frete', 'valor_seguro', 'outras_despesas']);
        });
        Schema::table('nfes', function (Blueprint $table): void {
            $table->dropColumn(['valor_seguro', 'outras_despesas']);
        });
    }
};
