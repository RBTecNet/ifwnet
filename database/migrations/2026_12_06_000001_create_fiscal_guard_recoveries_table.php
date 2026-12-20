<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_guard_recoveries', function (Blueprint $table) {
            $table->id();
            $table->string('owner_hash', 64);
            $table->string('operador', 100);
            $table->string('motivo', 500);
            $table->string('referencia', 255);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_guard_recoveries');
    }
};
