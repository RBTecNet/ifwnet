<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A nota de venda (NF-e modelo 55).
 *
 * O numero e a chave so aparecem quando a nota e transmitida — rascunho nao consome numeracao.
 * Os valores ficam gravados aqui em vez de recalculados, porque uma nota autorizada e um
 * documento imutavel: se a tabela de precos ou a aliquota mudar amanha, a nota de ontem continua
 * valendo exatamente como foi enviada a SEFAZ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);

            $table->foreignId('cedente_id')->constrained('cedentes')->restrictOnDelete();
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->foreignId('natureza_operacao_id')->constrained('nfe_naturezas_operacao')->restrictOnDelete();
            $table->foreignId('orcamento_id')->nullable();

            $table->string('status', 20)->default('rascunho');
            $table->string('ambiente', 20);

            $table->unsignedSmallInteger('serie')->nullable();
            $table->unsignedInteger('numero')->nullable();
            $table->char('chave_acesso', 44)->nullable()->unique();

            /**
             * Codigo aleatorio que entra na chave de acesso (cNF). E gerado UMA vez e reusado em
             * todo reenvio: se ele mudasse a cada tentativa, a mesma nota teria uma chave diferente
             * a cada envio e um reenvio apos timeout viraria uma segunda nota de verdade na Receita.
             */
            $table->char('codigo_numerico', 8);

            /** Guardados no momento da emissao: o cadastro pode mudar depois, a nota nao. */
            $table->unsignedTinyInteger('crt');
            $table->unsignedTinyInteger('indicador_ie_destinatario');
            $table->unsignedTinyInteger('destino_operacao');
            $table->boolean('consumidor_final')->default(true);
            $table->char('cfop', 4);

            $table->decimal('valor_produtos', 15, 2)->default(0);
            $table->decimal('valor_desconto', 15, 2)->default(0);
            $table->decimal('valor_frete', 15, 2)->default(0);
            $table->decimal('valor_icms', 15, 2)->default(0);
            $table->decimal('valor_icms_base', 15, 2)->default(0);
            $table->decimal('valor_total', 15, 2)->default(0);

            $table->unsignedTinyInteger('modalidade_frete')->default(9);
            $table->text('informacoes_complementares')->nullable();

            /** Devolucao aponta a nota original. */
            $table->char('chave_referenciada', 44)->nullable();

            $table->string('xml_path', 500)->nullable();
            $table->string('protocolo', 30)->nullable();
            $table->string('recibo', 30)->nullable();

            /** Resposta da SEFAZ: o codigo cru e o texto ja traduzido para o usuario. */
            $table->string('codigo_retorno', 5)->nullable();
            $table->text('motivo_retorno')->nullable();
            $table->text('motivo_amigavel')->nullable();

            $table->unsignedTinyInteger('tentativas')->default(0);
            $table->timestamp('transmitida_em')->nullable();
            $table->timestamp('autorizada_em')->nullable();
            $table->timestamp('cancelada_em')->nullable();

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['cedente_id', 'status']);
            $table->index(['cedente_id', 'ambiente', 'created_at']);
            $table->unique(['cedente_id', 'ambiente', 'serie', 'numero'], 'nfes_numeracao_unica');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfes');
    }
};
