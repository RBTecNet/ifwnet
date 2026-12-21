<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('encargos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cedente_id')->constrained('cedentes')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('tipo_documento', 4);
            $table->unsignedBigInteger('documento_id');
            $table->string('chave_origem', 50);
            $table->string('ambiente', 20);
            $table->string('regime', 40);
            $table->string('recebimento_id', 100);
            $table->date('data_recebimento');
            foreach (['original', 'principal', 'multa', 'juros', 'recebido', 'encargos'] as $campo) {
                $table->unsignedBigInteger($campo.'_centavos');
            }
            $table->json('rateio');
            $table->string('situacao', 20)->default('ativo');
            $table->string('motivo')->nullable();
            $table->timestamp('baixado_em')->nullable();
            $table->foreignId('baixado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('anterior_id')->nullable()->unique()->constrained('encargos')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['cedente_id', 'recebimento_id']);
            $table->index(['cedente_id', 'data_recebimento', 'situacao'], 'encargos_periodo');
            $table->index(['tipo_documento', 'documento_id', 'situacao'], 'encargos_origem');
        });
        Schema::table('nfes', function (Blueprint $table): void {
            $table->foreignId('encargo_id')->nullable()->unique()->constrained('encargos')->restrictOnDelete();
            $table->json('dados_debito')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('encargos')->exists()) {
            throw new RuntimeException('Reversão bloqueada para preservar os recebimentos e seus vínculos.');
        }
        Schema::table('nfes', function (Blueprint $table): void {
            $table->dropUnique(['encargo_id']);
            $table->dropConstrainedForeignId('encargo_id');
            $table->dropColumn('dados_debito');
        });
        Schema::dropIfExists('encargos');
    }
};
