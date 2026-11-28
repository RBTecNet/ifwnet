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
use App\NotaNacional\Support\DanfsePdfGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class ProcessFiscalBatch implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $batchId) {}

    public function handle(): void
    {
        $b = FiscalBatch::findOrFail($this->batchId);
        if ($b->status !== 'pendente') {
            return;
        }
        $lock = Cache::lock('fiscal-installation-'.$b->user_id, 600);
        if (! $lock->get()) {
            $this->release(15);

            return;
        }
        try {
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
                    $n = match ($b->tipo) {
                        'nfe' => Nfe::findOrFail($id),'nfse' => Nfse::findOrFail($id),'nfe_recebida' => NfeRecebida::findOrFail($id),'nfse_recebida' => NfseRecebida::findOrFail($id)
                    };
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
                }
                $b->update(['resultados' => $results]);
            }
            if ($zip) {
                $zip->close();
            }
            $b->update(['status' => collect($results)->contains('status', 'erro') ? 'concluido_com_erros' : 'concluido', 'arquivo' => $path]);
        } finally {
            $lock->release();
        }
    }

    public function failed(?\Throwable $e): void
    {
        FiscalBatch::whereKey($this->batchId)->update(['status' => 'falha']);
    }
}
