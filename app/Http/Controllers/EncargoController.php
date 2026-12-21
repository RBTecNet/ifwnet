<?php

namespace App\Http\Controllers;

use App\Models\Nfe;
use App\Models\Nfse;
use App\NotaFiscal\Actions\PrepararDebitoEncargoAction;
use App\Services\Fiscal\EncargosService;
use App\Services\Projects\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EncargoController extends Controller
{
    public function __construct(private readonly EncargosService $encargos) {}

    /** @return array<string, string> */
    private function regras(string $prefixo = ''): array
    {
        $regras = [
            'empresa_id' => 'required|integer|exists:cedentes,id',
            'tipo_documento' => 'required|in:nfe,nfse',
            'documento_id' => 'required|integer|min:1',
            'recebimento_id' => 'required|string|regex:/^[A-Za-z0-9_.:-]{1,100}$/D',
            'data_recebimento' => 'required|date_format:Y-m-d|before_or_equal:today',
            'valor_original' => 'required|numeric|decimal:0,2|gt:0|max:9999999999999.99',
            'valor_principal' => 'sometimes|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'valor_juros' => 'sometimes|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'valor_multa' => 'sometimes|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'valor_recebido' => 'required|numeric|decimal:0,2|gt:0|max:9999999999999.99',
            'itens_origem' => 'sometimes|array|list|min:1|max:990',
            'itens_origem.*' => 'integer|between:1,990',
            'saldos_itens' => 'sometimes|array|list|min:1|max:990',
            'saldos_itens.*.item' => 'required|integer|between:1,990',
            'saldos_itens.*.valor' => 'required|numeric|decimal:0,2|gt:0|max:9999999999999.99',
        ];
        $resultado = [];
        foreach ($regras as $campo => $regra) {
            $resultado[$prefixo.$campo] = $regra;
        }

        return $resultado;
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->has('documentos')) {
            $regras = $this->regras();
            $regras['documentos'] = 'required|array|list|min:1|max:100';
            $regras['documentos.*'] = 'array:tipo,documento_id,valor_original,valor_principal,itens_origem,saldos_itens';
            $regras['documentos.*.tipo'] = $regras['tipo_documento'];
            $regras['documentos.*.valor_principal'] = $regras['valor_original'];
            $regras['documentos.*.valor_original'] = 'sometimes|'.$regras['valor_original'];
            $regras['valor_principal'] = $regras['valor_original'];
            foreach (['documento_id', 'itens_origem', 'itens_origem.*', 'saldos_itens', 'saldos_itens.*.item', 'saldos_itens.*.valor'] as $campo) {
                $regras['documentos.*.'.$campo] = $regras[$campo];
                unset($regras[$campo]);
            }
            foreach (['tipo_documento', 'documento_id', 'itens_origem', 'saldos_itens', 'valor_original'] as $campo) {
                $regras[$campo] = 'prohibited';
            }
            $dados = $request->validate($regras);
            $ids = $this->encargos->registrarDocumentos($dados, $request->user()->id);

            return response()->json(['data' => $this->encargos->consulta()->whereIn('e.id', $ids)->orderBy('e.id')
                ->get()->map($this->encargos->apresentar(...))], 201);
        }

        $id = $this->encargos->registrar($request->validate($this->regras()), $request->user()->id);

        return response()->json(['data' => $this->encargos->obter($id)], 201);
    }

    public function lote(Request $request): JsonResponse
    {
        $dados = $request->validate(['itens' => 'required|array|list|min:1|max:100', ...$this->regras('itens.*.')]);
        $ids = DB::transaction(function () use ($dados, $request): array {
            $ids = [];
            foreach ($dados['itens'] as $item) {
                $ids[] = $this->encargos->registrar($item, $request->user()->id);
            }

            return $ids;
        });

        return response()->json(['data' => $this->encargos->consulta()->whereIn('e.id', $ids)->orderBy('e.id')
            ->get()->map($this->encargos->apresentar(...))], 201);
    }

    /** @return array<string, mixed> */
    private function filtros(Request $request): array
    {
        return $request->validate([
            'empresa_id' => 'sometimes|integer|exists:cedentes,id', 'competencia' => 'sometimes|date_format:Y-m',
            'tipo_documento' => 'sometimes|in:nfe,nfse', 'documento_id' => 'sometimes|integer|min:1',
            'recebimento_id' => 'sometimes|string|max:100', 'ambiente' => 'sometimes|in:homologacao,producao',
            'situacao' => 'sometimes|in:ativo,estornado,renegociado',
        ]);
    }

    public function index(Request $request, bool $pendentes = false): JsonResponse
    {
        $query = $this->encargos->consulta($this->filtros($request));
        if ($pendentes) {
            $query->where('e.situacao', 'ativo')->where('e.encargos_centavos', '>', 0)->whereNull('n.id');
        }

        return response()->json($query->orderByDesc('e.id')->paginate(20)->withQueryString()->through($this->encargos->apresentar(...)));
    }

    public function show(int $encargo): JsonResponse
    {
        return response()->json(['data' => $this->encargos->obter($encargo)]);
    }

    public function resumo(Request $request): JsonResponse
    {
        $filtros = $this->filtros($request);
        $filtros['situacao'] ??= 'ativo';
        $resumo = [];
        foreach ($this->encargos->consulta($filtros)->orderBy('e.id')->cursor() as $linha) {
            $mes = substr($linha->data_recebimento, 0, 7);
            $key = implode('/', [$linha->cedente_id, $linha->ambiente, $mes, $linha->tipo_documento]);
            $resumo[$key] ??= ['empresa_id' => $linha->cedente_id, 'ambiente' => $linha->ambiente, 'competencia' => $mes,
                'tipo_documento' => $linha->tipo_documento, 'situacao' => $linha->situacao, 'quantidade' => 0, 'sem_nota_debito' => 0];
            $resumo[$key]['quantidade']++;
            if ($linha->nota_debito_id === null && $linha->encargos_centavos > 0) {
                $resumo[$key]['sem_nota_debito']++;
            }
            foreach (['principal', 'juros', 'multa', 'encargos', 'recebido'] as $campo) {
                $resumo[$key]['valor_'.$campo] = bcadd($resumo[$key]['valor_'.$campo] ?? '0',
                    EncargosService::reais($linha->{$campo.'_centavos'}), 2);
            }
        }

        return response()->json(['data' => array_values($resumo)]);
    }

    public function estornar(Request $request, int $encargo): JsonResponse
    {
        $dados = $request->validate(['motivo' => 'required|string|min:15|max:255']);
        $this->encargos->desfazer($encargo, $dados['motivo'], $request->user()->id);

        return $this->show($encargo);
    }

    public function renegociar(Request $request, int $encargo): JsonResponse
    {
        $dados = $request->validate(['motivo' => 'required|string|min:15|max:255', 'novo' => 'required|array', ...$this->regras('novo.')]);
        $id = $this->encargos->desfazer($encargo, $dados['motivo'], $request->user()->id, $dados['novo']);

        return response()->json(['data' => $this->encargos->obter($id)], 201);
    }

    public function debitoNfe(Request $request, Nfe $nfe, PrepararDebitoEncargoAction $preparar): JsonResponse
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($request, (int) $nfe->project_id, (int) $nfe->cedente_id, 'write');
        $dados = $request->validate([
            'encargo_id' => 'required|integer|min:1', 'confirmar_tributacao' => 'required|accepted',
            'tributacao_itens' => 'sometimes|array|list|min:1|max:990',
            'tributacao_itens.*' => 'array:item,cst,c_class_trib,ibs_uf,ibs_mun,cbs,diferimento',
            'tributacao_itens.*.diferimento' => 'sometimes|array:ibs_uf,ibs_mun,cbs',
            'tributacao_itens.*.diferimento.*' => 'numeric|decimal:0,4|between:0,100',
            'tributacao_itens.*.item' => 'required|integer|between:1,990|distinct',
            'tributacao_itens.*.cst' => 'required|string|digits:3',
            'tributacao_itens.*.c_class_trib' => 'required|string|digits:6',
            'tributacao_itens.*.ibs_uf' => 'sometimes|numeric|decimal:0,4|between:0,100',
            'tributacao_itens.*.ibs_mun' => 'sometimes|numeric|decimal:0,4|between:0,100',
            'tributacao_itens.*.cbs' => 'sometimes|numeric|decimal:0,4|between:0,100',
        ]);
        $nota = $preparar->execute($nfe, $dados['encargo_id'], $request->user()->id, $dados['tributacao_itens'] ?? []);

        return response()->json(['data' => $nota], 201);
    }

    public function debitoNfse(Request $request, Nfse $nfse): JsonResponse
    {
        app(ProjectAccess::class)->authorizeFiscalRecord($request, (int) $nfse->project_id, (int) $nfse->cedente_id, 'write');
        $dados = $request->validate(['encargo_id' => 'required|integer|min:1']);
        $item = $this->encargos->obter($dados['encargo_id']);
        abort_unless($item['tipo_documento'] === 'nfse' && $item['documento_id'] === $nfse->id && $item['situacao'] === 'ativo', 409);

        return response()->json([
            'codigo' => 'NFSE_DEBITO_INDISPONIVEL',
            'message' => 'Os esquemas nacionais 1.01 e 1.02 instalados não aceitam a NFS-e de débito. Encargo mantido sem emitir DPS.',
            'data' => $item,
        ], 409);
    }
}
