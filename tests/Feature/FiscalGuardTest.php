<?php

namespace Tests\Feature;

use App\Jobs\ProcessFiscalBatch;
use App\Models\Cedente;
use App\Models\FiscalBatch;
use App\Models\Nfe;
use App\Models\NfeConfiguracao;
use App\Models\Nfse;
use App\Models\Project;
use App\Models\User;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\DTO\RespostaSefaz;
use App\NotaNacional\Actions\ConsultarNotaAction;
use App\NotaNacional\Actions\EnviarDpsAction;
use App\NotaNacional\Exceptions\NfseRejeitadaException;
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

    public function test_lote_misto_respeita_guard_retido_de_uma_das_empresas(): void
    {
        config(['queue.default' => 'database']);
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Projeto misto', 'slug' => 'projeto-misto']);
        $c1 = Cedente::create(['razao_social' => 'Empresa 1']);
        $c2 = Cedente::create(['razao_social' => 'Empresa 2']);
        $project->cedentes()->attach([$c1->id, $c2->id]);

        $n1 = Nfse::create(['project_id' => $project->id, 'cedente_id' => $c1->id, 'status' => 'pendente', 'ambiente' => 'homologacao', 'numero_dps' => 1, 'serie_dps' => 1]);
        $n2 = Nfse::create(['project_id' => $project->id, 'cedente_id' => $c2->id, 'status' => 'pendente', 'ambiente' => 'homologacao', 'numero_dps' => 1, 'serie_dps' => 1]);

        $this->assertNotNull(app(FiscalGuard::class)->acquire(FiscalGuard::forCedente($c1->id)));

        $batch = FiscalBatch::create(['project_id' => $project->id, 'user_id' => $user->id, 'tipo' => 'nfse', 'acao' => 'transmitir', 'itens' => [$n1->id, $n2->id]]);
        Queue::push(new ProcessFiscalBatch($batch->id));

        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->assertSame('pendente', $batch->fresh()->status);
        $this->assertDatabaseMissing('fiscal_guards', ['resource' => FiscalGuard::forCedente($c2->id)]);
        $this->assertDatabaseHas('fiscal_guards', ['resource' => FiscalGuard::forCedente($c1->id)]);
    }

    public function test_reconciliar_documento_resolve_nfe_pendente_e_libera_trava(): void
    {
        $project = Project::create(['name' => 'Projeto rec', 'slug' => 'projeto-rec']);
        $c = Cedente::create(['razao_social' => 'Empresa Rec', 'cnpj' => '12345678000195']);
        NfeConfiguracao::create(['cedente_id' => $c->id, 'ambiente_nfe' => 'homologacao', 'serie_padrao' => 1]);
        $project->cedentes()->attach($c);

        $nfe = Nfe::create([
            'project_id' => $project->id, 'cedente_id' => $c->id, 'modelo' => 55,
            'natureza_operacao_id' => DB::table('nfe_naturezas_operacao')->value('id'),
            'status' => 'transmitindo', 'ambiente' => 'homologacao', 'serie' => 1, 'numero' => 1,
            'chave_acesso' => str_repeat('1', 44), 'codigo_numerico' => '12345678',
            'crt' => 1, 'indicador_ie_destinatario' => 9, 'destino_operacao' => 1, 'cfop' => '5102',
        ]);
        $resource = FiscalGuard::forCedente($c->id);
        $owner = app(FiscalGuard::class)->acquire($resource);
        $hash = hash('sha256', $owner);

        $this->artisan('fiscal:liberar-trava', [
            'hash' => $hash, '--resource' => $resource, '--operador' => 'Operador',
            '--motivo' => 'Tentativa antes da reconciliacao', '--referencia' => 'ticket-001',
            '--executor-parado' => true, '--fisco-conferido' => true,
        ])->assertFailed();

        $gateway = \Mockery::mock(NfeGatewayContract::class);
        $gateway->shouldReceive('consultarChave')->once()->andReturn(new RespostaSefaz(codigo: '217', motivo: 'NF-e nao consta na base'));
        $this->app->instance(NfeGatewayContract::class, $gateway);

        $this->artisan('fiscal:reconciliar-documento', [
            'tipo' => 'nfe', 'id' => $nfe->id, '--hash' => $hash,
            '--operador' => 'Operador', '--motivo' => 'Reconciliacao SEFAZ apos timeout',
            '--referencia' => 'ticket-001', '--executor-parado' => true,
            '--fisco-conferido' => true, '--liberar-trava' => true,
        ])->assertSuccessful();

        $this->assertSame('rejeitada', $nfe->fresh()->status->value);
        $this->assertDatabaseMissing('fiscal_guards', ['resource' => $resource]);
        $this->assertDatabaseHas('fiscal_guard_recoveries', ['resource' => $resource, 'owner_hash' => $hash]);
    }

    public function test_lote_com_nfse_rejeitada_continua_e_libera_guard(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Projeto nfse', 'slug' => 'projeto-nfse']);
        $c = Cedente::create(['razao_social' => 'Empresa NFSe']);
        $project->cedentes()->attach($c);

        $n1 = Nfse::create(['project_id' => $project->id, 'cedente_id' => $c->id, 'status' => 'pendente', 'ambiente' => 'homologacao', 'numero_dps' => 1, 'serie_dps' => 1]);
        $n2 = Nfse::create(['project_id' => $project->id, 'cedente_id' => $c->id, 'status' => 'pendente', 'ambiente' => 'homologacao', 'numero_dps' => 2, 'serie_dps' => 1]);

        $enviar = \Mockery::mock(EnviarDpsAction::class);
        $enviar->shouldReceive('execute')->once()->andThrow(new NfseRejeitadaException('Rejeicao E001'));
        $enviar->shouldReceive('execute')->once()->andReturnUsing(function (Nfse $nfse) {
            $nfse->update(['status' => 'autorizada']);

            return $nfse->fresh();
        });
        $this->app->instance(EnviarDpsAction::class, $enviar);

        $batch = FiscalBatch::create(['project_id' => $project->id, 'user_id' => $user->id, 'tipo' => 'nfse', 'acao' => 'transmitir', 'itens' => [$n1->id, $n2->id]]);
        (new ProcessFiscalBatch($batch->id))->handle();

        $fresh = $batch->fresh();
        $this->assertSame('concluido_com_erros', $fresh->status);
        $this->assertCount(2, $fresh->resultados);
        $this->assertSame('erro', $fresh->resultados[0]['status']);
        $this->assertSame('NfseRejeitadaException', $fresh->resultados[0]['referencia']);
        $this->assertSame('autorizada', $fresh->resultados[1]['status']);
        $this->assertDatabaseMissing('fiscal_guards', ['resource' => FiscalGuard::forCedente($c->id)]);
    }

    public function test_reconciliar_nfe_inconclusiva_nao_rejeita_nem_libera_trava(): void
    {
        $project = Project::create(['name' => 'Projeto inc', 'slug' => 'projeto-inc']);
        $c = Cedente::create(['razao_social' => 'Empresa Inc', 'cnpj' => '12345678000195']);
        NfeConfiguracao::create(['cedente_id' => $c->id, 'ambiente_nfe' => 'homologacao', 'serie_padrao' => 1]);
        $project->cedentes()->attach($c);

        $nfe = Nfe::create([
            'project_id' => $project->id, 'cedente_id' => $c->id, 'modelo' => 55,
            'natureza_operacao_id' => DB::table('nfe_naturezas_operacao')->value('id'),
            'status' => 'transmitindo', 'ambiente' => 'homologacao', 'serie' => 1, 'numero' => 1,
            'chave_acesso' => str_repeat('2', 44), 'codigo_numerico' => '12345678',
            'crt' => 1, 'indicador_ie_destinatario' => 9, 'destino_operacao' => 1, 'cfop' => '5102',
        ]);
        $resource = FiscalGuard::forCedente($c->id);
        $owner = app(FiscalGuard::class)->acquire($resource);
        $hash = hash('sha256', $owner);

        $gateway = \Mockery::mock(NfeGatewayContract::class);
        $gateway->shouldReceive('consultarChave')->once()->andReturn(new RespostaSefaz(codigo: '', motivo: 'Sem cStat'));
        $gateway->shouldReceive('consultarChave')->once()->andReturn(new RespostaSefaz(codigo: '999', motivo: 'Erro nao catalogado'));
        $this->app->instance(NfeGatewayContract::class, $gateway);

        foreach ([1, 2] as $ignored) {
            $this->artisan('fiscal:reconciliar-documento', [
                'tipo' => 'nfe', 'id' => $nfe->id, '--hash' => $hash,
                '--operador' => 'Operador', '--motivo' => 'Tentativa com resposta inconclusiva',
                '--referencia' => 'ticket-inc', '--executor-parado' => true,
                '--fisco-conferido' => true, '--liberar-trava' => true,
            ])->assertFailed();
        }

        $this->assertSame('transmitindo', $nfe->fresh()->status->value);
        $this->assertDatabaseHas('fiscal_guards', ['resource' => $resource]);
        $this->assertDatabaseCount('fiscal_guard_recoveries', 0);
    }

    public function test_reconciliar_nfse_substituta_autorizada_marca_original_como_substituida(): void
    {
        $project = Project::create(['name' => 'Projeto sub', 'slug' => 'projeto-sub']);
        $c = Cedente::create(['razao_social' => 'Empresa Sub']);
        $project->cedentes()->attach($c);

        $original = Nfse::create([
            'project_id' => $project->id, 'cedente_id' => $c->id, 'status' => 'autorizada',
            'ambiente' => 'homologacao', 'numero_dps' => 1, 'serie_dps' => 1,
            'chave_acesso' => str_repeat('3', 50),
        ]);
        $substituta = Nfse::create([
            'project_id' => $project->id, 'cedente_id' => $c->id, 'status' => 'processando',
            'ambiente' => 'homologacao', 'numero_dps' => 2, 'serie_dps' => 1,
            'substitui_nfse_id' => $original->id, 'chave_acesso' => str_repeat('4', 50),
        ]);

        $consultar = \Mockery::mock(ConsultarNotaAction::class);
        $consultar->shouldReceive('execute')->once()->with($substituta->chave_acesso)->andReturnUsing(function () use ($substituta) {
            $substituta->update(['status' => 'autorizada']);

            return $substituta->fresh();
        });
        $this->app->instance(ConsultarNotaAction::class, $consultar);

        $this->artisan('fiscal:reconciliar-documento', [
            'tipo' => 'nfse', 'id' => $substituta->id,
            '--operador' => 'Operador', '--motivo' => 'Reconciliacao de NFS-e substituta',
            '--referencia' => 'ticket-sub', '--executor-parado' => true,
            '--fisco-conferido' => true,
        ])->assertSuccessful();

        $this->assertSame('autorizada', $substituta->fresh()->status);
        $this->assertSame(Nfse::STATUS_SUBSTITUIDA, $original->fresh()->status);
    }
}
