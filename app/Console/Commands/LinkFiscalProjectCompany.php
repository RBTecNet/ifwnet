<?php

namespace App\Console\Commands;

use App\Models\Cedente;
use App\Models\Project;
use Illuminate\Console\Command;

class LinkFiscalProjectCompany extends Command
{
    protected $signature = 'fiscal:project:link-company {project} {cedente} {--revoke}';

    protected $description = 'Concede ou revoga a autorização de um projeto sobre um CNPJ cadastrado';

    public function handle(): int
    {
        $project = Project::findOrFail($this->argument('project'));
        $cedente = Cedente::findOrFail($this->argument('cedente'));
        if ($this->option('revoke')) {
            $project->cedentes()->detach($cedente->id);
            $this->info('Autorização do CNPJ removida.');
        } else {
            $project->cedentes()->syncWithoutDetaching([$cedente->id]);
            $this->info('CNPJ vinculado ao projeto.');
        }

        return self::SUCCESS;
    }
}
