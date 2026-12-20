<?php

namespace Tests\Feature;

use App\Jobs\ProcessFiscalBatch;
use App\Models\FiscalBatch;
use App\Models\Project;
use App\Models\User;
use App\Services\Fiscal\FiscalGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FiscalGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_recuperacao_exige_conferencias_e_registra_auditoria(): void
    {
        $guard = app(FiscalGuard::class);
        $owner = $guard->acquire();
        $this->assertNotNull($owner);
        $hash = hash('sha256', $owner);

        $this->artisan('fiscal:inspecionar-trava')->expectsOutputToContain($hash)->assertSuccessful();
        $args = ['hash' => $hash, '--operador' => 'Operador de teste', '--motivo' => 'Reconciliacao fiscal conferida', '--referencia' => 'protocolo-teste'];
        $this->artisan('fiscal:liberar-trava', $args)->assertFailed();
        $this->assertDatabaseCount('fiscal_guards', 1);
        $this->assertDatabaseCount('fiscal_guard_recoveries', 0);

        $this->artisan('fiscal:liberar-trava', $args + ['--executor-parado' => true, '--fisco-conferido' => true])->assertSuccessful();
        $this->assertDatabaseCount('fiscal_guards', 0);
        $this->assertDatabaseHas('fiscal_guard_recoveries', ['owner_hash' => $hash, 'operador' => 'Operador de teste', 'referencia' => 'protocolo-teste']);
    }

    public function test_recuperacao_nao_remove_trava_alterada(): void
    {
        $guard = app(FiscalGuard::class);
        $old = $guard->acquire();
        $this->assertTrue($guard->release($old));
        $this->assertNotNull($guard->acquire());

        $this->artisan('fiscal:liberar-trava', [
            'hash' => hash('sha256', $old), '--operador' => 'Operador de teste',
            '--motivo' => 'Reconciliacao fiscal conferida', '--referencia' => 'protocolo-teste',
            '--executor-parado' => true, '--fisco-conferido' => true,
        ])->assertFailed();
        $this->assertDatabaseCount('fiscal_guards', 1);
        $this->assertDatabaseCount('fiscal_guard_recoveries', 0);
    }

    public function test_recuperacao_nao_libera_operacao_pendente(): void
    {
        $owner = app(FiscalGuard::class)->acquire();
        DB::table('api_operations')->insert([
            'scope' => '1:POST:api/v1/nfes/1/transmitir', 'key' => 'pendente-01',
            'hash' => hash('sha256', '{}'), 'state' => 'processing', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('fiscal:liberar-trava', [
            'hash' => hash('sha256', $owner), '--operador' => 'Operador de teste',
            '--motivo' => 'Reconciliacao fiscal conferida', '--referencia' => 'protocolo-teste',
            '--executor-parado' => true, '--fisco-conferido' => true,
        ])->assertFailed();
        $this->assertDatabaseCount('fiscal_guards', 1);
        $this->assertDatabaseCount('fiscal_guard_recoveries', 0);
    }

    public function test_requisicao_nao_inicia_quando_controle_duravel_esta_ocupado(): void
    {
        $user = User::factory()->create(['api_key_hash' => hash('sha256', 'projeto-user-key')]);
        $project = Project::create(['name' => 'Projeto teste', 'slug' => 'projeto-teste']);
        $project->users()->attach($user, ['role' => 'operator']);
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'projeto-user-key'])->assertOk()->json('access_token');
        $this->withToken($token);
        $owner = app(FiscalGuard::class)->acquire();
        $this->assertNotNull($owner);

        $this->postJson('/api/v1/catalogos/clientes', [], ['Idempotency-Key' => 'controle-duravel-01'])->assertConflict();
        $this->assertDatabaseCount('municipios', 0);
    }

    public function test_lote_nao_inicia_quando_controle_duravel_esta_ocupado(): void
    {
        config(['queue.default' => 'database']);
        $user = User::factory()->create();
        $batch = FiscalBatch::create(['user_id' => $user->id, 'tipo' => 'nfe', 'acao' => 'transmitir', 'itens' => [999999]]);
        $this->assertNotNull(app(FiscalGuard::class)->acquire());
        Queue::push(new ProcessFiscalBatch($batch->id));

        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->assertSame('pendente', $batch->fresh()->status);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_sincronizacao_nao_inicia_quando_controle_duravel_esta_ocupado(): void
    {
        User::factory()->create(['api_key_hash' => hash('sha256', 'chave-teste')]);
        $this->assertNotNull(app(FiscalGuard::class)->acquire());

        $this->artisan('fiscal:sincronizar-nsu')->expectsOutput('Outra operação está em andamento.')->assertSuccessful();
    }

    public function test_falha_no_banco_nao_autoriza_operacao(): void
    {
        DB::shouldReceive('table')->once()->with('fiscal_guards')->andThrow(new \RuntimeException('Banco indisponível'));

        $this->expectException(\RuntimeException::class);
        app(FiscalGuard::class)->acquire();
    }

    public function test_operacao_permanece_bloqueada_apos_passagem_do_tempo(): void
    {
        $guard = app(FiscalGuard::class);
        $owner = $guard->acquire();
        $this->assertNotNull($owner);

        try {
            $this->travel(2)->days();
            $this->assertNull($guard->acquire());
            $this->assertFalse($guard->release('outro-proprietario'));
            $this->assertNull($guard->acquire());
            $this->assertTrue($guard->release($owner));
            $this->assertNotNull($guard->acquire());
        } finally {
            $this->travelBack();
        }
    }

    public function test_travas_particionadas_por_cedente_sao_independentes(): void
    {
        $guard = app(FiscalGuard::class);
        $r1 = FiscalGuard::forCedente(1);
        $r2 = FiscalGuard::forCedente(2);

        $owner1 = $guard->acquire($r1);
        $this->assertNotNull($owner1);
        $this->assertNull($guard->acquire($r1));

        $owner2 = $guard->acquire($r2);
        $this->assertNotNull($owner2);
        $this->assertFalse($guard->release($owner1, $r2));
        $this->assertTrue($guard->release($owner2, $r2));
        $this->assertNull($guard->acquire($r1));
        $this->assertTrue($guard->release($owner1, $r1));
    }

    public function test_recuperacao_escopada_por_cedente_registra_resource(): void
    {
        $guard = app(FiscalGuard::class);
        $r1 = FiscalGuard::forCedente(10);
        $r2 = FiscalGuard::forCedente(20);
        $owner1 = $guard->acquire($r1);
        $owner2 = $guard->acquire($r2);
        $hash1 = hash('sha256', $owner1);
        $hash2 = hash('sha256', $owner2);

        $this->artisan('fiscal:inspecionar-trava', ['--resource' => $r1])
            ->expectsOutputToContain('Recurso: '.$r1)
            ->expectsOutputToContain($hash1)
            ->doesntExpectOutputToContain($hash2)
            ->assertSuccessful();

        $this->artisan('fiscal:liberar-trava', [
            'hash' => $hash1, '--resource' => $r1, '--operador' => 'Operador de teste',
            '--motivo' => 'Reconciliacao fiscal conferida', '--referencia' => 'protocolo-c10',
            '--executor-parado' => true, '--fisco-conferido' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('fiscal_guard_recoveries', ['resource' => $r1, 'owner_hash' => $hash1]);
        $this->assertDatabaseHas('fiscal_guards', ['resource' => $r2]);
    }
}
