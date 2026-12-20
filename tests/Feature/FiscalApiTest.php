<?php

namespace Tests\Feature;

use App\Enums\Fiscal\AmbienteNfe;
use App\Http\Controllers\CatalogController;
use App\Jobs\GerarDanfsePdfJob;
use App\Jobs\ProcessFiscalBatch;
use App\Models\Cedente;
use App\Models\Cliente;
use App\Models\Fiscal;
use App\Models\Municipio;
use App\Models\Nfe;
use App\Models\NfeConfiguracao;
use App\Models\NfeNaturezaOperacao;
use App\Models\Nfse;
use App\Models\Produto;
use App\Models\Project;
use App\Models\User;
use App\NotaFiscal\Actions\PrepararNfeAction;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\DTO\RespostaDistribuicaoDfe;
use App\NotaFiscal\DTO\RespostaSefaz;
use App\NotaFiscal\Gateways\SpedNfeGateway;
use App\NotaFiscal\Support\CodigoTributarioIcms;
use App\NotaNacional\Support\AmbienteNfse;
use App\Services\Fiscal\SequenciaNfeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FiscalApiTest extends TestCase
{
    use RefreshDatabase;

    private ?Project $project = null;

    private ?int $naturezaId = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('local');
    }

    private function login(): User
    {
        $key = 'test-user-key';
        $u = User::factory()->create(['api_key_hash' => hash('sha256', $key)]);
        $this->project = Project::create(['name' => 'Projeto de teste', 'slug' => 'projeto-teste']);
        $this->project->users()->attach($u, ['role' => 'operator']);
        $template = NfeNaturezaOperacao::whereNull('project_id')->first();
        if ($template) {
            $copy = $template->replicate(['project_id']);
            $copy->project_id = $this->project->id;
            $copy->save();
            $this->naturezaId = $copy->id;
        }
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => $key])->assertOk()->json('access_token');
        $this->withToken($token);

        return $u;
    }

    private function loginInstallationAdmin(): User
    {
        $key = 'test-installation-admin';
        $user = User::factory()->create(['email' => 'installation@localhost', 'api_key_hash' => hash('sha256', $key)]);
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => $key])->assertOk()->json('access_token');
        $this->withToken($token);

        return $user;
    }

    private function company(): Cedente
    {
        Municipio::create(['codigo_ibge' => '3550308', 'nome' => 'São Paulo', 'uf' => 'SP']);
        $c = Cedente::create(['razao_social' => 'Empresa Teste', 'cnpj' => '12345678000195', 'ie' => '110042490114', 'im' => '1234', 'endereco' => 'Rua Teste', 'endereco_numero' => '10', 'bairro' => 'Centro', 'cidade' => 'São Paulo', 'uf' => 'SP', 'cep' => '01001000', 'regime_tributario' => 1, 'nfe_nsu_habilitado' => true, 'nsu_habilitado' => true]);
        $this->project?->cedentes()->attach($c);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'TESTE'], $key);
        $cert = openssl_csr_sign($csr, null, $key, 30);
        openssl_pkcs12_export($cert, $pfx, $key, 'secret');
        Storage::disk('local')->put('cert.pfx', $pfx);
        Fiscal::create(['cedente_id' => $c->id, 'certificado_path' => 'cert.pfx', 'certificado_senha' => 'secret', 'codigo_municipio_ibge' => '3550308', 'ambiente_nfse' => 'homologacao', 'opSimpNac' => '3', 'regEspTrib' => '0']);
        NfeConfiguracao::create(['cedente_id' => $c->id, 'nfe_habilitada' => true, 'ambiente_nfe' => 'homologacao', 'crt' => 1, 'serie' => 1]);

        return $c;
    }

    private function nfsePayload(Cedente $c): array
    {
        return ['empresa_id' => $c->id, 'serie_dps' => 1, 'competencia' => '2026-11-01', 'tomador' => ['documento' => '12345678901', 'nome' => 'Cliente Teste', 'logradouro' => 'Rua Teste', 'numero' => '10', 'bairro' => 'Centro', 'codigo_municipio' => '3550308', 'cep' => '01001000'], 'servico' => ['descricao' => 'Serviço de teste', 'codigo_tributacao_nacional' => '010701', 'codigo_tributacao_municipal' => null, 'codigo_nbs' => '115061000', 'codigo_municipio_prestacao' => '3550308'], 'valor_servico' => 100, 'iss_retido' => false];
    }

    public function test_authentication_issue_expiration_and_revocation(): void
    {
        $u = User::factory()->create();
        $u->forceFill(['api_key_hash' => hash('sha256', 'test-key')])->save();
        $project = Project::create(['name' => 'Projeto Autenticação', 'slug' => 'projeto-auth']);
        $project->users()->attach($u, ['role' => 'reader']);
        $this->getJson('/api/v1/nfes')->assertUnauthorized();
        $this->postJson('/api/v1/auth/token', ['api_key' => 'wrong'])->assertUnauthorized();
        $t = $this->postJson('/api/v1/auth/token', ['api_key' => 'test-key'])->assertOk()->json('access_token');
        $this->withToken($t)->getJson('/api/v1/nfes')->assertOk();
        $this->withToken($t)->deleteJson('/api/v1/auth/token')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_installation_is_idempotent_and_rotation_revokes_tokens(): void
    {
        $environmentPath = app()->environmentPath();
        Storage::disk('local')->put('.env', '');
        app()->useEnvironmentPath(Storage::disk('local')->path(''));

        try {
            $this->artisan('fiscal:install')->assertSuccessful();
            $u = User::first();
            $hash = $u->api_key_hash;
            $u->createToken('test');
            $this->artisan('fiscal:install')->assertSuccessful();
            $this->assertSame($hash, $u->fresh()->api_key_hash);
            $this->artisan('fiscal:install', ['--rotate-key' => true])->assertSuccessful();
            $this->assertNotSame($hash, $u->fresh()->api_key_hash);
            $this->assertDatabaseCount('personal_access_tokens', 0);
        } finally {
            app()->useEnvironmentPath($environmentPath);
        }
    }

    public function test_idempotency_replays_and_rejects_different_payload(): void
    {
        $this->loginInstallationAdmin();
        $d = ['codigo_ibge' => '3550308', 'nome' => 'São Paulo', 'uf' => 'SP'];
        $this->postJson('/api/v1/catalogos/municipios', $d)->assertUnprocessable();
        $headers = ['Idempotency-Key' => 'municipio-001'];
        $this->postJson('/api/v1/catalogos/municipios', $d, $headers)->assertCreated();
        $this->postJson('/api/v1/catalogos/municipios', $d, $headers)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        $this->postJson('/api/v1/catalogos/municipios', array_merge($d, ['nome' => 'outro']), $headers)->assertConflict();
        $this->assertDatabaseCount('municipios', 1);
    }

    public function test_operacao_com_falha_ambigua_nao_e_executada_novamente(): void
    {
        $this->loginInstallationAdmin();
        $this->mock(CatalogController::class)->shouldReceive('save')->once()->andThrow(new \RuntimeException('Falha simulada'));
        $headers = ['Idempotency-Key' => 'falha-ambigua-001'];
        $body = ['codigo_ibge' => '3550308', 'nome' => 'São Paulo', 'uf' => 'SP'];

        $this->postJson('/api/v1/catalogos/municipios', $body, $headers)->assertStatus(500);
        $this->postJson('/api/v1/catalogos/municipios', $body, $headers)->assertConflict();
        $this->postJson('/api/v1/catalogos/municipios', $body, ['Idempotency-Key' => 'outra-operacao-001'])->assertConflict();
        $this->getJson('/api/v1/nfes')->assertForbidden();
        $this->assertDatabaseHas('api_operations', ['key' => 'falha-ambigua-001', 'state' => 'processing']);
        $this->assertDatabaseCount('fiscal_guards', 1);
    }

    public function test_excecao_renderizada_como_422_permanece_pendente(): void
    {
        $this->loginInstallationAdmin();
        $this->mock(CatalogController::class)->shouldReceive('save')->once()->andThrow(new \InvalidArgumentException('Falha simulada'));
        $headers = ['Idempotency-Key' => 'excecao-ambigua-422'];
        $body = ['codigo_ibge' => '3550308', 'nome' => 'São Paulo', 'uf' => 'SP'];

        $this->postJson('/api/v1/catalogos/municipios', $body, $headers)->assertUnprocessable();
        $this->assertDatabaseHas('api_operations', ['key' => 'excecao-ambigua-422', 'state' => 'processing']);
        $this->assertDatabaseCount('fiscal_guards', 1);
        $this->postJson('/api/v1/catalogos/municipios', $body, $headers)->assertConflict();
    }

    public function test_nfse_preparation_signs_and_preserves_new_layout(): void
    {
        $this->login();
        $c = $this->company();
        $d = $this->nfsePayload($c);
        $id = $this->postJson('/api/v1/nfses', $d, ['Idempotency-Key' => 'prepare-nfse-001'])->assertCreated()->json('data.id');
        $n = Nfse::findOrFail($id);
        $this->assertStringContainsString('<indDest>0</indDest>', $n->xml_assinado);
        $this->assertStringContainsString('Signature', $n->xml_assinado);
        $this->getJson('/api/v1/nfses/'.$id)->assertJsonMissingPath('data.xml_assinado');
        $this->get('/api/v1/nfses/'.$id.'/xml?tipo=assinado')->assertOk()->assertHeader('Content-Type', 'application/xml');
        $c->fiscal->update(['ambiente_nfse' => 'producao']);
        $this->assertSame('homologacao', AmbienteNfse::paraNota($n, $c->fresh()));
    }

    public function test_nfse_transmission_rejection_is_persisted_and_not_retransmitted(): void
    {
        $this->login();
        $c = $this->company();
        $id = $this->postJson('/api/v1/nfses', $this->nfsePayload($c), ['Idempotency-Key' => 'prepare-nfse-002'])->assertCreated()->json('data.id');
        Http::fake(['*' => Http::response(['erros' => [['Codigo' => 'E1234', 'Descricao' => 'Rejeição de teste']]], 400)]);
        $this->postJson('/api/v1/nfses/'.$id.'/transmitir', [], ['Idempotency-Key' => 'transmit-nfse-002'])->assertUnprocessable();
        $this->assertSame('rejeitada', Nfse::find($id)->status);
        $this->postJson('/api/v1/nfses/'.$id.'/transmitir', [], ['Idempotency-Key' => 'transmit-nfse-002'])->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_nfse_pdf_uses_local_data_without_network(): void
    {
        $this->login();
        $c = $this->company();
        $id = $this->postJson('/api/v1/nfses', $this->nfsePayload($c), ['Idempotency-Key' => 'prepare-nfse-003'])->assertCreated()->json('data.id');
        Nfse::find($id)->update(['status' => 'autorizada', 'chave_acesso' => str_repeat('1', 50), 'numero_nfse' => '1']);
        $r = $this->get('/api/v1/nfses/'.$id.'/danfse')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $r->getContent());
        Http::assertNothingSent();
    }

    public function test_nfe_draft_and_transmission_with_fake_gateway(): void
    {
        $this->login();
        $c = $this->company();
        $cli = Cliente::create(['project_id' => $this->project->id, 'razao_social' => 'Cliente', 'cpf' => '12345678901', 'logradouro' => 'Rua Teste', 'numero' => '1', 'bairro' => 'Centro', 'cidade' => 'São Paulo', 'uf' => 'SP', 'cep' => '01001000', 'codigo_municipio' => '3550308']);
        $p = Produto::create(['project_id' => $this->project->id, 'nome' => 'Produto', 'codigo_interno' => 'P1', 'ncm' => '84713012', 'unidade' => 'UN', 'origem' => 0]);
        $payload = ['empresa_id' => $c->id, 'cliente_id' => $cli->id, 'natureza_operacao_id' => $this->naturezaId, 'itens' => [['produto_id' => $p->id, 'quantidade' => 1, 'valor_unitario' => 100]], 'forma_pagamento' => '17'];
        $id = $this->postJson('/api/v1/nfes', $payload, ['Idempotency-Key' => 'prepare-nfe-001'])->assertCreated()->json('data.id');
        $n = Nfe::findOrFail($id);
        $this->assertNull($n->numero);
        $this->assertSame('100.00', $n->valor_total);
        $n->update(['numero' => 1]);
        $xml = app(PrepararNfeAction::class)->execute($n->fresh());
        $this->assertStringContainsString('<tpAmb>2</tpAmb>', $xml);
        $signed = app(SpedNfeGateway::class)->assinar($c, $xml);
        $this->assertStringContainsString('Signature', $signed);
        $g = \Mockery::mock(NfeGatewayContract::class);
        $g->shouldReceive('assinar')->once()->andReturnUsing(fn ($c, $x) => $x);
        $g->shouldReceive('transmitir')->once()->andReturn(new RespostaSefaz(codigo: '100', motivo: 'Autorizada', chave: str_repeat('1', 44), protocolo: '123', xmlProtocolado: $xml));
        $this->app->instance(NfeGatewayContract::class, $g);
        $this->postJson('/api/v1/nfes/'.$id.'/transmitir', [], ['Idempotency-Key' => 'transmit-nfe-001'])->assertOk()->assertJsonPath('data.status', 'autorizada');
        $this->get('/api/v1/nfes/'.$id.'/xml')->assertOk();
    }

    public function test_nfe_nsu_cooldown_is_respected(): void
    {
        $this->login();
        $c = $this->company();
        $g = \Mockery::mock(NfeGatewayContract::class);
        $g->shouldReceive('distribuirDfe')->once()->andReturn(new RespostaDistribuicaoDfe('137', 'Sem documentos', 0, 0, []));
        $this->app->instance(NfeGatewayContract::class, $g);
        $this->postJson('/api/v1/empresas/'.$c->id.'/nsu/nfe/sincronizar', [], ['Idempotency-Key' => 'nsu-nfe-cycle-1'])->assertOk();
        $this->postJson('/api/v1/empresas/'.$c->id.'/nsu/nfe/sincronizar', [], ['Idempotency-Key' => 'nsu-nfe-cycle-2'])->assertOk();
    }

    public function test_numeracao_cannot_go_back(): void
    {
        $this->login();
        $c = $this->company();
        $s = app(SequenciaNfeService::class);
        $a = AmbienteNfe::Homologacao;
        $s->definirUltimaNotaEmitida($c->id, 1, $a, 99);
        $this->assertSame(100, $s->proximoNumero($c->id, 1, $a));
        $this->expectException(\InvalidArgumentException::class);
        $s->definirUltimaNotaEmitida($c->id, 1, $a, 1);
    }

    public function test_nfse_authorization_and_historic_environment(): void
    {
        $this->login();
        $c = $this->company();
        $id = $this->postJson('/api/v1/nfses', $this->nfsePayload($c), ['Idempotency-Key' => 'prepare-nfse-auth'])->assertCreated()->json('data.id');
        $c->fiscal->update(['ambiente_nfse' => 'producao']);
        Http::fake(['*' => Http::response(['chaveAcesso' => str_repeat('1', 50), 'nfseXmlGZipB64' => base64_encode(gzencode('<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.str_repeat('1', 50).'"><nNFSe>123</nNFSe></infNFSe></NFSe>'))], 201)]);
        $this->postJson('/api/v1/nfses/'.$id.'/transmitir', [], ['Idempotency-Key' => 'transmit-nfse-auth'])->assertOk()->assertJsonPath('data.status', 'autorizada');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'producaorestrita'));
        Queue::assertPushed(GerarDanfsePdfJob::class);
    }

    public function test_nfse_nsu_archive_and_cooldown(): void
    {
        $this->login();
        $c = $this->company();
        Http::fake(['*' => Http::response(['StatusProcessamento' => 'NENHUM_DOCUMENTO_LOCALIZADO'], 200)]);
        $url = '/api/v1/empresas/'.$c->id.'/nsu/nfse/sincronizar';
        $this->postJson($url, [], ['Idempotency-Key' => 'nsu-nfse-cycle-1'])->assertOk();
        $this->postJson($url, [], ['Idempotency-Key' => 'nsu-nfse-cycle-2'])->assertOk();
        Http::assertSentCount(1);
    }

    public function test_nsu_keeps_invalid_envelope_and_does_not_advance_cursor(): void
    {
        $this->login();
        $c = $this->company();
        Http::fake(['*' => Http::response(['StatusProcessamento' => 'DOCUMENTOS_LOCALIZADOS', 'LoteDFe' => [['NSU' => 7, 'TipoDocumento' => 'NFSE', 'ArquivoXml' => 'invalid']]], 200)]);
        $this->postJson('/api/v1/empresas/'.$c->id.'/nsu/nfse/sincronizar', [], ['Idempotency-Key' => 'nsu-bad-envelope'])->assertUnprocessable();
        $this->assertDatabaseHas('nsu_sincronizacoes', ['cedente_id' => $c->id, 'ultimo_nsu' => 0]);
        $this->assertDatabaseCount('dfe_inbox', 1);
        $this->get('/api/v1/dfe/1/conteudo')->assertOk()->assertJsonPath('NSU', 7);
    }

    public function test_expired_bearer_is_rejected(): void
    {
        $u = User::factory()->create();
        $token = $u->createToken('expired', ['*'], now()->subMinute());
        $this->withToken($token->plainTextToken)->getJson('/api/v1/nfes')->assertUnauthorized();
    }

    public function test_certificate_password_is_encrypted_and_hidden(): void
    {
        $this->login();
        $c = $this->company();
        $raw = DB::table('fiscals')->first()->certificado_senha;
        $this->assertNotSame('secret', $raw);
        $this->assertSame('secret', $c->fiscal->certificado_senha);
        $this->getJson('/api/v1/empresas/'.$c->id.'/fiscal')->assertOk()->assertJsonMissingPath('data.certificado_senha')->assertJsonMissingPath('data.certificado_path');
    }

    public function test_pdf_batch_and_zip_download(): void
    {
        $u = $this->login();
        $c = $this->company();
        $id = $this->postJson('/api/v1/nfses', $this->nfsePayload($c), ['Idempotency-Key' => 'prepare-nfse-batch'])->assertCreated()->json('data.id');
        Nfse::find($id)->update(['status' => 'autorizada', 'chave_acesso' => str_repeat('1', 50), 'numero_nfse' => '1']);
        $batch = $this->postJson('/api/v1/lotes', ['tipo' => 'nfse', 'acao' => 'pdf', 'itens' => [$id]], ['Idempotency-Key' => 'batch-pdf-nfse-1'])->assertAccepted()->json('data.id');
        (new ProcessFiscalBatch($batch))->handle();
        $this->getJson('/api/v1/lotes/'.$batch)->assertOk()->assertJsonPath('data.status', 'concluido');
        $this->get('/api/v1/lotes/'.$batch.'/arquivo')->assertOk();
        Http::assertNothingSent();
    }

    public function test_icms_normal_requires_explicit_rate(): void
    {
        $this->login();
        $c = $this->company();
        $c->configuracaoNfe->update(['crt' => 3]);
        $cli = Cliente::create(['project_id' => $this->project->id, 'razao_social' => 'Cliente', 'cpf' => '12345678901', 'logradouro' => 'Rua Teste', 'numero' => '1', 'bairro' => 'Centro', 'cidade' => 'São Paulo', 'uf' => 'SP', 'cep' => '01001000', 'codigo_municipio' => '3550308']);
        $p = Produto::create(['project_id' => $this->project->id, 'nome' => 'Produto', 'codigo_interno' => 'P1', 'ncm' => '84713012', 'unidade' => 'UN', 'origem' => 0]);
        $this->postJson('/api/v1/nfes', ['empresa_id' => $c->id, 'cliente_id' => $cli->id, 'natureza_operacao_id' => $this->naturezaId, 'itens' => [['produto_id' => $p->id, 'quantidade' => 1, 'valor_unitario' => 100]], 'forma_pagamento' => '17'], ['Idempotency-Key' => 'nfe-missing-icms'])->assertUnprocessable();
        $this->assertDatabaseCount('nfes', 0);
    }

    public function test_nfse_reprepare_keeps_number_and_can_reconcile_after_timeout(): void
    {
        $this->login();
        $c = $this->company();
        $d = $this->nfsePayload($c);
        $id = $this->postJson('/api/v1/nfses', $d, ['Idempotency-Key' => 'prep-reconcile-1'])->assertCreated()->json('data.id');
        $old = Nfse::find($id)->numero_dps;
        Nfse::find($id)->update(['status' => 'rejeitada']);
        $d['servico']['descricao'] = 'Descrição corrigida';
        $this->putJson('/api/v1/nfses/'.$id, $d, ['Idempotency-Key' => 'reprep-reconcile-1'])->assertOk();
        $this->assertEquals($old, Nfse::find($id)->numero_dps);
        $this->assertDatabaseCount('nfses', 1);
        Nfse::find($id)->update(['status' => 'processando']);
        $key = str_repeat('1', 50);
        $xml = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$key.'"><nNFSe>123</nNFSe></infNFSe></NFSe>';
        Http::fake(['*/dps/*' => Http::response(['chaveAcesso' => $key]), '*/nfse/*' => Http::response(['nfseXmlGZipB64' => base64_encode(gzencode($xml))])]);
        $this->postJson('/api/v1/nfses/'.$id.'/consultar', [], ['Idempotency-Key' => 'recover-nfse-1'])->assertOk()->assertJsonPath('data.status', 'autorizada')->assertJsonPath('data.chave_acesso', $key);
    }

    public function test_substitution_does_not_change_original_before_authorization(): void
    {
        $this->login();
        $c = $this->company();
        $d = $this->nfsePayload($c);
        $id = $this->postJson('/api/v1/nfses', $d, ['Idempotency-Key' => 'prep-original-1'])->assertCreated()->json('data.id');
        Nfse::find($id)->update(['status' => 'autorizada', 'chave_acesso' => str_repeat('1', 50)]);
        $d['substituicao'] = ['codigo_motivo' => '99', 'motivo' => 'Substituição solicitada por erro cadastral'];
        $new = $this->postJson('/api/v1/nfses/'.$id.'/substituir', $d, ['Idempotency-Key' => 'prep-substitute-1'])->assertCreated()->json('data.id');
        $this->assertSame('autorizada', Nfse::find($id)->status);
        $this->assertStringContainsString('<subst>', Nfse::find($new)->xml_assinado);
    }

    public function test_catalog_product_tax_override_is_used(): void
    {
        $this->login();
        $this->postJson('/api/v1/catalogos/produtos', ['nome' => 'Item', 'codigo_interno' => 'P1', 'ncm' => '84713012', 'unidade' => 'UN', 'origem' => 0, 'cst_csosn' => '400'], ['Idempotency-Key' => 'product-override-1'])->assertCreated();
        $p = Produto::first();
        $this->assertSame('400', CodigoTributarioIcms::doProduto($p, NfeNaturezaOperacao::first(), false));
    }
}
