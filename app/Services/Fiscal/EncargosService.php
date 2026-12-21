<?php

namespace App\Services\Fiscal;

use App\Enums\Fiscal\NfeStatus;
use App\Models\Cedente;
use App\Models\Nfe;
use App\Models\Nfse;
use App\NotaFiscal\Support\ComposicaoNfe;
use App\Services\Projects\ProjectAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EncargosService
{
    public const VALORES = ['original', 'principal', 'juros', 'multa', 'encargos', 'recebido'];

    public function __construct(
        private readonly ComposicaoNfe $composicao,
        private readonly ProjectAccess $access,
        private readonly Request $request,
    ) {}

    /** @param array<string, mixed> $dados */
    public function registrar(array $dados, int $usuario, ?int $anterior = null, ?string $grupo = null): int
    {
        return DB::transaction(function () use ($dados, $usuario, $anterior, $grupo): int {
            $empresa = Cedente::query()->lockForUpdate()->findOrFail($dados['empresa_id']);
            $tipo = $dados['tipo_documento'];
            $modelo = $tipo === 'nfe' ? Nfe::class : Nfse::class;
            $origem = $this->access->scopeFiscalRecords($modelo::query(), $this->request)
                ->where('cedente_id', $empresa->id)->lockForUpdate()->findOrFail($dados['documento_id']);
            $venda = $origem instanceof Nfe;
            abort_unless(($venda ? $origem->status === NfeStatus::Autorizada : $origem->isAutorizada())
                && filled($origem->chave_acesso) && (! $venda || (! $origem->encargo_id && ! $origem->chave_referenciada)),
                409, 'O encargo exige uma nota original autorizada de venda ou serviço.');
            abort_if(DB::table('encargos')->where('cedente_id', $empresa->id)
                ->where('recebimento_id', $dados['recebimento_id'])->exists(), 409, 'Recebimento já registrado nesta empresa.');

            $original = RateioFinanceiro::centavos($dados['valor_original']);
            $principal = RateioFinanceiro::centavos($dados['valor_principal'] ?? $dados['valor_original']);
            $juros = RateioFinanceiro::centavos($dados['valor_juros'] ?? 0);
            $multa = RateioFinanceiro::centavos($dados['valor_multa'] ?? 0);
            $recebido = RateioFinanceiro::centavos($dados['valor_recebido']);
            $encargos = $juros + $multa;
            if (($grupo === null && $encargos <= 0) || $principal > $original || $recebido !== $principal + $encargos) {
                throw ValidationException::withMessages(['valor_recebido' => 'Confirme o principal liquidado e a soma dos juros e da multa. Os encargos devem ser positivos.']);
            }
            $limite = RateioFinanceiro::centavos($venda ? $origem->valor_total : $origem->valor_servico);
            $liquidado = DB::table('encargos')->where('tipo_documento', $tipo)->where('documento_id', $origem->id)
                ->where('situacao', 'ativo')->sum('principal_centavos');
            if ($original > $limite || $liquidado + $principal > $limite) {
                throw ValidationException::withMessages(['valor_principal' => 'O principal excede o valor da nota de origem.']);
            }

            $pesos = [1 => $limite];
            if ($venda) {
                $pesos = $this->pesosElegiveis($origem, $dados, $principal);
            } elseif (isset($dados['itens_origem']) || isset($dados['saldos_itens'])) {
                throw ValidationException::withMessages(['itens_origem' => 'A NFS-e possui um único serviço.']);
            }
            $rateio = $this->ratear($pesos, $juros, $multa, $principal);
            $regime = $venda ? 'CRT '.$origem->crt : 'regime_tributario '.$empresa->regime_tributario;

            return DB::table('encargos')->insertGetId([
                'cedente_id' => $empresa->id, 'user_id' => $usuario, 'tipo_documento' => $tipo,
                'documento_id' => $origem->id, 'chave_origem' => $origem->chave_acesso,
                'ambiente' => $venda ? $origem->ambiente->value : $origem->ambiente,
                'regime' => $regime, 'recebimento_id' => $dados['recebimento_id'],
                'data_recebimento' => $dados['data_recebimento'], 'anterior_id' => $anterior, 'recebimento_grupo' => $grupo,
                'original_centavos' => $original, 'principal_centavos' => $principal, 'juros_centavos' => $juros,
                'multa_centavos' => $multa, 'recebido_centavos' => $recebido, 'encargos_centavos' => $encargos,
                'rateio' => json_encode($rateio, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $dados
     * @return list<int>
     */
    public function registrarDocumentos(array $dados, int $usuario): array
    {
        return DB::transaction(function () use ($dados, $usuario): array {
            $grupo = $dados['recebimento_id'];
            $pesos = $vistos = [];
            foreach ($dados['documentos'] as $i => $documento) {
                $ref = $documento['tipo'].'-'.(int) $documento['documento_id'];
                if (isset($vistos[$ref])) {
                    throw ValidationException::withMessages(['documentos' => 'A mesma origem foi informada duas vezes.']);
                }
                $vistos[$ref] = true;
                $pesos[$i] = RateioFinanceiro::centavos($documento['valor_principal']);
            }
            $principal = RateioFinanceiro::centavos($dados['valor_principal']);
            $juros = RateioFinanceiro::centavos($dados['valor_juros'] ?? 0);
            $multa = RateioFinanceiro::centavos($dados['valor_multa'] ?? 0);
            if (array_sum($pesos) !== $principal || $juros + $multa === 0
                || $principal + $juros + $multa !== RateioFinanceiro::centavos($dados['valor_recebido'])) {
                throw ValidationException::withMessages(['documentos' => 'Os principais e encargos devem fechar o valor recebido.']);
            }
            $juros = RateioFinanceiro::distribuir($juros, $pesos);
            $multa = RateioFinanceiro::distribuir($multa, $pesos);
            $ids = [];
            foreach ($dados['documentos'] as $i => $documento) {
                $referencia = $i === 0 ? $grupo : 'rateio-'.hash('sha256', $grupo.':'.$i);
                $ids[] = $this->registrar([
                    'empresa_id' => $dados['empresa_id'], 'data_recebimento' => $dados['data_recebimento'],
                    'recebimento_id' => $referencia, 'tipo_documento' => $documento['tipo'],
                    'documento_id' => $documento['documento_id'],
                    'valor_original' => $documento['valor_original'] ?? $documento['valor_principal'],
                    'valor_principal' => $documento['valor_principal'],
                    'valor_juros' => self::reais($juros[$i]), 'valor_multa' => self::reais($multa[$i]),
                    'valor_recebido' => self::reais($pesos[$i] + $juros[$i] + $multa[$i]),
                    'itens_origem' => $documento['itens_origem'] ?? null, 'saldos_itens' => $documento['saldos_itens'] ?? null,
                ], $usuario, grupo: $grupo);
            }
            if (DB::table('encargos')->whereIn('id', $ids)->distinct()->count('ambiente') !== 1) {
                throw ValidationException::withMessages(['documentos' => 'Não misture produção e homologação na mesma baixa.']);
            }

            return $ids;
        });
    }

    /**
     * @param  array<string, mixed>  $dados
     * @return array<int, int>
     */
    private function pesosElegiveis(Nfe $origem, array $dados, int $principal): array
    {
        $informados = isset($dados['saldos_itens']);
        if ($informados && isset($dados['itens_origem'])) {
            throw ValidationException::withMessages(['saldos_itens' => 'Escolha saldos_itens ou itens_origem.']);
        }
        $pesos = $this->composicao->descontarDevolucoes($origem, $this->composicao->pesos($origem), $informados);
        /** Na cobrança isolada dos encargos, a base da mora pode ter sido quitada. */
        $anteriores = $principal === 0 ? [] : DB::table('encargos')->where('tipo_documento', 'nfe')
            ->where('documento_id', $origem->id)->where('situacao', 'ativo')->get(['rateio', 'principal_centavos']);
        foreach ($anteriores as $anterior) {
            $linhas = json_decode($anterior->rateio, true, 32, JSON_THROW_ON_ERROR);
            if (! isset($linhas[0]['principal'])) {
                abort_if(! $informados && $anterior->principal_centavos > 0, 422, 'Há baixa anterior sem composição. Informe saldos_itens.');

                continue;
            }
            foreach ($linhas as $linha) {
                $ordem = $linha['item'];
                $pesos[$ordem] = max(0, $pesos[$ordem] - RateioFinanceiro::centavos($linha['principal']));
            }
        }
        if ($informados) {
            $selecionados = [];
            foreach ($dados['saldos_itens'] as $linha) {
                $item = (int) $linha['item'];
                $saldo = RateioFinanceiro::centavos($linha['valor']);
                if (isset($selecionados[$item]) || ! isset($pesos[$item]) || $saldo > $pesos[$item]) {
                    throw ValidationException::withMessages(['saldos_itens' => 'Confira a identificação, repetição e o saldo de cada item.']);
                }
                $selecionados[$item] = $saldo;
            }
            $pesos = array_replace(array_intersect_key($pesos, $selecionados), $selecionados);
        } elseif (isset($dados['itens_origem'])) {
            $pesos = array_intersect_key($pesos, array_flip(array_map('intval', $dados['itens_origem'])));
            if (count($pesos) !== count($dados['itens_origem'])) {
                throw ValidationException::withMessages(['itens_origem' => 'Item repetido ou inexistente na nota de origem.']);
            }
        }
        if (array_sum($pesos) <= 0 || $principal > array_sum($pesos)) {
            throw ValidationException::withMessages(['valor_principal' => 'Principal incompatível com o saldo dos itens elegíveis.']);
        }

        return $pesos;
    }

    /**
     * @param  array<int, int>  $pesos
     * @return list<array{item:int, peso:string, principal:string, juros:string, multa:string, total:string}>
     */
    private function ratear(array $pesos, int $juros, int $multa, int $principal): array
    {
        $partesJuros = RateioFinanceiro::distribuir($juros, $pesos);
        $partesMulta = RateioFinanceiro::distribuir($multa, $pesos);
        $principais = RateioFinanceiro::distribuir($principal, $pesos);
        $rateio = [];
        foreach ($pesos as $ordem => $peso) {
            if ($peso === 0) {
                continue;
            }
            $rateio[] = [
                'item' => $ordem, 'peso' => self::reais($peso), 'principal' => self::reais($principais[$ordem]),
                'juros' => self::reais($partesJuros[$ordem]), 'multa' => self::reais($partesMulta[$ordem]),
                'total' => self::reais($partesJuros[$ordem] + $partesMulta[$ordem]),
            ];
        }

        return $rateio;
    }

    public static function reais(int|string $centavos): string
    {
        return RateioFinanceiro::reais($centavos);
    }

    /** @param array<string, mixed>|null $substituto */
    public function desfazer(int $id, string $motivo, int $usuario, ?array $substituto = null): int
    {
        return DB::transaction(function () use ($id, $motivo, $usuario, $substituto): int {
            $origem = $this->autorizados()->where('e.id', $id)->lockForUpdate()->first();
            abort_unless($origem, 404);
            abort_unless($origem->situacao === 'ativo', 409, 'Este recebimento já foi desfeito.');
            $nota = Nfe::query()->where('encargo_id', $id)->lockForUpdate()->first();
            abort_if($nota && $nota->status !== NfeStatus::Cancelada
                && ($nota->status !== NfeStatus::Rascunho || $nota->numero !== null),
                409, 'Reconcilie ou regularize o documento de débito antes de alterar o recebimento.');
            DB::table('encargos')->where('id', $id)->update([
                'situacao' => $substituto ? 'renegociado' : 'estornado', 'motivo' => $motivo,
                'baixado_em' => now(), 'baixado_por' => $usuario, 'updated_at' => now(),
            ]);
            if ($substituto === null) {
                return $id;
            }
            abort_unless((int) $substituto['empresa_id'] === $origem->cedente_id
                && $substituto['tipo_documento'] === $origem->tipo_documento
                && (int) $substituto['documento_id'] === $origem->documento_id, 422, 'A renegociação deve manter a nota de origem.');

            return $this->registrar($substituto, $usuario, $id);
        });
    }

    private function autorizados(): Builder
    {
        $vendas = $this->access->scopeFiscalRecords(Nfe::query(), $this->request)->select('id')->whereColumn('nfes.cedente_id', 'e.cedente_id');
        $servicos = $this->access->scopeFiscalRecords(Nfse::query(), $this->request)->select('id')->whereColumn('nfses.cedente_id', 'e.cedente_id');

        return DB::table('encargos as e')->where(fn (Builder $query) => $query
            ->where(fn (Builder $venda) => $venda->where('e.tipo_documento', 'nfe')->whereIn('e.documento_id', $vendas))
            ->orWhere(fn (Builder $servico) => $servico->where('e.tipo_documento', 'nfse')->whereIn('e.documento_id', $servicos)));
    }

    /** @param array<string, mixed> $filtros */
    public function consulta(array $filtros = []): Builder
    {
        $query = $this->autorizados()->leftJoin('nfes as n', 'n.encargo_id', 'e.id')
            ->select(['e.*', 'n.id as nota_debito_id', 'n.status as status_nota', 'n.chave_acesso as chave_debito']);
        if (isset($filtros['empresa_id'])) {
            $query->where('e.cedente_id', $filtros['empresa_id']);
        }
        if (isset($filtros['competencia'])) {
            $inicio = $filtros['competencia'].'-01';
            $query->where('e.data_recebimento', '>=', $inicio)
                ->where('e.data_recebimento', '<', date('Y-m-d', strtotime($inicio.' +1 month')));
        }
        foreach (['ambiente', 'tipo_documento', 'documento_id', 'situacao'] as $campo) {
            if (isset($filtros[$campo])) {
                $query->where('e.'.$campo, $filtros[$campo]);
            }
        }

        if (isset($filtros['recebimento_id'])) {
            $query->where(fn (Builder $q) => $q->where('e.recebimento_id', $filtros['recebimento_id'])
                ->orWhere('e.recebimento_grupo', $filtros['recebimento_id']));
        }

        return $query;
    }

    /** @return array<string, mixed> */
    public function apresentar(object $linha): array
    {
        $dados = (array) $linha;
        foreach (self::VALORES as $campo) {
            $dados['valor_'.$campo] = self::reais($dados[$campo.'_centavos']);
            unset($dados[$campo.'_centavos']);
        }
        $dados['empresa_id'] = $dados['cedente_id'];
        unset($dados['cedente_id']);
        $dados['rateio'] = json_decode($linha->rateio, true, 32, JSON_THROW_ON_ERROR);
        $dados['competencia'] = substr($linha->data_recebimento, 0, 7);

        return $dados;
    }

    /** @return array<string, mixed> */
    public function obter(int $id): array
    {
        $linha = $this->consulta()->where('e.id', $id)->first();
        abort_unless($linha, 404);
        $dados = $this->apresentar($linha);
        $dados['conciliacao'] = null;
        if ($linha->chave_debito && $linha->status_nota === 'autorizada') {
            $nota = Nfe::findOrFail($linha->nota_debito_id);
            $esperado = ['cbs' => '0.00', 'ibs' => '0.00'];
            foreach ($nota->dados_debito['itens'] as $item) {
                $esperado['cbs'] = bcadd($esperado['cbs'], $item['cbs'], 2);
                $esperado['ibs'] = bcadd($esperado['ibs'], bcadd($item['ibs_uf'], $item['ibs_mun'], 2), 2);
            }
            $ambiente = $linha->ambiente === 'producao' ? 'producao_beta' : 'homologacao';
            $registros = DB::table('tributo_registros')->where('cedente_id', $linha->cedente_id)
                ->where('ambiente', $ambiente)->where('raiz', substr($nota->dados_debito['emitente'], 0, 8))
                ->where('chave', $linha->chave_debito)
                ->where('competencia', $dados['competencia'])->where('debito', true)->get()->groupBy('tributo');
            foreach ($esperado as $tributo => $valor) {
                $apurado = null;
                foreach ($registros->get($tributo, []) as $registro) {
                    $valores = json_decode($registro->valores, true, 32, JSON_THROW_ON_ERROR);
                    $parcela = $tributo === 'cbs' ? $valores['apurado'] : bcadd($valores['saldoDevedor'], $valores['extinto'], 2);
                    $apurado = bcadd($apurado ?? '0', $parcela, 2);
                }
                $dados['conciliacao'][$tributo] = [
                    'esperado' => $valor, 'observado' => $apurado,
                    'diferenca' => $apurado === null ? null : bcsub($apurado, $valor, 2),
                ];
            }
        }

        return $dados;
    }
}
