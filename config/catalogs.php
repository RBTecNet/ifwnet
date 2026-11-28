<?php

use App\Enums\UnidadeMedida;
use App\Models\Cedente;
use App\Models\Cliente;
use App\Models\IcmsAliquota;
use App\Models\Municipio;
use App\Models\NfeNaturezaOperacao;
use App\Models\Produto;
use Illuminate\Validation\Rule;

$uf = 'string|in:AC,AL,AP,AM,BA,CE,DF,ES,GO,MA,MT,MS,MG,PA,PB,PR,PE,PI,RJ,RN,RS,RO,RR,SC,SP,SE,TO';

return [
    'aliquotas-icms' => [IcmsAliquota::class, ['uf' => 'required|'.$uf, 'aliquota_interna' => 'required|numeric|gt:0|max:100']],
    'empresas' => [Cedente::class, [
        'razao_social' => 'required|string|max:60', 'cnpj' => 'required|digits:14', 'ie' => 'nullable|string|max:20', 'im' => 'nullable|string|max:20', 'endereco' => 'required|string|max:60', 'endereco_numero' => 'required|string|max:60', 'endereco_complemento' => 'nullable|string|max:60', 'bairro' => 'required|string|max:60', 'cidade' => 'required|string|max:60', 'uf' => 'required|'.$uf, 'cep' => 'required|digits:8', 'telefone' => 'nullable|string|max:20', 'email' => 'nullable|email|max:255', 'regime_tributario' => 'required|integer|in:1,2,3', 'nsu_habilitado' => 'sometimes|boolean', 'nfe_nsu_habilitado' => 'sometimes|boolean']],
    'clientes' => [Cliente::class, [
        'razao_social' => 'required|string|max:60', 'nome_fantasia' => 'nullable|string|max:60', 'cnpj' => 'nullable|required_without:cpf|digits:14', 'cpf' => 'nullable|required_without:cnpj|digits:11', 'ie' => 'nullable|string|max:20', 'im' => 'nullable|string|max:20', 'indicador_ie' => 'required|integer|in:1,2,9', 'logradouro' => 'required|string|max:60', 'numero' => 'required|string|max:60', 'complemento' => 'nullable|string|max:60', 'bairro' => 'required|string|max:60', 'cidade' => 'required|string|max:60', 'uf' => 'required|'.$uf, 'cep' => 'required|digits:8', 'codigo_municipio' => 'required|digits:7|exists:municipios,codigo_ibge', 'telefone' => 'nullable|string|max:20', 'celular' => 'nullable|string|max:20', 'email' => 'nullable|email|max:255']],
    'produtos' => [Produto::class, [
        'nome' => 'required|string|max:120', 'codigo_interno' => 'required|string|max:60', 'ncm' => 'required|digits:8', 'cest' => 'nullable|digits:7', 'ean' => 'nullable|string|max:14', 'unidade' => ['required', Rule::enum(UnidadeMedida::class)], 'origem' => 'required|integer|between:0,8', 'cst_csosn' => ['nullable', 'regex:/^([0-9]{2}|[0-9]{3})$/'],  'ativo' => 'sometimes|boolean']],
    'naturezas-operacao' => [NfeNaturezaOperacao::class, [
        'nome' => 'required|string|max:60', 'descricao' => 'nullable|string|max:255', 'cfop_dentro_estado' => 'required|regex:/^5[0-9]{3}$/', 'cfop_fora_estado' => 'required|regex:/^6[0-9]{3}$/', 'csosn_padrao' => 'nullable|digits:3', 'cst_padrao' => 'nullable|digits:2', 'informacoes_complementares' => 'nullable|string|max:5000', 'movimenta_estoque' => 'sometimes|boolean', 'exige_nota_referenciada' => 'sometimes|boolean', 'exige_substituicao_tributaria' => 'sometimes|boolean', 'exige_ipi' => 'sometimes|boolean', 'ativo' => 'sometimes|boolean']],
    'municipios' => [Municipio::class, ['codigo_ibge' => 'required|digits:7', 'nome' => 'required|string|max:255', 'uf' => 'required|'.$uf]],
];
