<?php

namespace App\Console\Commands;

use App\Models\Cedente;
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
        $failed = false;
        $cedentes = Cedente::when($this->option('empresa'), fn ($q) => $q->whereKey($this->option('empresa')))->cursor();
        $found = false;

        foreach ($cedentes as $c) {
            $found = true;
            $resource = FiscalGuard::forCedente((int) $c->id);
            $lock = Cache::lock('fiscal-guard-'.$resource, config('fiscal.lock_seconds'));
            if (! $lock->get()) {
                $this->warn('Outra operação está em andamento.');

                continue;
            }
            $owner = null;
            $retainGuard = true;
            $empresaFailed = false;
            try {
                $owner = app(FiscalGuard::class)->acquire($resource);
                if (! $owner) {
                    $this->warn('Outra operação está em andamento.');

                    continue;
                }
                foreach (['nfe', 'nfse'] as $tipo) {
                    if (! app(HabilitacaoNsuService::class)->habilitada($c, $tipo)) {
                        continue;
                    }
                    try {
                        if ($tipo === 'nfe') {
                            app(SincronizarNfesRecebidasAction::class)->execute($c);
                        } else {
                            app(DistribuirDfeNsuAction::class)->execute($c);
                        }
                        $this->info($c->id.' '.$tipo.' concluído');
                    } catch (\Throwable $e) {
                        $empresaFailed = true;
                        $failed = true;
                        $this->error($c->id.' '.$tipo.': '.class_basename($e));
                    }
                }
                $retainGuard = $empresaFailed;
            } finally {
                if ($owner && ! $retainGuard) {
                    app(FiscalGuard::class)->release($owner, $resource);
                }
                $lock->release();
            }
        }

        if (! $found) {
            $resource = $this->option('empresa') ? FiscalGuard::forCedente((int) $this->option('empresa')) : FiscalGuard::FALLBACK;
            $lock = Cache::lock('fiscal-guard-'.$resource, config('fiscal.lock_seconds'));
            if (! $lock->get()) {
                $this->warn('Outra operação está em andamento.');

                return self::SUCCESS;
            }
            try {
                $owner = app(FiscalGuard::class)->acquire($resource);
                if (! $owner) {
                    $this->warn('Outra operação está em andamento.');

                    return self::SUCCESS;
                }
                app(FiscalGuard::class)->release($owner, $resource);
            } finally {
                $lock->release();
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
