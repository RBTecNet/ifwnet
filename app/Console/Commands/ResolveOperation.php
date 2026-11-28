<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ResolveOperation extends Command
{
    protected $signature = 'fiscal:resolver-operacao {id} {resultado : Arquivo JSON com o resultado confirmado por consulta} {--http=200}';

    protected $description = 'Finaliza o registro de idempotência após reconciliação administrativa sem transmitir documentos';

    public function handle(): int
    {
        $op = DB::table('api_operations')->find($this->argument('id'));
        if (! $op || $op->state !== 'processing') {
            $this->error('Operação inexistente ou já concluída.');

            return self::FAILURE;
        }
        $json = file_get_contents($this->argument('resultado'));
        json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $status = (int) $this->option('http');
        if ($status < 200 || $status >= 500) {
            return self::FAILURE;
        }
        DB::table('api_operations')->where('id', $op->id)->where('state', 'processing')->update(['state' => 'complete', 'response' => $json, 'status' => $status, 'updated_at' => now()]);
        $this->info('Resultado registrado. Nenhum documento foi transmitido.');

        return self::SUCCESS;
    }
}
