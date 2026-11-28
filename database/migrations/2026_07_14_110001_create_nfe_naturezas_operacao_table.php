<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Naturezas de operacao: o "tipo de venda" que o usuario escolhe na emissao.
 *
 * Cada natureza carrega os codigos tecnicos (CFOP, CSOSN, CST) que a nota exige, para que a
 * pergunta feita ao usuario seja "o que voce esta fazendo?" e nao "qual o CFOP?".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfe_naturezas_operacao', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->string('nome', 60);
            $table->string('descricao', 255)->nullable();

            /** CFOP dentro do estado (5xxx) e para fora do estado (6xxx). O motor escolhe pela UF. */
            $table->char('cfop_dentro_estado', 4);
            $table->char('cfop_fora_estado', 4);

            /** Padrao de tributacao: CSOSN vale para o Simples, CST para o Regime Normal. */
            $table->string('csosn_padrao', 4)->nullable();
            $table->string('cst_padrao', 3)->nullable();

            $table->text('informacoes_complementares')->nullable();

            $table->boolean('movimenta_estoque')->default(true);
            /** Devolucao precisa apontar a chave da nota original. */
            $table->boolean('exige_nota_referenciada')->default(false);
            /** Naturezas que dependem de ICMS-ST ou IPI ficam fora da primeira versao. */
            $table->boolean('exige_substituicao_tributaria')->default(false);
            $table->boolean('exige_ipi')->default(false);

            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        $agora = now();

        $naturezas = [
            [
                'nome' => 'Venda de mercadoria',
                'descricao' => 'Venda de produto que você comprou pronto para revender. É o caso mais comum.',
                'cfop_dentro_estado' => '5102',
                'cfop_fora_estado' => '6102',
                'csosn_padrao' => '102',
                'cst_padrao' => '00',
                'movimenta_estoque' => true,
            ],
            [
                'nome' => 'Venda de produção própria',
                'descricao' => 'Venda de produto que a sua empresa fabricou.',
                'cfop_dentro_estado' => '5101',
                'cfop_fora_estado' => '6101',
                'csosn_padrao' => '102',
                'cst_padrao' => '00',
                'movimenta_estoque' => true,
            ],
            [
                'nome' => 'Devolução de venda',
                'descricao' => 'O cliente devolveu a mercadoria e ela volta para o seu estoque.',
                'cfop_dentro_estado' => '5202',
                'cfop_fora_estado' => '6202',
                'csosn_padrao' => '102',
                'cst_padrao' => '00',
                'movimenta_estoque' => false,
                'exige_nota_referenciada' => true,
            ],
            [
                'nome' => 'Remessa para conserto',
                'descricao' => 'Você está enviando a mercadoria para conserto e ela vai voltar.',
                'cfop_dentro_estado' => '5915',
                'cfop_fora_estado' => '6915',
                'csosn_padrao' => '400',
                'cst_padrao' => '41',
                'movimenta_estoque' => false,
            ],
            [
                'nome' => 'Brinde ou bonificação',
                'descricao' => 'Entrega de mercadoria sem cobrar do cliente.',
                'cfop_dentro_estado' => '5910',
                'cfop_fora_estado' => '6910',
                'csosn_padrao' => '102',
                'cst_padrao' => '00',
                'movimenta_estoque' => true,
            ],
        ];

        $linhas = [];

        foreach ($naturezas as $natureza) {
            $linhas[] = array_merge([
                'informacoes_complementares' => null,
                'exige_nota_referenciada' => false,
                'exige_substituicao_tributaria' => false,
                'exige_ipi' => false,
                'ativo' => true,
                'created_at' => $agora,
                'updated_at' => $agora,
            ], $natureza);
        }

        DB::table('nfe_naturezas_operacao')->insert($linhas);
    }

    public function down(): void
    {
        Schema::dropIfExists('nfe_naturezas_operacao');
    }
};
