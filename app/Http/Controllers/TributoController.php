<?php

namespace App\Http\Controllers;

use App\Models\Cedente;
use App\Services\Fiscal\ColetaCbsService;
use App\Services\Fiscal\ConsultaTributosService;
use App\Services\Fiscal\ImportarApuracaoService;
use App\Services\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TributoController extends Controller
{
    private const AMBIENTE = 'sometimes|in:homologacao,producao_beta';

    private const RECURSO = 'sometimes|in:creditos,debitos,pagamentos,recolhimentos';

    public function __construct(private readonly ConsultaTributosService $consultas, private readonly ProjectAccess $access) {}

    public function status(Cedente $empresa, Request $request, ColetaCbsService $servico): JsonResponse
    {
        $this->access->authorizeCedente($request, $empresa->id);
        $dados = $request->validate(['ambiente' => self::AMBIENTE]);

        return response()->json(['data' => $servico->status($empresa, $dados['ambiente'] ?? 'homologacao')]);
    }

    public function configurar(Cedente $empresa, Request $request, ColetaCbsService $servico): JsonResponse
    {
        $this->access->authorizeCedente($request, $empresa->id, 'write');
        $dados = $request->validate([
            'ambiente' => self::AMBIENTE, 'ni_consumidor' => ['required', 'string', 'regex:/^(\d{11}|\d{14})$/D'],
            'client_id' => 'required|string|max:512', 'client_secret' => 'required|string|max:2048',
        ]);
        $ambiente = $dados['ambiente'] ?? 'homologacao';
        unset($dados['ambiente']);
        $servico->configurar($empresa, $ambiente, $dados);

        return response()->json(['data' => ['configurada' => true, 'ambiente' => $ambiente, 'empresa_id' => $empresa->id]]);
    }

    public function sincronizar(Cedente $empresa, Request $request, ColetaCbsService $servico): JsonResponse
    {
        $this->access->authorizeCedente($request, $empresa->id, 'write');
        $dados = $request->validate([
            'ambiente' => self::AMBIENTE, 'tributo' => 'sometimes|in:cbs', 'recurso' => self::RECURSO,
        ]);
        $id = $servico->abrir($empresa, $dados['ambiente'] ?? 'homologacao', $dados['recurso'] ?? 'creditos');

        return response()->json(['data' => $this->consultas->coletas($empresa)->find($id)], 202);
    }

    public function importar(Cedente $empresa, Request $request, ImportarApuracaoService $servico): JsonResponse
    {
        $this->access->authorizeCedente($request, $empresa->id, 'write');
        $ibs = $request->input('tributo') === 'ibs';
        $dados = $request->validate([
            'tributo' => 'required|in:cbs,ibs', 'ambiente' => $ibs ? 'sometimes|in:homologacao' : self::AMBIENTE,
            'recurso' => $ibs ? 'sometimes|in:movimentos' : self::RECURSO,
            'arquivo' => 'required|file|max:8192', 'partes' => $ibs ? 'required|integer|between:1,100' : 'prohibited',
        ]);
        $id = $servico->manual($empresa, $dados['ambiente'] ?? 'homologacao', $dados['tributo'],
            $ibs ? 'movimentos' : ($dados['recurso'] ?? 'creditos'), $dados['arquivo'], $dados['partes'] ?? 1);

        return response()->json(['data' => $this->consultas->coletas($empresa)->find($id)], 201);
    }

    public function coletas(Cedente $empresa, Request $request): JsonResponse
    {
        $this->access->authorizeCedente($request, $empresa->id);
        $dados = $request->validate(['ambiente' => self::AMBIENTE, 'tributo' => 'sometimes|in:cbs,ibs']);
        $query = $this->consultas->coletas($empresa)->where('ambiente', $dados['ambiente'] ?? 'homologacao');
        if (isset($dados['tributo'])) {
            $query->where('tributo', $dados['tributo']);
        }

        return response()->json($query->orderByDesc('id')->paginate(20)->withQueryString());
    }

    public function coleta(Cedente $empresa, int $coleta): JsonResponse
    {
        $this->access->authorizeCedente(request(), $empresa->id);
        $item = $this->consultas->coletas($empresa)->find($coleta);
        abort_unless($item, 404);

        return response()->json(['data' => $item]);
    }

    public function atualizar(Cedente $empresa, int $coleta, ColetaCbsService $servico): JsonResponse
    {
        $this->access->authorizeCedente(request(), $empresa->id, 'write');
        $item = $this->consultas->coletas($empresa)->find($coleta);
        abort_unless($item, 404);
        abort_unless($item->fonte === 'receita' && in_array($item->status, ['pendente', 'falha_download'], true), 409,
            'Não há um tíquete ativo para atualizar.');
        $servico->atualizar($coleta);

        return $this->coleta($empresa, $coleta);
    }

    public function consultar(Cedente $empresa, string $recurso, Request $request): JsonResponse
    {
        $this->access->authorizeCedente($request, $empresa->id);
        $dados = $request->validate([
            'ambiente' => self::AMBIENTE, 'tributo' => 'sometimes|in:cbs,ibs',
            'competencia' => 'sometimes|date_format:Y-m', 'chave' => 'sometimes|string|max:100',
            'per_page' => 'sometimes|integer|between:1,100',
        ]);
        abort_if(($dados['ambiente'] ?? '') === 'producao_beta' && ($dados['tributo'] ?? '') === 'ibs', 422,
            'O IBS está disponível apenas em homologação.');

        return response()->json($recurso === 'saldos'
            ? ['data' => $this->consultas->saldos($empresa, $dados)]
            : $this->consultas->listar($empresa, $recurso, $dados));
    }
}
