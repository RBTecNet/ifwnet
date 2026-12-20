<?php

namespace Tests\Feature;

use App\Jobs\ProcessFiscalBatch;
use App\Models\Cedente;
use App\Models\Cliente;
use App\Models\FiscalBatch;
use App\Models\Nfe;
use App\Models\Project;
use App\Models\User;
use App\NotaFiscal\Actions\SincronizarNfesRecebidasAction;
use App\NotaFiscal\Actions\TransmitirNfeAction;
use App\Services\Fiscal\HabilitacaoNsuService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FiscalBatchQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_lote_aguarda_lock_e_processa_apos_liberacao(): void
    {
        config(['queue.default' => 'database']);
        Storage::fake('local');
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Projeto teste', 'slug' => 'projeto-teste']);
        $batch = FiscalBatch::create(['project_id' => $project->id, 'user_id' => $user->id, 'tipo' => 'nfe', 'acao' => 'pdf', 'itens' => [999999]]);
        $lock = Cache::lock('fiscal-guard-installation', 600);
        $this->assertTrue($lock->get());

        Queue::push(new ProcessFiscalBatch($batch->id));
        $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->assertSuccessful();
        $this->assertSame('pendente', $batch->fresh()->status);
        $this->assertDatabaseCount('jobs', 1);

        $lock->release();
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->assertSuccessful();

        $this->assertSame('concluido_com_erros', $batch->fresh()->status);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_excecao_nao_reprocessa_lote(): void
    {
        config(['queue.default' => 'database']);
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Projeto teste', 'slug' => 'projeto-teste']);
        $batch = FiscalBatch::create(['project_id' => $project->id, 'user_id' => $user->id, 'tipo' => 'nfe', 'acao' => 'pdf', 'itens' => [999999]]);
        Storage::shouldReceive('disk')->once()->with('local')->andThrow(new \RuntimeException('Falha de armazenamento'));

        Queue::push(new ProcessFiscalBatch($batch->id));
        $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->assertSuccessful();

        $this->assertSame('falha', $batch->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_lote_ja_em_processamento_nao_e_reexecutado(): void
    {
        config(['queue.default' => 'database']);
        $user = User::factory()->create();
        $batch = FiscalBatch::create([
            'user_id' => $user->id, 'tipo' => 'nfe', 'acao' => 'transmitir',
            'itens' => [999999], 'status' => 'processando',
        ]);

        Queue::push(new ProcessFiscalBatch($batch->id));
        $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->assertSuccessful();

        $this->assertSame('processando', $batch->fresh()->status);
        $this->assertNull($batch->fresh()->resultados);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_lote_enfileirado_nao_transmite_quando_projeto_foi_desativado(): void
    {
        config(['queue.default' => 'database']);
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Projeto teste', 'slug' => 'projeto-teste']);
        $company = Cedente::create(['razao_social' => 'Empresa de teste']);
        $project->cedentes()->attach($company);
        $client = Cliente::create(['project_id' => $project->id, 'razao_social' => 'Cliente de teste']);
        $note = Nfe::create([
            'project_id' => $project->id, 'cedente_id' => $company->id, 'cliente_id' => $client->id, 'natureza_operacao_id' => 1,
            'ambiente' => 'homologacao', 'codigo_numerico' => '12345678', 'crt' => 1,
            'indicador_ie_destinatario' => 9, 'destino_operacao' => 1, 'cfop' => '5102',
        ]);
        $batch = FiscalBatch::create(['project_id' => $project->id, 'user_id' => $user->id, 'tipo' => 'nfe', 'acao' => 'transmitir', 'itens' => [$note->id]]);
        $this->mock(TransmitirNfeAction::class)->shouldNotReceive('execute');

        Queue::push(new ProcessFiscalBatch($batch->id));
        $project->update(['ativo' => false]);
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();

        $this->assertSame('concluido_com_erros', $batch->fresh()->status);
        $this->assertSame([['id' => $note->id, 'status' => 'erro', 'referencia' => 'ModelNotFoundException']], $batch->fresh()->resultados);
    }

    public function test_lote_parcial_interrompe_apos_falha_ambigua_e_nao_reenvia(): void
    {
        config(['queue.default' => 'database']);
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Projeto teste', 'slug' => 'projeto-teste']);
        $company = Cedente::create(['razao_social' => 'Empresa de teste']);
        $project->cedentes()->attach($company);
        $client = Cliente::create(['project_id' => $project->id, 'razao_social' => 'Cliente de teste']);
        $payload = [
            'project_id' => $project->id, 'cedente_id' => $company->id, 'cliente_id' => $client->id, 'natureza_operacao_id' => 1,
            'ambiente' => 'homologacao', 'codigo_numerico' => '12345678', 'crt' => 1,
            'indicador_ie_destinatario' => 9, 'destino_operacao' => 1, 'cfop' => '5102',
        ];
        $first = Nfe::create($payload);
        $second = Nfe::create($payload);
        $batch = FiscalBatch::create(['project_id' => $project->id, 'user_id' => $user->id, 'tipo' => 'nfe', 'acao' => 'transmitir', 'itens' => [$first->id, $second->id]]);
        $this->mock(TransmitirNfeAction::class)->shouldReceive('execute')->twice()->andReturnUsing(function (Nfe $note) use ($second) {
            if ($note->id === $second->id) {
                throw new \RuntimeException('Falha simulada');
            }

            return $note;
        });

        Queue::push(new ProcessFiscalBatch($batch->id));
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->assertSame('processando', $batch->fresh()->status);
        $this->assertSame([
            ['id' => $first->id, 'status' => 'rascunho'],
            ['id' => $second->id, 'status' => 'erro', 'referencia' => 'RuntimeException'],
        ], $batch->fresh()->resultados);

        Queue::push(new ProcessFiscalBatch($batch->id));
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->assertSame('processando', $batch->fresh()->status);
        $this->assertDatabaseCount('fiscal_guards', 1);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_lock_expirado_permite_nova_operacao(): void
    {
        $first = Cache::lock('teste-expiracao-lock', 10);
        $second = Cache::lock('teste-expiracao-lock', 10);
        $this->assertTrue($first->get());
        $this->assertFalse($second->get());

        try {
            $this->travel(11)->seconds();
            $this->assertTrue($second->get());
            $this->assertFalse($first->release());
            $this->assertFalse(Cache::lock('teste-expiracao-lock', 10)->get());
            $this->assertTrue($second->release());
        } finally {
            $this->travelBack();
        }
    }

    public function test_sincronizacao_respeita_duracao_configurada_do_lock(): void
    {
        config(['fiscal.lock_seconds' => 1200]);
        $user = User::factory()->create(['api_key_hash' => hash('sha256', 'chave-de-teste')]);
        $cedente = Cedente::create(['razao_social' => 'Empresa teste']);
        $this->mock(HabilitacaoNsuService::class)->shouldReceive('habilitada')->twice()->andReturn(true, false);
        $this->mock(SincronizarNfesRecebidasAction::class)->shouldReceive('execute')->once()->andReturnUsing(function () use ($cedente) {
            $this->travel(601)->seconds();
            $this->assertFalse(Cache::lock('fiscal-guard-cedente:'.$cedente->id, 1200)->get());

            return 0;
        });

        try {
            $this->artisan('fiscal:sincronizar-nsu')->assertSuccessful();
        } finally {
            $this->travelBack();
        }
    }
}
