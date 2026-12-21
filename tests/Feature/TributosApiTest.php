<?php

namespace Tests\Feature;

use App\Models\Cedente;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use ZipArchive;

class TributosApiTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private const TOKEN = 'https://api.receitafederal.gov.br/token';

    private const BASE = 'https://api.receitafederal.gov.br/prr-apuracao-cbs/v2';

    private const LINK = 'https://arquivos.receitafederal.gov.br/retorno?assinatura=privada';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function empresa(string $cnpj = '12345678000195'): Cedente
    {
        $empresa = Cedente::create(['razao_social' => 'Empresa Teste', 'cnpj' => $cnpj, 'endereco' => 'Rua Teste', 'endereco_numero' => '10',
            'bairro' => 'Centro', 'cidade' => 'São Paulo', 'uf' => 'SP', 'cep' => '01001000', 'regime_tributario' => 2]);
        $this->project->cedentes()->attach($empresa);

        return $empresa;
    }

    private function base(): string
    {
        $user = User::factory()->create(['api_key_hash' => hash('sha256', 'teste-tributos')]);
        $this->project = Project::create(['name' => 'Teste', 'slug' => 'teste-tributos']);
        $this->project->users()->attach($user, ['role' => 'operator']);
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'teste-tributos'])->assertOk()->json('access_token');
        $this->withToken($token);

        return '/api/v1/empresas/'.$this->empresa()->id.'/tributos';
    }

    private function configurar(string $base): void
    {
        $dados = ['client_id' => 'cliente-teste', 'client_secret' => 'segredo-teste', 'ni_consumidor' => '12345678000199'];
        $this->putJson("$base/credenciais/cbs", $dados, ['Idempotency-Key' => 'credencial-teste'])
            ->assertOk()->assertJsonPath('data.configurada', true)->assertDontSee('segredo-teste');
    }

    private function cbs(): string
    {
        return file_get_contents(base_path('tests/Fixtures/cbs-creditos.json'));
    }

    private function ibs(): string
    {
        return file_get_contents(base_path('tests/Fixtures/ibs-movimentos.json'));
    }

    /** @param array<string, mixed> $campos */
    private function importar(string $base, string $json, string $chave, array $campos = []): TestResponse
    {
        return $this->post("$base/importar", $campos + [
            'tributo' => 'cbs', 'arquivo' => UploadedFile::fake()->createWithContent('arquivo.json', $json),
        ], ['Accept' => 'application/json', 'Idempotency-Key' => $chave]);
    }

    public function test_coleta_cbs_acompanha_o_tiquete_e_baixa_sem_repassar_o_token(): void
    {
        $this->freezeTime();
        $base = $this->base();
        $this->configurar($base);
        $this->assertStringNotContainsString('segredo-teste', DB::table('tributo_credenciais')->value('credencial'));
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'token-rfb']),
            self::BASE.'/creditos/12345678' => Http::response(['tiqueteSolicitacao' => 'TQ-EXEMPLO-001', 'tEASegundos' => 60], 201),
            self::BASE.'/situacao/TQ-EXEMPLO-001' => Http::sequence()->push(['situacao' => 'EM_PROCESSAMENTO'])->push(['situacao' => 'CONCLUIDA']),
            self::BASE.'/download/TQ-EXEMPLO-001' => Http::response(['urlAssinada' => self::LINK, 'urlAssinadaExpiraEm' => now()->addHour()->toIso8601String()]),
            self::LINK => Http::response($this->cbs()),
        ]);
        $headers = ['Idempotency-Key' => 'abrir-cbs'];
        $id = $this->postJson("$base/sincronizar", [], $headers)->assertAccepted()->assertJsonPath('data.status', 'pendente')->json('data.id');
        $this->postJson("$base/sincronizar", [], $headers)->assertHeader('Idempotency-Replayed', 'true');
        $this->postJson("$base/sincronizar", [], ['Idempotency-Key' => 'repetir-coleta'])->assertConflict();
        $this->postJson("$base/coletas/$id/atualizar", [], ['Idempotency-Key' => 'consultar-cbs'])->assertOk()->assertJsonPath('data.status', 'pendente');
        $this->travel(3)->minutes();
        $this->artisan('fiscal:atualizar-apuracoes')->assertSuccessful();
        $this->getJson("$base/coletas/$id")->assertOk()->assertJsonPath('data.status', 'concluida')->assertJsonPath('data.registros', 1)
            ->assertJsonMissingPath('data.arquivo')->assertDontSee('token-rfb')->assertDontSee('privada');
        $this->assertSame($this->cbs(), Crypt::decryptString(DB::table('tributo_coletas')->value('arquivo')));
        Http::assertSent(fn (Request $r): bool => $r->url() === self::TOKEN && $r['client_secret'] === 'segredo-teste' && $r['grant_type'] === 'client_credentials');
        Http::assertSent(fn (Request $r): bool => $r->url() === self::BASE.'/creditos/12345678' && $r->hasHeader('Authorization', 'Bearer token-rfb') && $r['urlRetorno'] === '');
        Http::assertSent(fn (Request $r): bool => $r->url() === self::LINK && ! $r->hasHeader('Authorization'));
    }

    public function test_tributos_recusam_leitura_e_importacao_de_empresa_desvinculada(): void
    {
        $base = $this->base();
        $this->project->cedentes()->detach();
        $this->getJson("$base/saldos")->assertNotFound();
        $this->importar($base, $this->cbs(), 'fora-do-projeto')->assertNotFound();
        $this->assertDatabaseCount('tributo_coletas', 0);
    }

    public function test_posicoes_cbs_nao_duplicam_e_consultas_sao_isoladas(): void
    {
        $this->getJson('/api/v1/empresas/1/tributos/saldos')->assertUnauthorized();
        $base = $this->base();
        $outra = '/api/v1/empresas/'.$this->empresa('98765432000199')->id.'/tributos';
        $this->postJson("$base/sincronizar", [], ['Idempotency-Key' => 'sem-credencial'])->assertUnprocessable();
        $id = $this->importar($base, $this->cbs(), 'arquivo-base')->assertCreated()->json('data.id');
        $this->importar($outra, $this->cbs(), 'outra-raiz')->assertUnprocessable();
        $this->getJson("$outra/coletas/$id")->assertNotFound();
        $this->getJson("$outra/creditos")->assertJsonCount(0, 'data');
        $this->getJson("$base/saldos?competencia=2026-11")->assertOk()->assertJsonPath('data.tributos.cbs.saldo_credor_observado', '450.00');
        $this->getJson("$base/creditos?ambiente=producao_beta")->assertJsonCount(0, 'data');
        $this->importar($base, $this->cbs(), 'arquivo-copia')->assertCreated()->assertJsonPath('data.registros', 0);
        $atualizado = str_replace(['450.0', '2026-12-03T'], ['320.50', '2026-12-04T'], $this->cbs());
        $this->importar($base, $atualizado, 'arquivo-base')->assertConflict();
        $this->importar($base, $atualizado, 'arquivo-novo')->assertCreated();
        $this->importar($base, $this->cbs(), 'arquivo-velho')->assertCreated()->assertJsonPath('data.registros', 0);
        $this->getJson("$base/creditos")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.valores.saldoCredor', '320.50');
        $this->getJson("$base/conciliacao")->assertOk()->assertJsonPath('data.0.documento_localizado', false);
        DB::table('nfe_recebidas')->insert(['cedente_id' => 1, 'nsu' => 8, 'chave_acesso' => '35261112345678000199550010000000011000000010']);
        $this->getJson("$base/conciliacao")->assertOk()->assertJsonPath('data.0.documento_localizado', true);
        Http::assertNothingSent();
    }

    public function test_ibs_reconstroi_movimentos_sem_somar_duplicatas_ou_misturar_cbs(): void
    {
        $base = $this->base();
        $campos = ['tributo' => 'ibs', 'partes' => 1];
        $this->importar($base, $this->ibs(), 'movimentos-ibs', $campos)->assertCreated()->assertJsonPath('data.registros', 3);
        $this->importar($base, $this->ibs(), 'movimentos-repetidos', $campos)->assertCreated()->assertJsonPath('data.registros', 0);
        $this->importar($base, $this->ibs(), 'movimentos-incompletos', ['partes' => 2] + $campos)->assertUnprocessable();
        $this->getJson("$base/saldos?competencia=2026-12")->assertOk()
            ->assertJsonPath('data.tributos.ibs.saldo_credor_observado', '450.00')
            ->assertJsonPath('data.tributos.ibs.totais.movimentos.aApropriar', '250.00')
            ->assertJsonPath('data.tributos.cbs.saldo_credor_observado', null)
            ->assertJsonPath('data.tributos.ibs.saldo_liberado_para_uso', null);
    }

    public function test_cbs_rejeita_arquivos_invalidos_e_preserva_centavos_sem_apagar_janelas_anteriores(): void
    {
        $base = $this->base();
        $valido = str_replace('450.0', '9007199254740991.13', $this->cbs());
        $this->importar($base, $valido, 'credito-decimal')->assertCreated();
        $this->importar($base, str_replace('450.0', '450.001', $this->cbs()), 'credito-escala')->assertUnprocessable();
        $this->importar($base, str_replace('saldoCredor', 'outroSaldo', $this->cbs()), 'credito-campo')->assertUnprocessable();
        $this->importar($base, str_replace('0991.13', '0991.14', $valido), 'credito-conflito')->assertUnprocessable();
        $vazio = json_decode($this->cbs(), true);
        $vazio['apuracao'] = [];
        $this->importar($base, json_encode($vazio), 'credito-vazio')->assertCreated()->assertJsonPath('data.registros', 0);
        $this->getJson("$base/saldos?tributo=cbs")->assertOk()
            ->assertJsonPath('data.tributos.cbs.saldo_credor_observado', '9007199254740991.13')
            ->assertJsonMissingPath('data.tributos.ibs');
        $this->assertDatabaseCount('tributo_coletas', 2);
    }

    public function test_ibs_importa_zip_fatiado_atomicamente_e_impede_conflito_de_lancamento(): void
    {
        $base = $this->base();
        $primeira = json_decode($this->ibs(), true);
        $segunda = $primeira;
        $segunda['header']['nomearquivo'] = 'ibs-002.json';
        $segunda['header']['operacoes'][0]['extrato_cc']['lista'] = [array_pop($primeira['header']['operacoes'][0]['extrato_cc']['lista'])];
        $arquivo = UploadedFile::fake()->create('partes.zip');
        $zip = new ZipArchive;
        $zip->open($arquivo->getRealPath(), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('segunda.json', json_encode($segunda));
        $zip->addFromString('primeira.json', json_encode($primeira));
        $zip->close();
        $dados = ['tributo' => 'ibs', 'partes' => '2', 'arquivo' => $arquivo];
        $this->post("$base/importar", $dados, ['Accept' => 'application/json', 'Idempotency-Key' => 'envio-zip'])->assertCreated()->assertJsonPath('data.registros', 3);
        $invalido = json_decode($this->ibs(), true);
        $invalido['header']['operacoes'][0]['extrato_cc']['lista'][0]['ID'] = 4;
        $invalido['header']['operacoes'][0]['extrato_cc']['lista'][1]['CREDITO_NAO_UTILIZADO'] = 800;
        $this->importar($base, json_encode($invalido), 'conflito-ibs', ['tributo' => 'ibs', 'partes' => 1])->assertUnprocessable();
        $this->getJson("$base/movimentos")->assertJsonCount(3, 'data');
        $this->assertDatabaseCount('tributo_coletas', 1);
    }

    public function test_darf_recolhimentos_e_debitos_sao_consultados_separadamente(): void
    {
        $base = $this->base();
        $dados = json_decode($this->cbs(), true);
        $debito = $dados['apuracao'][0]['creditos'][0];
        $debito['cbs'] = ['apurado' => 250, 'extinto' => 50, 'saldoDevedor' => 200];
        $dados['apuracao'] = [['pa' => '11/2026', 'debitos' => [$debito]]];
        $this->importar($base, json_encode($dados), 'debito-001', ['recurso' => 'debitos'])->assertCreated();
        $item = ['sequencial' => 1, 'pa' => '11/2026', 'vencimento' => '2026-12-20', 'principal' => 50, 'juros' => 0, 'multa' => 0, 'total' => 50];
        $darf = ['tipo' => 1, 'numeroDARF' => '20261201000000001', 'niAdquirente' => '98765432000199', 'composicao' => [$item + ['niContribuinte' => '12345678000195']]];
        $dados['apuracao'] = [['dataArrecadacao' => '2026-12-01', 'pagamentos' => [$darf]]];
        $this->importar($base, json_encode($dados), 'pagamento-001', ['recurso' => 'pagamentos'])->assertCreated();
        unset($darf['niAdquirente']);
        $darf['composicao'] = [$item + ['niFornecedor' => '98765432000199']];
        $dados['apuracao'][0]['pagamentos'] = [$darf];
        $this->importar($base, json_encode($dados), 'recolhimento-001', ['recurso' => 'recolhimentos'])->assertCreated();
        $this->getJson("$base/pagamentos")->assertOk()->assertJsonPath('data.0.detalhes.darf', '20261201000000001');
        $this->getJson("$base/recolhimentos")->assertOk()->assertJsonPath('data.0.detalhes.fornecedor', '98765432000199');
        $this->getJson("$base/debitos")->assertOk()->assertJsonPath('data.0.valores.saldoDevedor', '200.00');
        $this->getJson("$base/saldos?competencia=2026-11")->assertJsonPath('data.tributos.cbs.totais.pagamentos.total', '50.00');
    }

    public function test_recusa_url_externa_e_retorno_com_tiquete_incorreto_sem_vazar_segredos(): void
    {
        $base = $this->base();
        $this->configurar($base);
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'segredo-token']),
            self::BASE.'/creditos/12345678' => Http::response(['tiqueteSolicitacao' => 'OUTRO'], 201),
            self::BASE.'/situacao/OUTRO' => Http::response(['situacao' => 'CONCLUIDA']),
            self::BASE.'/download/OUTRO' => Http::sequence()
                ->push(['urlAssinada' => 'https://nao-autorizado.example/arquivo?secret=privado'])
                ->push(['urlAssinada' => self::LINK]),
            self::LINK => Http::response($this->cbs()),
        ]);
        $id = $this->postJson("$base/sincronizar", [], ['Idempotency-Key' => 'abrir-invalido'])->assertAccepted()->json('data.id');
        $this->postJson("$base/coletas/$id/atualizar", [], ['Idempotency-Key' => 'atualizar-host'])
            ->assertJsonPath('data.status', 'falha_download')->assertSee('CBS_HOSTS_DOWNLOAD')->assertDontSee('privado');
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'nao-autorizado'));
        $this->postJson("$base/coletas/$id/atualizar", [], ['Idempotency-Key' => 'atualizar-tiquete'])
            ->assertJsonPath('data.status', 'falha_download')->assertDontSee('segredo-token');
        $this->assertDatabaseCount('tributo_registros', 0);
    }

    public function test_limite_de_aberturas_por_credencial_e_recurso(): void
    {
        $this->freezeTime();
        $base = $this->base();
        $this->configurar($base);
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'rfb']),
            self::BASE.'/creditos/12345678' => Http::response(['tiqueteSolicitacao' => 'ABC'], 201),
            self::BASE.'/situacao/ABC' => Http::response(['situacao' => 'EXPIRADA']),
            self::BASE.'/debitos/12345678' => Http::response(['tiqueteSolicitacao' => 'DEF'], 201),
        ]);
        foreach (range(1, 4) as $i) {
            $id = $this->postJson("$base/sincronizar", [], ['Idempotency-Key' => "cota-abrir-$i"])->assertAccepted()->json('data.id');
            $this->postJson("$base/coletas/$id/atualizar", [], ['Idempotency-Key' => "cota-atualizar-$i"])->assertJsonPath('data.status', 'expirada');
        }
        $this->postJson("$base/sincronizar", [], ['Idempotency-Key' => 'cota-abrir-5'])->assertTooManyRequests();
        $this->getJson("$base/status")->assertOk()->assertJsonPath('data.aberturas_restantes.creditos', 0)
            ->assertJsonPath('data.aberturas_restantes.debitos', 4)->assertDontSee('segredo-teste');
        $this->getJson("$base/status?ambiente=producao_beta")->assertJsonPath('data.configurada', false);
        $this->postJson("$base/sincronizar", ['recurso' => 'debitos'], ['Idempotency-Key' => 'cota-debitos'])->assertAccepted();
    }
}
