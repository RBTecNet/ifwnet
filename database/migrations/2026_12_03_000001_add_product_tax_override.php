<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('produtos', fn (Blueprint $t) => $t->string('cst_csosn', 3)->nullable());
    }

    public function down(): void
    {
        Schema::table('produtos', fn (Blueprint $t) => $t->dropColumn('cst_csosn'));
    }
};
