<?php

namespace App\Console\Commands;

use App\Models\Cedente;
use App\Models\User;
use App\NotaFiscal\Actions\SincronizarNfesRecebidasAction;
use App\NotaNacional\Actions\DistribuirDfeNsuAction;
use App\Services\Fiscal\FiscalGuard;
use App\Services\Fiscal\HabilitacaoNsuService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SyncNsu extends Command
{
    protected $signature = 'fiscal:sincronizar-nsu {--empresa= : Limita ao ID de empresa}';

    protected $description = 'Sincroniza NF-e e NFS-e habilitadas respeitando os intervalos de consulta';

    public function handle(): int
    {
        $u = User::whereNotNull('api_key_hash')->firstOrFail();
        $lock = Cache::lock('fiscal-installation-'.$u->id, config('fiscal.lock_seconds'));
        if (! $lock->get()) {
            $this->warn('Outra operação está em andamento.');

            return self::SUCCESS;
        }
        $failed = false;
        $owner = null;
        $retainGuard = true;
        try {
            $owner = app(FiscalGuard::class)->acquire();
            if (! $owner) {
                $this->warn('Outra operação está em andamento.');

                return self::SUCCESS;
            }
            foreach (Cedente::when($this->option('empresa'), fn ($q) => $q->whereKey($this->option('empresa')))->cursor() as $c) {
                foreach (['nfe', 'nfse'] as $tipo) {
                    if (! app(HabilitacaoNsuService::class)->habilitada($c, $tipo)) {
                        continue;
                    }
                    try {
                        if ($tipo === 'nfe') {
                            app(SincronizarNfesRecebidasAction::class)->execute($c);
                        } else {
                            app(DistribuirDfeNsuAction::class)->execute($c);
                        }$this->info($c->id.' '.$tipo.' concluído');
                    } catch (\Throwable $e) {
                        $failed = true;
                        $this->error($c->id.' '.$tipo.': '.class_basename($e));
                    }
                }
            }
            $retainGuard = $failed;
        } finally {
            if ($owner && ! $retainGuard) {
                app(FiscalGuard::class)->release($owner);
            }
            $lock->release();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
