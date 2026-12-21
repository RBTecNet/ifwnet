<?php

namespace App\Services\Fiscal;

use App\Models\Cedente;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ConsultaTributosService
{
    public function coletas(Cedente $empresa): Builder
    {
        return DB::table('tributo_coletas')->where('cedente_id', $empresa->id)->where('raiz', substr($empresa->cnpj, 0, 8))
            ->select(['id', 'cedente_id', 'raiz', 'ambiente', 'tributo', 'recurso', 'fonte', 'status', 'registros',
                'erro', 'proxima_consulta', 'concluida_em', 'created_at', 'updated_at']);
    }

    /** @param array<string, mixed> $filtros */
    private function registros(Cedente $empresa, array $filtros): Builder
    {
        $query = DB::table('tributo_registros as r')->where('r.cedente_id', $empresa->id)
            ->where('r.raiz', substr($empresa->cnpj, 0, 8))
            ->where('r.ambiente', $filtros['ambiente'] ?? 'homologacao');
        foreach (['tributo', 'chave', 'competencia'] as $campo) {
            if (isset($filtros[$campo])) {
                $query->where('r.'.$campo, $filtros[$campo]);
            }
        }

        return $query;
    }

    /** @param array<string, mixed> $filtros */
    public function listar(Cedente $empresa, string $recurso, array $filtros): LengthAwarePaginator
    {
        $query = $this->registros($empresa, $filtros)->join('tributo_coletas as c', 'c.id', '=', 'r.coleta_id')
            ->select(['r.id', 'r.coleta_id', 'r.ambiente', 'r.tributo', 'r.recurso', 'r.competencia', 'r.chave',
                'r.atualizacao', 'r.detalhes', 'r.valores', 'c.fonte']);
        match ($recurso) {
            'creditos', 'conciliacao' => $query->where('r.credito', true),
            'debitos' => $query->where('r.debito', true),
            default => $query->where('r.recurso', $recurso),
        };
        if ($recurso === 'conciliacao') {
            $query->selectSub(DB::table('nfe_recebidas')->select('id')->whereColumn('cedente_id', 'r.cedente_id')
                ->whereColumn('chave_acesso', 'r.chave')->limit(1), 'nfe_recebida_id');
            $query->selectSub(DB::table('nfse_recebidas')->select('id')->whereColumn('cedente_id', 'r.cedente_id')
                ->whereColumn('chave_acesso', 'r.chave')->limit(1), 'nfse_recebida_id');
        }

        return $query->orderByDesc('r.atualizacao')->orderByDesc('r.id')->paginate($filtros['per_page'] ?? 20)
            ->withQueryString()->through(function (object $item) use ($recurso): object {
                $item->detalhes = json_decode($item->detalhes, true, 32, JSON_THROW_ON_ERROR);
                $item->valores = json_decode($item->valores, true, 32, JSON_THROW_ON_ERROR);
                if ($recurso === 'conciliacao') {
                    $item->documento_localizado = $item->nfe_recebida_id !== null || $item->nfse_recebida_id !== null;
                }

                return $item;
            });
    }

    /**
     * @param  array<string, mixed>  $filtros
     * @return array<string, mixed>
     */
    public function saldos(Cedente $empresa, array $filtros): array
    {
        $ambiente = $filtros['ambiente'] ?? 'homologacao';
        $tributos = isset($filtros['tributo']) ? [$filtros['tributo']] : ($ambiente === 'homologacao' ? ['cbs', 'ibs'] : ['cbs']);
        $dados = [];
        foreach ($tributos as $tributo) {
            $dados[$tributo] = [
                'tipo' => $tributo === 'cbs' ? 'posicoes' : 'movimentos',
                'cobertura' => 'sem_dados', 'registros' => 0, 'ultima_atualizacao' => null,
                'saldo_credor_observado' => null, 'saldo_liberado_para_uso' => null, 'totais' => [],
            ];
        }

        /** Somar decimais como texto para preservar centavos também em SQLite. */
        $registros = $this->registros($empresa, $filtros)->select(['r.id', 'r.tributo', 'r.recurso', 'r.atualizacao', 'r.valores'])
            ->lazyById(500, 'r.id', 'id');
        foreach ($registros as $registro) {
            $tributo = $registro->tributo;
            $resumo = &$dados[$tributo];
            $resumo['cobertura'] = 'parcial';
            $resumo['registros']++;
            $resumo['ultima_atualizacao'] = max($resumo['ultima_atualizacao'], $registro->atualizacao);
            foreach (json_decode($registro->valores, true, 32, JSON_THROW_ON_ERROR) as $campo => $valor) {
                $anterior = $resumo['totais'][$registro->recurso][$campo] ?? '0';
                $resumo['totais'][$registro->recurso][$campo] = bcadd($anterior, $valor, 2);
            }
            $resumo['saldo_credor_observado'] = $resumo['totais'][$tributo === 'cbs' ? 'creditos' : 'movimentos']['saldoCredor'] ?? null;
            unset($resumo);
        }

        return [
            'empresa_id' => $empresa->id, 'cnpj_raiz' => substr($empresa->cnpj, 0, 8),
            'ambiente' => $ambiente, 'competencia' => $filtros['competencia'] ?? null,
            'chave' => $filtros['chave'] ?? null, 'moeda' => 'BRL', 'natureza' => 'informativa',
            'tributos' => $dados,
        ];
    }
}
