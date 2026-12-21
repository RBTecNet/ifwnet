<?php

namespace App\Http\Controllers;

use App\Enums\Fiscal\AmbienteNfe;
use App\Enums\Fiscal\FormaPagamentoNfe;
use App\Enums\Fiscal\ManifestacaoDestinatario;
use App\Enums\Fiscal\NfeStatus;
use App\Models\Cedente;
use App\Models\Cliente;
use App\Models\Nfe;
use App\Models\NfeNaturezaOperacao;
use App\Models\NfeRecebida;
use App\Models\Produto;
use App\NotaFiscal\Actions\CancelarNfeAction;
use App\NotaFiscal\Actions\CartaCorrecaoNfeAction;
use App\NotaFiscal\Actions\ConsultarReciboNfeAction;
use App\NotaFiscal\Actions\ConverterNfceEmNfeAction;
use App\NotaFiscal\Actions\InutilizarNumeracaoAction;
use App\NotaFiscal\Actions\ManifestarNfeRecebidaAction;
use App\NotaFiscal\Actions\MontarNfeAction;
use App\NotaFiscal\Actions\TransmitirNfeAction;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\DTO\RascunhoNfe;
use App\NotaFiscal\Services\NfeXmlStorage;
use App\NotaFiscal\Support\ComposicaoNfe;
use App\NotaFiscal\Support\DanfeGenerator;
use App\Services\Fiscal\SequenciaNfeService;
use App\Services\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use NFePHP\NFe\Complements;

class NfeController
{
    public function index(Request $r)
    {
        $r->validate(['modelo' => 'sometimes|integer|in:55,65', 'finalidade' => 'sometimes|in:venda,debito_encargo']);
        $query = app(ProjectAccess::class)->scopeFiscalRecords(Nfe::query(), $r)
            ->when($r->input('finalidade') === 'venda', fn ($q) => $q->whereNull('encargo_id'))
            ->when($r->input('finalidade') === 'debito_encargo', fn ($q) => $q->whereNotNull('encargo_id'));
        if ($r->filled('modelo')) {
            $query->where('modelo', $r->integer('modelo'));
        }
        if ($r->filled('empresa_id')) {
            app(ProjectAccess::class)->authorizeCedente($r, $r->integer('empresa_id'));
            $query->where('cedente_id', $r->integer('empresa_id'));
        }

        return $query->orderByDesc('id')->paginate(20);
    }

    public function show(Nfe $nfe)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord(request(), (int) $nfe->project_id, (int) $nfe->cedente_id);

