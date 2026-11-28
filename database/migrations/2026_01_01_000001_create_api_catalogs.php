<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('api_key_hash', 64)->nullable()->unique();
        });
        Schema::create('cedentes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->string('razao_social')->nullable();
            $t->string('cnpj')->nullable()->unique();
            $t->string('ie')->nullable();
            $t->string('im')->nullable();
            $t->string('endereco')->nullable();
            $t->string('endereco_numero')->nullable();
            $t->string('endereco_complemento')->nullable();
            $t->string('bairro')->nullable();
            $t->string('cidade')->nullable();
            $t->string('uf')->nullable();
            $t->string('cep')->nullable();
            $t->string('telefone')->nullable();
            $t->string('email')->nullable();
            $t->string('regime_tributario')->nullable();
            $t->boolean('nsu_habilitado')->default(false);
            $t->boolean('nfe_nsu_habilitado')->default(false);
            $t->timestamps();
        });
        Schema::create('clientes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->string('razao_social')->nullable();
            $t->string('nome_fantasia')->nullable();
            $t->string('cnpj')->nullable();
            $t->string('cpf')->nullable();
            $t->string('ie')->nullable();
            $t->string('im')->nullable();
            $t->string('indicador_ie')->nullable();
            $t->string('logradouro')->nullable();
            $t->string('numero')->nullable();
            $t->string('complemento')->nullable();
            $t->string('bairro')->nullable();
            $t->string('cidade')->nullable();
            $t->string('uf')->nullable();
            $t->string('cep')->nullable();
            $t->string('codigo_municipio')->nullable();
            $t->string('telefone')->nullable();
            $t->string('celular')->nullable();
            $t->string('email')->nullable();
            $t->timestamps();
        });
        Schema::create('produtos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->string('nome')->nullable();
            $t->string('codigo_interno')->nullable();
            $t->string('ncm')->nullable();
            $t->string('cest')->nullable();
            $t->string('ean')->nullable();
            $t->string('unidade')->nullable();
            $t->string('origem')->nullable();
            $t->string('csosn')->nullable();
            $t->string('cst')->nullable();
            $t->string('aliquota_icms')->nullable();
            $t->boolean('ativo')->default(true);
            $t->timestamps();
        });
        Schema::create('fiscals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->foreignId('cedente_id')->unique()->constrained('cedentes');
            $t->string('ambiente_nfse')->nullable();
            $t->string('codigo_municipio_ibge')->nullable();
            $t->string('opSimpNac')->nullable();
            $t->string('regApTribSN')->nullable();
            $t->string('regEspTrib')->nullable();
            $t->string('certificado_path')->nullable();
            $t->text('certificado_senha')->nullable();
            $t->dateTime('certificado_validade')->nullable();
            $t->timestamps();
        });
        Schema::create('municipios', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->string('codigo_ibge')->nullable()->unique();
            $t->string('nome')->nullable();
            $t->string('uf')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['municipios', 'fiscals', 'produtos', 'clientes', 'cedentes'] as $name) {
            Schema::dropIfExists($name);
        } Schema::table('users', fn (Blueprint $t) => $t->dropColumn('api_key_hash'));
    }
};
