<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecoverFiscalGuard extends Command
{
    protected $signature = 'fiscal:liberar-trava {hash : Identificador exibido na inspeção} {--resource= : Recurso específico da trava} {--operador=} {--motivo=} {--referencia=} {--executor-parado} {--fisco-conferido}';

    protected $description = 'Libera controle fiscal após conferências administrativas explícitas';

    public function handle(): int
    {
        $operator = trim((string) $this->option('operador'));
        $reason = trim((string) $this->option('motivo'));
        $reference = trim((string) $this->option('referencia'));
        $resourceOption = $this->option('resource');
        $hash = (string) $this->argument('hash');
        if (! $this->option('executor-parado') || ! $this->option('fisco-conferido')
            || mb_strlen($operator) < 3 || mb_strlen($operator) > 100
            || mb_strlen($reason) < 15 || mb_strlen($reason) > 500
            || mb_strlen($reference) < 3 || mb_strlen($reference) > 255
            || ! preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            $this->error('Informe operador, motivo, referência e confirme as duas conferências.');

            return self::FAILURE;
        }

        $released = DB::transaction(function () use ($operator, $reason, $reference, $resourceOption, $hash): bool {
            $guards = DB::table('fiscal_guards')
                ->when($resourceOption, fn ($q, $resource) => $q->where('resource', $resource))
                ->lockForUpdate()
                ->get();

            $guard = $guards->first(fn ($item) => hash_equals(hash('sha256', $item->owner), $hash));
            if (! $guard || $this->hasPendingOperations((string) $guard->resource)) {
                return false;
            }

            $deleted = DB::table('fiscal_guards')
                ->where('resource', $guard->resource)
                ->where('owner', $guard->owner)
                ->delete();
            if ($deleted !== 1) {
                return false;
            }
            DB::table('fiscal_guard_recoveries')->insert([
                'resource' => $guard->resource,
                'owner_hash' => $hash,
                'operador' => $operator,
                'motivo' => $reason,
                'referencia' => $reference,
                'created_at' => now(),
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

    private function hasPendingOperations(string $resource): bool
    {
        if (str_starts_with($resource, 'cedente:')) {
            $cedenteId = (int) substr($resource, strlen('cedente:'));

            return DB::table('nfes')->where('cedente_id', $cedenteId)->whereIn('status', ['transmitindo', 'aguardando_retorno'])->exists()
                || DB::table('nfses')->where('cedente_id', $cedenteId)->where('status', 'processando')->exists()
                || DB::table('nfe_eventos')->whereIn('nfe_id', DB::table('nfes')->where('cedente_id', $cedenteId)->select('id'))->where('status', 'pendente')->exists()
                || DB::table('nfe_inutilizacoes')->where('cedente_id', $cedenteId)->where('status', 'pendente')->exists()
                || DB::table('nfse_eventos')->whereIn('nfse_id', DB::table('nfses')->where('cedente_id', $cedenteId)->select('id'))->where('status', 'pendente')->exists();
        }

        return DB::table('api_operations')->where('state', 'processing')->exists()
            || DB::table('fiscal_batches')->where('status', 'processando')->exists()
            || DB::table('nfes')->whereIn('status', ['transmitindo', 'aguardando_retorno'])->exists()
            || DB::table('nfses')->where('status', 'processando')->exists()
            || DB::table('nfe_eventos')->where('status', 'pendente')->exists()
            || DB::table('nfe_inutilizacoes')->where('status', 'pendente')->exists()
            || DB::table('nfse_eventos')->where('status', 'pendente')->exists();
    }
}
