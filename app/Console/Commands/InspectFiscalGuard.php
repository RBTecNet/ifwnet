<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class InspectFiscalGuard extends Command
{
    protected $signature = 'fiscal:inspecionar-trava';

    protected $description = 'Consulta o controle fiscal sem liberá-lo';

    public function handle(): int
    {
        $guard = DB::table('fiscal_guards')->where('resource', 'installation')->first();
        if (! $guard) {
            $this->info('Nenhuma trava fiscal encontrada.');

            return self::SUCCESS;
        }

        $this->line('Identificador de conferência: '.hash('sha256', $guard->owner));
        $this->line('Criada em: '.$guard->created_at);
        $this->warn('A presença da trava não informa se o executor ainda está ativo.');

        return self::SUCCESS;
    }
}
