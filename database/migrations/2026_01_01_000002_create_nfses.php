<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('cobranca_id')->nullable();
            $t->unsignedBigInteger('parcela_id')->nullable();
            $t->unsignedBigInteger('chave_parcela')->nullable();
            $t->unsignedBigInteger('chave_emissao_cobranca')->nullable();
            $t->unsignedBigInteger('substitui_nfse_id')->nullable();
            $t->string('status')->nullable();
            $t->string('ambiente')->nullable();
            $t->string('versao_schema')->nullable();
            $t->dateTime('processado_em')->nullable();
            $t->unsignedBigInteger('tentativas_consulta')->nullable();
            $t->string('chave_acesso')->nullable();
            $t->string('numero_nfse')->nullable();
            $t->string('serie_nfse')->nullable();
            $t->string('codigo_verificacao')->nullable();
            $t->dateTime('data_emissao')->nullable();
            $t->string('numero_dps')->nullable();
            $t->string('serie_dps')->nullable();
            $t->dateTime('competencia')->nullable();
            $t->longText('xml_dps')->nullable();
            $t->longText('xml_assinado')->nullable();
            $t->longText('xml_envio')->nullable();
            $t->longText('xml_nfse')->nullable();
            $t->json('mensagens_erro')->nullable();
            $t->json('mensagens_alerta')->nullable();
            $t->string('prestador_cnpj')->nullable();
            $t->string('prestador_inscricao_municipal')->nullable();
            $t->string('prestador_razao_social')->nullable();
            $t->string('tomador_documento')->nullable();
            $t->string('tomador_nome')->nullable();
            $t->string('tomador_email')->nullable();
            $t->string('tomador_telefone')->nullable();
            $t->longText('tomador_endereco')->nullable();
            $t->longText('descricao_servico')->nullable();
            $t->string('codigo_tributacao_nacional')->nullable();
            $t->string('codigo_tributacao_municipal')->nullable();
            $t->string('codigo_nbs')->nullable();
            $t->string('codigo_municipio_prestacao')->nullable();
            $t->decimal('valor_servico', 15, 2)->nullable();
            $t->unsignedBigInteger('nsu')->nullable();
            $t->string('protocolo')->nullable();
            $t->boolean('iss_retido')->default(false);
            $t->decimal('valor_iss', 15, 2)->nullable();
            $t->decimal('valor_pis', 15, 2)->nullable();
            $t->decimal('valor_cofins', 15, 2)->nullable();
            $t->decimal('valor_csll', 15, 2)->nullable();
            $t->decimal('valor_liquido', 15, 2)->nullable();
            $t->foreignId('cedente_id')->constrained('cedentes');
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->timestamps();
            $t->unique(['cedente_id', 'ambiente', 'serie_dps', 'numero_dps']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfses');
    }
};
