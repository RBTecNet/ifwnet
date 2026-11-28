<?php

namespace App\NotaFiscal\Services;

use App\Models\Cedente;
use App\Models\Nfe;
use App\Models\NfeRecebida;
use App\NotaFiscal\DTO\DocumentoNsu;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Junta, numa lista so, tudo que existe de NF-e no CNPJ da empresa.
 *
 * As duas direcoes moram em tabelas diferentes — o que a empresa emitiu esta em `nfes`, o que
 * emitiram contra ela chega pela Distribuicao DFe em `nfe_recebidas` — e nenhuma consulta SQL
 * une as duas de forma honesta, porque as colunas nao se correspondem. Entao a uniao acontece
 * aqui, em memoria, ja no formato que a tela entende.
 *
 * O periodo da tela e curto de proposito (a validacao limita a poucos meses), entao a lista cabe
 * sem paginacao — e e isso que permite "selecionar todas" de verdade.
 */
class DocumentosNsuNfe
{
    /**
     * @param  array{data_inicio?: ?string, data_fim?: ?string, numero?: ?string, direcao?: string}  $filtros
     * @return Collection<int, DocumentoNsu>
     */
    public function buscar(Cedente $cedente, array $filtros): Collection
    {
        $direcao = $filtros['direcao'] ?? 'todas';

        $documentos = collect();

        if ($direcao !== DocumentoNsu::DIRECAO_RECEBIDA) {
            $documentos = $documentos->concat($this->emitidas($cedente, $filtros));
        }

        if ($direcao !== DocumentoNsu::DIRECAO_EMITIDA) {
            $documentos = $documentos->concat($this->recebidas($cedente, $filtros));
        }

        return $documentos
            ->sortByDesc(fn (DocumentoNsu $documento) => $documento->emitidaEm?->timestamp ?? 0)
            ->values();
    }

    /**
     * Um documento da lista, identificado pela chave de selecao ("emitida:12", "recebida:3").
     */
    public function encontrar(Cedente $cedente, string $selecao): ?DocumentoNsu
    {
        [$direcao, $id] = array_pad(explode(':', $selecao, 2), 2, null);

        if ($direcao === DocumentoNsu::DIRECAO_EMITIDA) {
            $nfe = Nfe::query()
                ->with('cedente', 'cliente')
                ->where('cedente_id', $cedente->id)
                ->find((int) $id);

            return $nfe !== null ? DocumentoNsu::daNotaEmitida($nfe) : null;
        }

        if ($direcao === DocumentoNsu::DIRECAO_RECEBIDA) {
            $recebida = NfeRecebida::query()
                ->where('cedente_id', $cedente->id)
                ->find((int) $id);

            return $recebida !== null ? DocumentoNsu::daNotaRecebida($recebida, $cedente) : null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $filtros
     * @return Collection<int, DocumentoNsu>
     */
    private function emitidas(Cedente $cedente, array $filtros): Collection
    {
        $numero = trim((string) ($filtros['numero'] ?? ''));
        $dataInicio = $filtros['data_inicio'] ?? null;
        $dataFim = $filtros['data_fim'] ?? null;

        return Nfe::query()
            ->with('cedente', 'cliente')
            ->where('cedente_id', $cedente->id)
            ->when($numero !== '', fn (Builder $q): Builder => $q->where('numero', $numero))
            ->when($numero === '' && $dataInicio, fn (Builder $q): Builder => $q->whereDate('created_at', '>=', $dataInicio))
            ->when($numero === '' && $dataFim, fn (Builder $q): Builder => $q->whereDate('created_at', '<=', $dataFim))
            ->get()
            ->map(fn (Nfe $nfe) => DocumentoNsu::daNotaEmitida($nfe));
    }

    /**
     * @param  array<string, mixed>  $filtros
     * @return Collection<int, DocumentoNsu>
     */
    private function recebidas(Cedente $cedente, array $filtros): Collection
    {
        $numero = trim((string) ($filtros['numero'] ?? ''));
        $dataInicio = $filtros['data_inicio'] ?? null;
        $dataFim = $filtros['data_fim'] ?? null;

        $recebidas = NfeRecebida::query()
            ->where('cedente_id', $cedente->id)
            ->when($numero === '' && $dataInicio, fn (Builder $q): Builder => $q->whereDate('emitida_em', '>=', $dataInicio))
            ->when($numero === '' && $dataFim, fn (Builder $q): Builder => $q->whereDate('emitida_em', '<=', $dataFim))
            ->get()
            ->map(fn (NfeRecebida $recebida) => DocumentoNsu::daNotaRecebida($recebida, $cedente));

        /**
         * A nota recebida nao guarda o numero: ele vive dentro da chave de acesso. Por isso o
         * filtro por numero e aplicado depois de montar o documento, e nao no SQL.
         */
        if ($numero !== '') {
            $recebidas = $recebidas->filter(
                fn (DocumentoNsu $documento) => $documento->numero === ltrim($numero, '0')
            );
        }

        return $recebidas->values();
    }
}
