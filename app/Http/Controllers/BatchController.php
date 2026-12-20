<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessFiscalBatch;
use App\Models\FiscalBatch;
use App\Models\Nfe;
use App\Models\NfeRecebida;
use App\Models\Nfse;
use App\Models\NfseRecebida;
use App\Services\Projects\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class BatchController
{
    public function store(Request $r)
    {
        $access = app(ProjectAccess::class);
        $projectId = $access->activeId($r);
        $d = $r->validate(['tipo' => 'required|in:nfe,nfse,nfe_recebida,nfse_recebida', 'acao' => 'required|in:transmitir,pdf', 'itens' => 'required|array|min:1|max:100', 'itens.*' => 'required|integer|distinct|min:1']);
        abort_if($d['acao'] === 'transmitir' && str_contains($d['tipo'], 'recebida'), 422, 'Documentos recebidos não podem ser transmitidos.');
        $model = match ($d['tipo']) {
            'nfe' => Nfe::class,'nfse' => Nfse::class,'nfe_recebida' => NfeRecebida::class,'nfse_recebida' => NfseRecebida::class
        };
        $items = $model::query()->whereIn('id', $d['itens'])->get();
        abort_unless($items->count() === count($d['itens']), 404);
        foreach ($items as $item) {
            if (in_array($d['tipo'], ['nfe', 'nfse'], true)) {
                $access->authorizeFiscalRecord($r, (int) $item->project_id, (int) $item->cedente_id, 'write');
            } else {
                $access->authorizeCedente($r, (int) $item->cedente_id, 'write');
            }
        }
        $b = FiscalBatch::create($d + ['project_id' => $projectId, 'user_id' => $r->user()->id]);
        ProcessFiscalBatch::dispatch($b->id)->afterCommit();

        return response()->json(['data' => $b], 202);
    }

    public function index(Request $r)
    {
        return app(ProjectAccess::class)->scopeProjects(FiscalBatch::query(), $r)->orderByDesc('id')->paginate(20);
    }

    public function show(FiscalBatch $lote, Request $r)
    {
        app(ProjectAccess::class)->authorizeProject($r, (int) $lote->project_id);

        return ['data' => $lote];
    }

    public function download(FiscalBatch $lote, Request $r)
    {
        app(ProjectAccess::class)->authorizeProject($r, (int) $lote->project_id);
        abort_unless($lote->arquivo && in_array($lote->status, ['concluido', 'concluido_com_erros']), 409, 'Arquivo ainda não disponível.');

        return Storage::disk('local')->download($lote->arquivo);
    }
}
