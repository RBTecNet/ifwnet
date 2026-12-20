<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecoverFiscalGuard extends Command
{
    protected $signature = 'fiscal:liberar-trava {hash : Identificador exibido na inspeção} {--operador=} {--motivo=} {--referencia=} {--executor-parado} {--fisco-conferido}';

    protected $description = 'Libera controle fiscal após conferências administrativas explícitas';

    public function handle(): int
    {
        $operator = trim((string) $this->option('operador'));
        $reason = trim((string) $this->option('motivo'));
        $reference = trim((string) $this->option('referencia'));
        $hash = (string) $this->argument('hash');
        if (! $this->option('executor-parado') || ! $this->option('fisco-conferido')
            || mb_strlen($operator) < 3 || mb_strlen($operator) > 100
            || mb_strlen($reason) < 15 || mb_strlen($reason) > 500
            || mb_strlen($reference) < 3 || mb_strlen($reference) > 255
            || ! preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            $this->error('Informe operador, motivo, referência e confirme as duas conferências.');

            return self::FAILURE;
        }

        $released = DB::transaction(function () use ($operator, $reason, $reference, $hash): bool {
            $guard = DB::table('fiscal_guards')->where('resource', 'installation')->lockForUpdate()->first();
            if (! $guard || ! hash_equals(hash('sha256', $guard->owner), $hash)) {
                return false;
            }
            if (DB::table('api_operations')->where('state', 'processing')->exists()
                || DB::table('fiscal_batches')->where('status', 'processando')->exists()
                || DB::table('nfes')->whereIn('status', ['transmitindo', 'aguardando_retorno'])->exists()
                || DB::table('nfses')->where('status', 'processando')->exists()
                || DB::table('nfe_eventos')->where('status', 'pendente')->exists()
                || DB::table('nfe_inutilizacoes')->where('status', 'pendente')->exists()
                || DB::table('nfse_eventos')->where('status', 'pendente')->exists()) {
                return false;
            }
            $deleted = DB::table('fiscal_guards')->where('resource', 'installation')->where('owner', $guard->owner)->delete();
            if ($deleted !== 1) {
                return false;
            }
            DB::table('fiscal_guard_recoveries')->insert([
                'owner_hash' => $hash, 'operador' => $operator, 'motivo' => $reason,
                'referencia' => $reference, 'created_at' => now(),
            ]);

            return true;
        });
        if (! $released) {
            $this->error('Trava ausente, alterada ou com operação fiscal pendente.');

            return self::FAILURE;
        }

        $this->info('Trava liberada e auditoria registrada. Nenhum documento foi transmitido.');

        return self::SUCCESS;
    }
}
