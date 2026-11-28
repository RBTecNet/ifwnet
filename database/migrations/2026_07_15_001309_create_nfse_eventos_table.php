<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('nfses', function (Blueprint $table): void {
            $table->unsignedBigInteger('cobranca_id')->nullable()->change();
        });

        Schema::create('nfse_eventos', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->foreignId('nfse_id')->constrained('nfses')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('tipo', 20);
            $table->string('status', 20);
            $table->string('motivo_codigo', 2);
            $table->string('motivo');
            $table->string('protocolo')->nullable();
            $table->longText('xml_pedido')->nullable();
            $table->longText('xml_evento')->nullable();
            $table->json('retorno')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('nfse_eventos');

        Schema::table('nfses', function (Blueprint $table): void {
            $table->unsignedBigInteger('cobranca_id')->nullable(false)->change();
        });
    }
};
