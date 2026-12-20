<?php

namespace App\Jobs;

use App\Models\FiscalBatch;
use App\Models\Nfe;
use App\Models\NfeRecebida;
use App\Models\Nfse;
use App\Models\NfseRecebida;
use App\NotaFiscal\Actions\TransmitirNfeAction;
use App\NotaFiscal\Support\DanfeGenerator;
use App\NotaNacional\Actions\EnviarDpsAction;
use App\NotaNacional\Actions\GerarDanfseRecebidaAction;
use App\NotaNacional\Exceptions\NfseRejeitadaException;
use App\NotaNacional\Support\DanfsePdfGenerator;
use App\Services\Fiscal\FiscalGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProcessFiscalBatch implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 300;

    public function __construct(public int $batchId) {}

    public function handle(): void
    {
        $b = FiscalBatch::findOrFail($this->batchId);
        if ($b->status !== 'pendente') {
            return;
        }
        $resources = $this->resolveBatchResources($b);
        $acquiredLocks = [];
        $acquiredGuards = [];
        $retainGuard = true;
        try {
            foreach ($resources as $resource) {
                $lock = Cache::lock('fiscal-guard-'.$resource, config('fiscal.lock_seconds'));
                if (! $lock->get()) {
                    $retainGuard = false;
                    $this->release(15);

                    return;
                }
                $acquiredLocks[$resource] = $lock;
            }
            foreach ($resources as $resource) {
                $owner = app(FiscalGuard::class)->acquire($resource);
                if (! $owner) {
                    $retainGuard = false;
                    $this->release(15);

                    return;
                }
                $acquiredGuards[$resource] = $owner;
            }
            $b->update(['status' => 'processando']);
            $results = [];
            $zip = null;
            $path = null;
            if ($b->acao === 'pdf') {
                $path = 'batches/'.$b->id.'.zip';
                Storage::disk('local')->makeDirectory('batches');
                $zip = new \ZipArchive;
                if ($zip->open(Storage::disk('local')->path($path), \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                    throw new \RuntimeException('Falha ao criar ZIP.');
                }
            }
            foreach ($b->itens as $id) {
                try {
                    throw_unless($b->project_id && DB::table('projects')->where('id', $b->project_id)->where('ativo', true)->exists(), ModelNotFoundException::class);
                    $n = $this->findDocument($b->tipo, $id);
                    if (in_array($b->tipo, ['nfe', 'nfse'], true)) {
                        throw_unless((int) $n->project_id === (int) $b->project_id, ModelNotFoundException::class);
                    }
                    throw_unless(DB::table('project_cedente')->where('project_id', $b->project_id)->where('cedente_id', $n->cedente_id)->exists(), ModelNotFoundException::class);
                    if ($b->acao === 'transmitir') {
                        $n = $b->tipo === 'nfe' ? app(TransmitirNfeAction::class)->execute($n) : app(EnviarDpsAction::class)->execute($n, $n->cedente);
                        if ($b->tipo === 'nfse' && $n->isAutorizada() && $n->substitui_nfse_id) {
                            $n->nfseSubstituida()->update(['status' => Nfse::STATUS_SUBSTITUIDA]);
                        }
                        $results[] = ['id' => $id, 'status' => $n->status instanceof \BackedEnum ? $n->status->value : $n->status];
                    } else {
                        if ($b->tipo === 'nfse') {
                            abort_unless(in_array($n->status, ['autorizada', 'cancelada', 'substituida']), 422, 'NFS-e não autorizada.');
                        }
                        $pdf = match ($b->tipo) {
                            'nfe' => app(DanfeGenerator::class)->gerar($n),'nfse' => app(DanfsePdfGenerator::class)->generate($n),'nfe_recebida' => app(DanfeGenerator::class)->gerarDeCaminho($n->xml_path),'nfse_recebida' => app(GerarDanfseRecebidaAction::class)->execute($n)
                        };
                        $zip->addFromString($b->tipo.'-'.$id.'.pdf', $pdf);
                        $results[] = ['id' => $id, 'status' => 'concluido'];
                    }
                } catch (\Throwable $e) {
                    $results[] = ['id' => $id, 'status' => 'erro', 'referencia' => class_basename($e)];
                    if ($b->acao === 'transmitir' && ! $e instanceof ModelNotFoundException && ! $e instanceof NfseRejeitadaException) {
                        $b->update(['resultados' => $results]);

                        return;
                    }
                }
                $b->update(['resultados' => $results]);
            }
            if ($zip) {
                $zip->close();
            }
            $b->update(['status' => collect($results)->contains('status', 'erro') ? 'concluido_com_erros' : 'concluido', 'arquivo' => $path]);
            $retainGuard = false;
        } finally {
            if (! $retainGuard) {
                foreach ($acquiredGuards as $resource => $owner) {
                    app(FiscalGuard::class)->release($owner, $resource);
                }
            }
            foreach ($acquiredLocks as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * Adquire sempre os guards por empresa em ordem deterministica para evitar deadlock
     * e impedir que um lote misto ignore travas retidas de uma empresa especifica.
     *
     * @return list<string>
     */
    private function resolveBatchResources(FiscalBatch $b): array
    {
        if (empty($b->itens)) {
            return [FiscalGuard::FALLBACK];
        }

        $cedenteIds = match ($b->tipo) {
            'nfe' => Nfe::query()->whereIn('id', $b->itens)->distinct()->pluck('cedente_id'),
            'nfse' => Nfse::query()->whereIn('id', $b->itens)->distinct()->pluck('cedente_id'),
            'nfe_recebida' => NfeRecebida::query()->whereIn('id', $b->itens)->distinct()->pluck('cedente_id'),
            'nfse_recebida' => NfseRecebida::query()->whereIn('id', $b->itens)->distinct()->pluck('cedente_id'),
            default => collect(),
        };

        $resources = $cedenteIds
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => FiscalGuard::forCedente((int) $id))
            ->unique()
            ->sort()
            ->values()
            ->all();

        return $resources !== [] ? $resources : [FiscalGuard::FALLBACK];
    }

    private function findDocument(string $tipo, int $id): Nfe|Nfse|NfeRecebida|NfseRecebida
    {
        return match ($tipo) {
            'nfe' => Nfe::findOrFail($id),
            'nfse' => Nfse::findOrFail($id),
            'nfe_recebida' => NfeRecebida::findOrFail($id),
            'nfse_recebida' => NfseRecebida::findOrFail($id),
        };
    }

    public function failed(?\Throwable $e): void
    {
        FiscalBatch::whereKey($this->batchId)->update(['status' => 'falha']);
    }
}
