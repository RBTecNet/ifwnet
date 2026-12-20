<?php

namespace Tests\Feature;

use App\Jobs\ProcessFiscalBatch;
use App\Models\Cedente;
use App\Models\Cliente;
use App\Models\FiscalBatch;
use App\Models\Nfe;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FiscalBatchProcessTest extends TestCase
{
    public function test_controle_duravel_admite_um_unico_processo(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'ifw-test-');
        $this->assertNotFalse($database);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $database, 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->assertSame($database, DB::connection('sqlite')->getDatabaseName());

        try {
            $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertSuccessful();
            $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => ''];
            $first = new Process([PHP_BINARY, 'tests/Support/FiscalGuardProbe.php'], base_path(), $env);
            $second = new Process([PHP_BINARY, 'tests/Support/FiscalGuardProbe.php'], base_path(), $env);
            $first->start();
            $second->start();
            $first->wait();
            $second->wait();
            $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
            $this->assertTrue($second->isSuccessful(), $second->getErrorOutput());
            $results = [$first->getOutput(), $second->getOutput()];
            sort($results);
            $this->assertSame(['adquirido', 'ocupado'], $results);
            $this->assertDatabaseCount('fiscal_guards', 1);
        } finally {
            DB::disconnect('sqlite');
            unlink($database);
        }
    }

    public function test_worker_interrompido_durante_transmissao_simulada_nao_reenvia(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'ifw-test-');
        $this->assertNotFalse($database);
        $marker = $database.'.marker';
        $worker = null;
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => $database,
            'database.connections.sqlite.url' => null, 'cache.default' => 'database', 'queue.default' => 'database',
        ]);
        DB::purge('sqlite');
        $this->assertSame($database, DB::connection('sqlite')->getDatabaseName());

        try {
            $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertSuccessful();
            $user = User::factory()->create(['api_key_hash' => hash('sha256', 'chave-teste')]);
            $project = Project::create(['name' => 'Projeto teste', 'slug' => 'projeto-teste']);
            $company = Cedente::create(['razao_social' => 'Empresa de teste']);
            $project->cedentes()->attach($company);
            $client = Cliente::create(['project_id' => $project->id, 'razao_social' => 'Cliente de teste']);
            $note = Nfe::create([
                'project_id' => $project->id, 'cedente_id' => $company->id, 'cliente_id' => $client->id, 'natureza_operacao_id' => 1,
                'ambiente' => 'homologacao', 'codigo_numerico' => '12345678', 'crt' => 1,
                'indicador_ie_destinatario' => 9, 'destino_operacao' => 1, 'cfop' => '5102',
            ]);
            $completed = $note->replicate();
            $completed->save();
            $batch = FiscalBatch::create(['project_id' => $project->id, 'user_id' => $user->id, 'tipo' => 'nfe', 'acao' => 'transmitir', 'itens' => [$completed->id, $note->id]]);
            Queue::push(new ProcessFiscalBatch($batch->id));
            $env = [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database,
                'DB_URL' => '', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database',
                'IFW_TEST_MARKER' => $marker,
                'IFW_TEST_COMPLETED_NOTE' => (string) $completed->id,
            ];
            $before = new Process([PHP_BINARY, 'tests/Support/InterruptionWorker.php', 'queue:work', 'database', '--once'], base_path(), $env + ['IFW_TEST_PHASE' => 'before']);
            $worker = $before;
            $before->start();
            $deadline = microtime(true) + 10;
            while (! file_exists($marker) && $before->isRunning() && microtime(true) < $deadline) {
                usleep(50000);
            }
            $this->assertFileExists($marker, $before->getErrorOutput());
            $this->assertSame('antes-do-processamento', file_get_contents($marker));
            $before->signal(9);
            $before->wait();
            $this->assertSame('pendente', $batch->fresh()->status);
            $this->assertSame(0, $note->fresh()->tentativas);
            unlink($marker);
            DB::table('jobs')->update(['reserved_at' => now()->subSeconds(700)->timestamp]);

            $worker = new Process([PHP_BINARY, 'tests/Support/InterruptionWorker.php', 'queue:work', 'database', '--once'], base_path(), $env);
            $worker->start();
            $deadline = microtime(true) + 10;
            while (! file_exists($marker) && $worker->isRunning() && microtime(true) < $deadline) {
                usleep(50000);
            }
            $this->assertFileExists($marker, $worker->getErrorOutput());
            $this->assertTrue($worker->isRunning());
            DB::table('cache_locks')->update(['expiration' => now()->subSecond()->timestamp]);
            $otherLock = Cache::lock('fiscal-installation-'.$user->id, 600);
            $this->assertTrue($otherLock->get());
            $this->assertTrue($worker->isRunning());
            $otherLock->release();
            $sync = new Process([PHP_BINARY, 'artisan', 'fiscal:sincronizar-nsu'], base_path(), $env);
            $sync->setTimeout(10);
            $sync->run();
            $this->assertTrue($sync->isSuccessful(), $sync->getErrorOutput());
            $this->assertStringContainsString('Outra operação está em andamento.', $sync->getOutput());
            $worker->signal(9);
            $worker->wait();
            $this->assertDatabaseCount('fiscal_guards', 1);
            $this->assertSame('processando', $batch->fresh()->status);
            $this->assertSame('transmitindo', $note->fresh()->status->value);
            $this->assertSame(1, $note->fresh()->tentativas);
            $this->assertSame([['id' => $completed->id, 'status' => 'autorizada']], $batch->fresh()->resultados);
            $this->assertSame(1, $completed->fresh()->tentativas);

            DB::table('jobs')->update(['reserved_at' => now()->subSeconds(700)->timestamp]);
            $replacement = new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--once'], base_path(), $env);
            $replacement->setTimeout(45);
            $replacement->run();
            $this->assertTrue($replacement->isSuccessful(), $replacement->getErrorOutput());
            $this->assertSame('processando', $batch->fresh()->status);
            $this->assertSame(1, $note->fresh()->tentativas);
            $this->assertSame(1, $completed->fresh()->tentativas);
            $this->assertSame([['id' => $completed->id, 'status' => 'autorizada']], $batch->fresh()->resultados);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('fiscal_guards', 1);
        } finally {
            if ($worker && $worker->isRunning()) {
                $worker->stop(1, 9);
            }
            DB::disconnect('sqlite');
            if (is_file($marker)) {
                unlink($marker);
            }
            unlink($database);
        }
    }

    public function test_worker_em_outro_processo_aguarda_lock_compartilhado(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'ifw-test-');
        $this->assertNotFalse($database);
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $database,
            'database.connections.sqlite.url' => null,
            'cache.default' => 'database',
            'queue.default' => 'database',
        ]);
        DB::purge('sqlite');
        $this->assertSame($database, DB::connection('sqlite')->getDatabaseName());

        try {
            $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertSuccessful();
            $user = User::factory()->create(['api_key_hash' => hash('sha256', 'chave-de-teste')]);
            $project = Project::create(['name' => 'Projeto teste', 'slug' => 'projeto-teste']);
            $project->users()->attach($user, ['role' => 'operator']);
            $batch = FiscalBatch::create(['project_id' => $project->id, 'user_id' => $user->id, 'tipo' => 'nfe', 'acao' => 'transmitir', 'itens' => [999999]]);
            $lock = Cache::lock('fiscal-installation-'.$user->id, 600);
            $this->assertTrue($lock->get());
            Queue::push(new ProcessFiscalBatch($batch->id));

            $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'chave-de-teste'])->assertOk()->json('access_token');
            $this->withToken($token)->postJson('/api/v1/catalogos/clientes', [], ['Idempotency-Key' => 'lock-compartilhado-001'])->assertConflict();

            $sync = new Process([PHP_BINARY, 'artisan', 'fiscal:sincronizar-nsu'], base_path(), [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database,
                'DB_URL' => '', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database',
            ]);
            $sync->setTimeout(45);
            $sync->run();
            $this->assertTrue($sync->isSuccessful(), $sync->getErrorOutput());
            $this->assertStringContainsString('Outra operação está em andamento.', $sync->getOutput());

            $runWorker = function () use ($database): Process {
                $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--once', '--tries=1', '--timeout=30'], base_path(), [
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database,
                    'DB_URL' => '', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database',
                ]);
                $worker->setTimeout(45);
                $worker->run();

                return $worker;
            };

            $worker = $runWorker();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
            $this->assertSame('pendente', $batch->fresh()->status);
            $this->assertDatabaseCount('jobs', 1);
            $this->assertSame(1, DB::table('jobs')->first()->attempts);

            $lock->release();
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $worker = $runWorker();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
            $this->assertSame('concluido_com_erros', $batch->fresh()->status);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('failed_jobs', 0);
        } finally {
            DB::disconnect('sqlite');
            unlink($database);
        }
    }
}
