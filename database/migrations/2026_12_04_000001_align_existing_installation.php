<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('nfe_nsu_sincronizacoes', 'ultima_sincronizacao_ok_em')) {
            Schema::table('nfe_nsu_sincronizacoes', fn (Blueprint $t) => $t->timestamp('ultima_sincronizacao_ok_em')->nullable());
        }
    }

    public function down(): void {}
};
