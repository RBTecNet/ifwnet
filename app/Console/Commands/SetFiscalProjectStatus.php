<?php

namespace App\Console\Commands;

use App\Models\Project;
use Illuminate\Console\Command;

class SetFiscalProjectStatus extends Command
{
    protected $signature = 'fiscal:project:status {project} {status : ativo ou inativo}';

    protected $description = 'Ativa ou bloqueia um projeto e suas credenciais';

    public function handle(): int
    {
        $status = $this->argument('status');
        if (! in_array($status, ['ativo', 'inativo'], true)) {
            $this->error('Status deve ser ativo ou inativo.');

            return self::FAILURE;
        }
        Project::findOrFail($this->argument('project'))->update(['ativo' => $status === 'ativo']);
        $this->info('Status do projeto atualizado.');

        return self::SUCCESS;
    }
}
