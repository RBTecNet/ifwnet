<?php

namespace App\Console\Commands;

use App\Services\Fiscal\ColetaCbsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AtualizarApuracoes extends Command
{
    protected $signature = 'fiscal:atualizar-apuracoes';

    protected $description = 'Acompanha tíquetes de CBS já abertos e importa os retornos disponíveis';

    public function handle(ColetaCbsService $servico): int
    {
        DB::table('tributo_coletas')->where('status', 'abrindo')->where('created_at', '<', now()->subMinutes(10))
            ->update(['status' => 'incerta', 'erro' => 'Abertura interrompida. Verifique a Receita antes de repetir.', 'updated_at' => now()]);
        $ids = DB::table('tributo_coletas')->where('status', 'pendente')->where('proxima_consulta', '<=', now())
            ->orderBy('proxima_consulta')->limit(25)->pluck('id');
        foreach ($ids as $id) {
            $servico->atualizar($id);
        }
        $this->info($ids->count().' coleta(s) verificada(s).');

        return self::SUCCESS;
    }
}
