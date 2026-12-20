<?php

namespace App\Console\Commands;

use App\Models\NfeNaturezaOperacao;
use App\Models\Project;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CreateFiscalProject extends Command
{
    protected $signature = 'fiscal:project:create {name} {slug}';

    protected $description = 'Cria um projeto de integração fiscal';

    public function handle(): int
    {
        $project = DB::transaction(function () {
            $project = Project::create(['name' => $this->argument('name'), 'slug' => $this->argument('slug')]);
            NfeNaturezaOperacao::whereNull('project_id')->get()->each(function ($template) use ($project) {
                $natureza = $template->replicate();
                $natureza->project_id = $project->id;
                $natureza->save();
            });

            return $project;
        });
        $this->info('Projeto criado: '.$project->id);

        return self::SUCCESS;
    }
}
