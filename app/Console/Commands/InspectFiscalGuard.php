<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class InspectFiscalGuard extends Command
{
    protected $signature = 'fiscal:inspecionar-trava {--resource= : Filtra pelo recurso da trava}';

    protected $description = 'Consulta os controles fiscais ativos sem liberá-los';

    public function handle(): int
    {
        $guards = DB::table('fiscal_guards')
            ->when($this->option('resource'), fn ($q, $resource) => $q->where('resource', $resource))
            ->orderBy('created_at')
            ->get();

        if ($guards->isEmpty()) {
            $this->info('Nenhuma trava fiscal encontrada.');

            return self::SUCCESS;
        }

        foreach ($guards as $guard) {
            $this->line('Recurso: '.$guard->resource);
            $this->line('Identificador de conferência: '.hash('sha256', $guard->owner));
            $this->line('Criada em: '.$guard->created_at);
        }
        $this->warn('A presença da trava não informa se o executor ainda está ativo.');

        return self::SUCCESS;
    }
}
