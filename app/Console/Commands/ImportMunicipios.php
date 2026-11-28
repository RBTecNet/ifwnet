<?php

namespace App\Console\Commands;

use App\Models\Municipio;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportMunicipios extends Command
{
    protected $signature = 'fiscal:municipios {arquivo : JSON com array de codigo_ibge, nome e uf}';

    protected $description = 'Importa referência municipal do IBGE de arquivo local';

    public function handle(): int
    {
        $rows = json_decode(file_get_contents($this->argument('arquivo')), true, 512, JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($rows) {
            foreach ($rows as $row) {
                validator($row, ['codigo_ibge' => 'required|digits:7', 'nome' => 'required|string|max:255', 'uf' => 'required|string|size:2'])->validate();
                Municipio::updateOrCreate(['codigo_ibge' => $row['codigo_ibge']], ['nome' => $row['nome'], 'uf' => $row['uf']]);
            }
        });
        $this->info('Municípios importados.');

        return self::SUCCESS;
    }
}
