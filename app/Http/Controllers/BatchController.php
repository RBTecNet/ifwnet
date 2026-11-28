<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessFiscalBatch;
use App\Models\FiscalBatch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class BatchController
{
    public function store(Request $r)
    {
        $d = $r->validate(['tipo' => 'required|in:nfe,nfse,nfe_recebida,nfse_recebida', 'acao' => 'required|in:transmitir,pdf', 'itens' => 'required|array|min:1|max:100', 'itens.*' => 'required|integer|distinct|min:1']);
        abort_if($d['acao'] === 'transmitir' && str_contains($d['tipo'], 'recebida'), 422, 'Documentos recebidos não podem ser transmitidos.');
        $table = match ($d['tipo']) {
            'nfe' => 'nfes','nfse' => 'nfses','nfe_recebida' => 'nfe_recebidas','nfse_recebida' => 'nfse_recebidas'
        };
        $r->validate(['itens.*' => 'exists:'.$table.',id']);
        $b = FiscalBatch::create($d + ['user_id' => $r->user()->id]);
        ProcessFiscalBatch::dispatch($b->id)->afterCommit();

        return response()->json(['data' => $b], 202);
    }

    public function index(Request $r)
    {
        return FiscalBatch::where('user_id', $r->user()->id)->orderByDesc('id')->paginate(20);
    }

    public function show(FiscalBatch $lote)
    {
        return ['data' => $lote];
    }

    public function download(FiscalBatch $lote)
    {
        abort_unless($lote->arquivo && in_array($lote->status, ['concluido', 'concluido_com_erros']), 409, 'Arquivo ainda não disponível.');

        return Storage::disk('local')->download($lote->arquivo);
    }
}