        return ['data' => $nfe->load('itens', 'pagamentos', 'parcelas', 'eventos')];
    }

    public function store(Request $r, ?int $modelo = null, ?int $serie = null): JsonResponse
    {
        $projectAccess = app(ProjectAccess::class);
        $projectId = $projectAccess->activeId($r);
        $modelo ??= $r->integer('modelo', 55);
        $nfce = $modelo === 65;
        $d = $r->validate([
            'modelo' => ['sometimes', 'integer', 'in:55,65', Rule::in([$modelo])],
            'serie_nfce' => $nfce ? 'sometimes|integer|between:1,999' : 'prohibited',
            'empresa_id' => 'required|exists:cedentes,id',
            'cliente_id' => ($nfce ? 'nullable' : 'required').'|exists:clientes,id',
            'natureza_operacao_id' => 'required|exists:nfe_naturezas_operacao,id',
            'itens' => 'required|array|list|min:1|max:990',
            'itens.*.produto_id' => 'required|exists:produtos,id',
            'itens.*.quantidade' => 'required|numeric|gt:0',
            'itens.*.valor_unitario' => 'required|numeric|gt:0',
            'itens.*.desconto' => 'sometimes|numeric|decimal:0,2|min:0',
            'forma_pagamento' => ['required', Rule::enum(FormaPagamentoNfe::class)],
            'integracao' => $nfce ? 'required_if:forma_pagamento,03,04|array:tpIntegra,CNPJ,tBand,cAut,CNPJReceb,idTermPag|min:1' : 'prohibited',
            'integracao.tpIntegra' => 'required_with:integracao|in:1,2',
            'integracao.CNPJ' => 'required_if:integracao.tpIntegra,1|digits:14',
            'integracao.tBand' => 'sometimes|digits:2',
            'integracao.cAut' => 'required_if:integracao.tpIntegra,1|string|max:128',
            'integracao.CNPJReceb' => 'sometimes|digits:14',
            'integracao.idTermPag' => 'sometimes|string|max:40',
            'a_prazo' => 'sometimes|boolean',
            'parcelas' => 'required_if:a_prazo,true|array',
            'parcelas.*.vencimento' => 'required|date_format:Y-m-d',
            'parcelas.*.valor' => 'required|numeric|gt:0',
            'valor_frete' => 'sometimes|numeric|decimal:0,2|between:0,9999999999999.99',
            'valor_seguro' => 'sometimes|numeric|decimal:0,2|between:0,9999999999999.99',
            'outras_despesas' => 'sometimes|numeric|decimal:0,2|between:0,9999999999999.99',
            'itens.*.valor_frete' => 'sometimes|numeric|decimal:0,2|between:0,9999999999999.99',
            'itens.*.valor_seguro' => 'sometimes|numeric|decimal:0,2|between:0,9999999999999.99',
            'itens.*.outras_despesas' => 'sometimes|numeric|decimal:0,2|between:0,9999999999999.99',
            'modalidade_frete' => 'sometimes|integer|in:0,1,2,3,4,9',
            'chave_referenciada' => 'nullable|digits:44',
        ]);
        $projectAccess->authorizeCedente($r, (int) $d['empresa_id'], 'write');
        if (($d['cliente_id'] ?? null) !== null) {
            abort_unless(Cliente::where('project_id', $projectId)->whereKey($d['cliente_id'])->exists(), 404);
        }
        abort_unless(NfeNaturezaOperacao::where('project_id', $projectId)->whereKey($d['natureza_operacao_id'])->exists(), 404);
        foreach ($d['itens'] as $item) {
            abort_unless(Produto::where('project_id', $projectId)->whereKey($item['produto_id'])->exists(), 404);
        }
        $d = ComposicaoNfe::distribuirDespesas($d);
        if ($nfce) {
            abort_if(isset($d['integracao']) && ! in_array($d['forma_pagamento'], ['03', '04', '17'], true), 422,
                'A integração de pagamento da NFC-e exige cartão ou PIX.');
            abort_if(($d['a_prazo'] ?? false) || ! empty($d['parcelas']) || isset($d['chave_referenciada'])
                || $d['valor_frete'] > 0 || $d['valor_seguro'] > 0 || $d['outras_despesas'] > 0 || ($d['modalidade_frete'] ?? 9) != 9, 422,
                'A NFC-e presencial exige venda à vista, sem frete nem referência a outra nota.');
        }
        $forma = FormaPagamentoNfe::from($d['forma_pagamento']);
        abort_if(($d['a_prazo'] ?? false) && ! $forma->aceitaPrazo(), 422, 'Forma de pagamento incompatível com venda a prazo.');
        if ($d['a_prazo'] ?? false) {
            $total = round(array_sum(array_map(fn (array $i): float => round(round($i['quantidade'], 4) * round($i['valor_unitario'], 4), 2) - ($i['desconto'] ?? 0), $d['itens'])) + $d['valor_frete'] + $d['valor_seguro'] + $d['outras_despesas'], 2);
            abort_if(abs(array_sum(array_column($d['parcelas'], 'valor')) - $total) > 0.009, 422, 'Soma das parcelas deve corresponder ao total.');
        }
        $n = app(MontarNfeAction::class)->execute(new RascunhoNfe(
            cedenteId: $d['empresa_id'],
            clienteId: $d['cliente_id'] ?? null,
            naturezaOperacaoId: $d['natureza_operacao_id'],
            itens: $d['itens'],
            formaPagamento: $forma,
            aPrazo: $d['a_prazo'] ?? false,
            parcelas: $d['parcelas'] ?? [],
            valorFrete: $d['valor_frete'],
            valorSeguro: $d['valor_seguro'],
            outrasDespesas: $d['outras_despesas'],
            modalidadeFrete: $d['modalidade_frete'] ?? 9,
            chaveReferenciada: $d['chave_referenciada'] ?? null,
            userId: $r->user()->id,
            modelo: $modelo,
            serieNfce: $nfce ? ($d['serie_nfce'] ?? $serie) : null,
            integracao: $d['integracao'] ?? null,
        ));
        $n->forceFill(['project_id' => $projectId])->save();

        return response()->json(['data' => $n->load('itens')], 201);
    }

    public function converter(Request $request, Nfe $nfce, ConverterNfceEmNfeAction $converter): JsonResponse
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($request, (int) $nfce->project_id, (int) $nfce->cedente_id, 'write');
        abort_unless($nfce->modelo === 65, 422, 'Somente NFC-e modelo 65 pode ser convertida.');
        $dados = $request->validate([
            'cliente_id' => [Rule::requiredIf($nfce->cliente_id === null), 'integer', 'exists:clientes,id'],
            'cancelar_nfce' => 'sometimes|boolean',
            'sem_circulacao' => $request->boolean('cancelar_nfce') ? 'required|accepted' : 'sometimes|boolean',
            'justificativa' => [Rule::requiredIf($request->boolean('cancelar_nfce')), 'string', 'min:15', 'max:255'],
        ]);
        $clienteId = (int) ($dados['cliente_id'] ?? $nfce->cliente_id);
        abort_unless(Cliente::where('project_id', $nfce->project_id)->whereKey($clienteId)->exists(), 404);

        $nota = $converter->execute(
            $nfce,
            $clienteId,
            $request->user()->id,
            $request->boolean('cancelar_nfce') ? $dados['justificativa'] : null,
        );

        return response()->json(['data' => $nota], 201);
    }

    public function reconciliar(Nfe $nfe)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord(request(), (int) $nfe->project_id, (int) $nfe->cedente_id, 'write');
        abort_if($nfe->status === NfeStatus::Cancelada, 409, 'Uma nota cancelada não pode ser reautorizada.');
        abort_unless($nfe->chave_acesso, 422, 'Esta nota ainda não possui chave para consulta.');
        $res = app(NfeGatewayContract::class)->consultarChave($nfe->emitenteFiscal(), $nfe->chave_acesso);
        if ($nfe->status === NfeStatus::Autorizada) {
            app(CancelarNfeAction::class)->confirmarPorConsulta($nfe, $res);
        } elseif ($res->autorizada()) {
            $store = app(NfeXmlStorage::class);
            $signed = $store->ler($nfe->xml_path);
            abort_unless($signed && $res->xmlBruto, 409, 'XML assinado e protocolo necessários à recuperação.');
            $xml = Complements::toAuthorize($signed, $res->xmlBruto);
            $nfe->update(['status' => 'autorizada', 'protocolo' => $res->protocolo, 'codigo_retorno' => $res->codigo, 'motivo_retorno' => $res->motivo, 'xml_path' => $store->guardarNota($nfe, $xml), 'autorizada_em' => $nfe->autorizada_em ?? now()]);
        }

        return ['data' => $nfe->fresh(), 'consulta' => $res];
    }

    public function update(Nfe $nfe, Request $r)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($r, (int) $nfe->project_id, (int) $nfe->cedente_id, 'write');
        abort_if($nfe->encargo_id !== null, 409, 'Notas de débito não podem ser editadas como vendas.');
        abort_unless(in_array($nfe->status->value, ['rascunho', 'rejeitada']) && ! $nfe->recibo && ! $nfe->protocolo, 422, 'Somente rascunho ou rejeição confirmada sem recibo/protocolo permite edição.');
        abort_unless((int) $r->input('empresa_id') === $nfe->cedente_id, 422, 'Empresa emitente não pode mudar.');

        return DB::transaction(function () use ($nfe, $r) {
            $nfe = Nfe::query()->lockForUpdate()->findOrFail($nfe->id);
            abort_unless($nfe->isEditavel() && ! $nfe->recibo && ! $nfe->protocolo, 409, 'A nota não está mais disponível para edição.');
            $response = $this->store($r, $nfe->modelo, $nfe->serie);
            $new = Nfe::findOrFail($response->getData(true)['data']['id']);
            abort_unless($new->ambiente === $nfe->ambiente && $new->serie === $nfe->serie, 422, 'Série e ambiente devem ser preservados.');
            $attrs = $new->getAttributes();
            foreach (['id', 'nfce_origem_id', 'created_at', 'updated_at', 'codigo_numerico', 'numero', 'chave_acesso', 'transmitida_em'] as $field) {
                unset($attrs[$field]);
            }
            $nfe->itens()->delete();
            $nfe->pagamentos()->delete();
            $nfe->parcelas()->delete();
            $nfe->forceFill($attrs + ['xml_path' => null, 'codigo_retorno' => null, 'motivo_retorno' => null, 'motivo_amigavel' => null])->save();
            foreach (['itens', 'pagamentos', 'parcelas'] as $relation) {
                foreach ($new->$relation as $child) {
                    $copy = $child->getAttributes();
                    unset($copy['id'],$copy['nfe_id'],$copy['created_at'],$copy['updated_at']);
                    $nfe->$relation()->create($copy);
                }
            }
            $new->itens()->delete();
            $new->pagamentos()->delete();
            $new->parcelas()->delete();
            $new->forceDelete();

            return response()->json(['data' => $nfe->fresh('itens')]);
        });
    }

    public function transmitir(Nfe $nfe)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord(request(), (int) $nfe->project_id, (int) $nfe->cedente_id, 'write');

        return ['data' => app(TransmitirNfeAction::class)->execute($nfe)];
    }

    public function recibo(Nfe $nfe)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord(request(), (int) $nfe->project_id, (int) $nfe->cedente_id, 'write');

        return ['data' => app(ConsultarReciboNfeAction::class)->execute($nfe)];
    }

    public function consultar(Cedente $empresa, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $empresa->id, 'write');
        $d = $r->validate(['chave' => 'required|digits:44', 'ambiente' => 'required|in:homologacao,producao']);

        return ['data' => app(NfeGatewayContract::class)->consultarChave($empresa->noAmbienteNfe(AmbienteNfe::from($d['ambiente']), (int) substr($d['chave'], 20, 2) === 65 ? 65 : 55), $d['chave'])];
    }

    public function cancelar(Nfe $nfe, Request $r)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($r, (int) $nfe->project_id, (int) $nfe->cedente_id, 'write');
        $d = $r->validate(['justificativa' => 'required|string|min:15|max:255']);

        return ['data' => app(CancelarNfeAction::class)->execute($nfe, $d['justificativa'], $r->user()->id)];
    }

    public function corrigir(Nfe $nfe, Request $r)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($r, (int) $nfe->project_id, (int) $nfe->cedente_id, 'write');
        $d = $r->validate(['correcao' => 'required|string|min:15|max:1000']);

        return ['data' => app(CartaCorrecaoNfeAction::class)->execute($nfe, $d['correcao'], $r->user()->id)];
    }

    public function xml(Nfe $nfe)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord(request(), (int) $nfe->project_id, (int) $nfe->cedente_id);
        $xml = app(NfeXmlStorage::class)->ler($nfe->xml_path);
        abort_unless($xml, 404, 'XML não disponível.');

        return response($xml)->header('Content-Type', 'application/xml')->header('Content-Disposition', 'attachment; filename="nfe-'.$nfe->id.'.xml"');
    }

    public function danfe(Nfe $nfe)
    {
        app(ProjectAccess::class)->authorizeFiscalRecord(request(), (int) $nfe->project_id, (int) $nfe->cedente_id);

        return response(app(DanfeGenerator::class)->gerar($nfe))->header('Content-Type', 'application/pdf');
    }

    public function numeracao(Cedente $empresa, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $empresa->id, $r->isMethod('PUT') ? 'write' : 'read');
        $d = $r->validate(['modelo' => 'sometimes|integer|in:55,65', 'serie' => 'required|integer|between:1,999', 'ambiente' => 'required|in:homologacao,producao', 'ultima_nota_emitida' => 'required_if:_method,PUT|sometimes|integer|min:0|max:999999998']);
        $s = app(SequenciaNfeService::class);
        $a = AmbienteNfe::from($d['ambiente']);
        if ($r->isMethod('PUT')) {
            $r->validate(['ultima_nota_emitida' => 'required|integer|min:0|max:999999998']);
            $s->definirUltimaNotaEmitida($empresa->id, $d['serie'], $a, $d['ultima_nota_emitida'], $d['modelo'] ?? 55);
        }

        return ['proximo_numero' => $s->espiarProximoNumero($empresa->id, $d['serie'], $a, $d['modelo'] ?? 55), 'buracos' => $s->buracosNaSequencia($empresa->id, $d['serie'], $a, $d['modelo'] ?? 55)];
    }

    public function inutilizar(Cedente $empresa, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $empresa->id, 'write');
        $d = $r->validate(['modelo' => 'sometimes|integer|in:55,65', 'ambiente' => 'required|in:homologacao,producao', 'serie' => 'required|integer|between:1,999', 'numero_inicial' => 'required|integer|min:1|max:999999999', 'numero_final' => 'required|integer|gte:numero_inicial|max:999999999', 'justificativa' => 'required|string|min:15|max:255']);
        $a = AmbienteNfe::from($d['ambiente']);

        return ['data' => app(InutilizarNumeracaoAction::class)->execute($empresa->noAmbienteNfe($a, $d['modelo'] ?? 55), $a, $d['serie'], $d['numero_inicial'], $d['numero_final'], $d['justificativa'], $r->user()->id)];
    }

    public function manifestar(NfeRecebida $recebida, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $recebida->cedente_id, 'write');
        $d = $r->validate(['tipo' => ['required', Rule::enum(ManifestacaoDestinatario::class)], 'justificativa' => 'nullable|string|min:15|max:255']);

        return ['data' => app(ManifestarNfeRecebidaAction::class)->execute($recebida, ManifestacaoDestinatario::from($d['tipo']), $d['justificativa'] ?? '', $r->user()->id)];
    }
}
