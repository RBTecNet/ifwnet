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
use App\Models\NfseRecebida;
use App\Models\Produto;
use App\Models\Project;
use App\Models\User;
use App\NotaFiscal\Actions\PrepararNfeAction;
use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\DTO\RespostaDistribuicaoDfe;
use App\NotaFiscal\DTO\RespostaSefaz;
use App\NotaFiscal\Gateways\SpedNfeGateway;
use App\NotaFiscal\Support\CodigoTributarioIcms;
use App\NotaNacional\Actions\ObterPdfNfseAction;
use App\NotaNacional\Support\AmbienteNfse;
use App\NotaNacional\Support\NfseRecebidaXmlParser;
use App\Services\Fiscal\SequenciaNfeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->app['auth']->forgetGuards();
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
        Fiscal::create(['cedente_id' => $c->id, 'certificado_path' => 'cert.pfx', 'certificado_senha' => 'secret', 'codigo_municipio_ibge' => '3550308', 'ambiente_nfse' => 'homologacao', 'opSimpNac' => '3', 'regApTribSN' => '1', 'regEspTrib' => '0']);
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

    /** @return array<string, array{string, string}> */
    public static function versoesNfse(): array
    {
        return [
            'NT004 e NT007' => ['1.01', 'https://sefin.nfse.gov.br/SefinNacional'],
            'NT009' => ['1.02', 'https://sefin.nfse.gov.br/v2'],
        ];
    }

    #[DataProvider('versoesNfse')]
    public function test_nfse_version_is_preserved_through_repreparation_transmission_and_cancellation(string $versao, string $base): void
    {
        $this->login();
        $empresa = $this->company();
        $empresa->fiscal->update(['ambiente_nfse' => 'producao']);
        $dados = $this->nfsePayload($empresa);
        $dados['ibs_cbs'] = ['classificacao_tributaria' => '000001', 'situacao_tributaria' => '000', 'indicador_operacao' => '100301'];
        $dados['destinatario'] = ['documento' => '12345678000195', 'nome' => 'Destino & Cia'] + $dados['tomador'];
        $id = $this->postJson('/api/v1/nfses/'.$versao, $dados, ['Idempotency-Key' => 'dps-versao-001'])
            ->assertCreated()->assertJsonPath('data.versao_schema', $versao)->json('data.id');
        $this->putJson("/api/v1/nfses/$id", $dados, ['Idempotency-Key' => 'dps-atualiza-001'])
            ->assertOk()->assertJsonPath('data.versao_schema', $versao);
        $nota = Nfse::findOrFail($id);
        $xml = new \DOMDocument;
        $xml->loadXML($nota->xml_assinado);
        $this->assertSame($versao, $xml->documentElement->getAttribute('versao'));
        $this->assertTrue($xml->schemaValidate(resource_path("nfse/$versao/DPS_v$versao.xsd")));
        $this->assertSame($versao === '1.02' ? 'infDPS' : 'IBSCBS', $xml->getElementsByTagName('dest')->item(0)->parentNode->localName);
        $this->assertSame($versao === '1.02' ? 'trib' : 'gIBSCBS', $xml->getElementsByTagName('CST')->item(0)->parentNode->localName);
        $this->assertStringNotContainsString('<cTribMun', $nota->xml_assinado);

        $chave = str_repeat('1', 45).($versao === '1.02' ? 'A9BZ1' : '12345');
        $autorizada = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$chave.'"><nNFSe>123</nNFSe></infNFSe></NFSe>';
        Http::fake([
            "$base/nfse" => Http::response(['chaveAcesso' => $chave, 'nfseXmlGZipB64' => base64_encode(gzencode($autorizada))], 201),
            "$base/nfse/$chave/eventos" => Http::response(['eventoXmlGZipB64' => base64_encode(gzencode('<evento/>'))]),
        ]);
        $this->postJson("/api/v1/nfses/$id/transmitir", [], ['Idempotency-Key' => 'dps-envio-001'])->assertOk()->assertJsonPath('data.status', 'autorizada');
        $this->postJson("/api/v1/nfses/$id/cancelar", ['codigo_motivo' => '1', 'motivo' => 'Erro na descrição & valores da nota.'], ['Idempotency-Key' => 'dps-cancela-001'])->assertOk();
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === "$base/nfse/$chave/eventos"
            && str_contains(gzdecode(base64_decode($request['pedidoRegistroEventoXmlGZipB64'])), 'versao="'.$versao.'"'));
    }

    public function test_nt009_requires_applicable_regime_and_non_optant_tax_totals(): void
    {
        $this->login();
        $empresa = $this->company();
        $dados = $this->nfsePayload($empresa);
        $url = '/api/v1/nfses/1.02';
        $empresa->fiscal->update(['regApTribSN' => null]);
        $this->postJson($url, $dados, ['Idempotency-Key' => 'sem-apuracao-001'])->assertUnprocessable()->assertJsonValidationErrors('regApTribSN');

        $empresa->fiscal->update(['opSimpNac' => '1']);
        $this->postJson($url, $dados, ['Idempotency-Key' => 'sem-totais-001'])->assertUnprocessable()->assertJsonValidationErrors('tributos_aproximados');
        $dados['tributos_aproximados'] = ['pTotTrib' => ['pTotTribMun' => '2.00', 'pTotTribEst' => '0.00', 'pTotTribFed' => '9.25']];
        $dados['ajuste_base_calculo'] = ['vAjusteBCISSQN' => '10.00'];
        $id = $this->postJson($url, $dados, ['Idempotency-Key' => 'com-totais-001'])->assertCreated()->json('data.id');
        $xml = Nfse::findOrFail($id)->xml_assinado;
        $this->assertStringContainsString('<pTotTrib><pTotTribFed>9.25</pTotTribFed>', $xml);
        $this->assertStringContainsString('<vAjusteBC><vAjusteBCISSQN>10.00</vAjusteBCISSQN></vAjusteBC>', $xml);
    }

    public function test_nt009_rejects_inconsistent_classification_and_omits_non_taxable_group(): void
    {
        $this->login();
        $dados = $this->nfsePayload($this->company());
        unset($dados['servico']['codigo_tributacao_municipal']);
        $dados['ibs_cbs'] = ['classificacao_tributaria' => '410001', 'situacao_tributaria' => '000'];
        $url = '/api/v1/nfses/1.02';
        $this->postJson($url, $dados, ['Idempotency-Key' => 'dps-cst-001'])->assertUnprocessable()->assertJsonValidationErrors('ibs_cbs.classificacao_tributaria');
        $dados['ibs_cbs']['situacao_tributaria'] = '410';
        $id = $this->postJson($url, $dados, ['Idempotency-Key' => 'dps-cst-002'])->assertCreated()->json('data.id');

        $nota = Nfse::findOrFail($id);
        $this->assertSame(1, (int) $nota->numero_dps);
        $this->assertStringContainsString('<trib><CST>410</CST><cClassTrib>410001</cClassTrib></trib>', $nota->xml_assinado);
        $this->assertStringNotContainsString('<cIndOp>', $nota->xml_assinado);
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function operacoesImobiliarias(): array
    {
        return [
            'locação proporcional' => ['990301', [
                'classificacao_tributaria' => '200027', 'situacao_tributaria' => '200', 'indicador_operacao' => '020101',
                'imovel' => ['cMun' => '3550308', 'gUnidImob' => [['cCIB' => '12345678']],
                    'gLocacao' => ['pCopropriedade' => '25.00', 'vTotOper' => '400.00', 'vDescIncondTot' => '10.00']],
            ]],
            'condomínio' => ['990501', [
                'classificacao_tributaria' => '000001', 'situacao_tributaria' => '000', 'indicador_operacao' => '020101',
                'imovel' => ['cMun' => '3550308', 'gUnidImob' => [['cCIB' => '12345678']]],
                'condominios' => [
                    'dVencOrig' => '2026-12-20',
                    'gCobranca' => [['tpCobranca' => '01', 'vCobranca' => '90.00'], ['tpCobranca' => '05', 'vCobranca' => '10.00']],
                    'gDesconto' => [['tpDesconto' => 1, 'xTpDesconto' => 'Desconto concedido', 'vDesconto' => 2.5]],
                ],
            ]],
        ];
    }

    /** @param array<string, mixed> $grupo */
    #[DataProvider('operacoesImobiliarias')]
    public function test_nt009_validates_special_operation_totals_before_reserving_number(string $codigo, array $grupo): void
    {
        $this->login();
        $dados = $this->nfsePayload($this->company());
        $dados['servico']['codigo_tributacao_nacional'] = $codigo;
        $dados['ibs_cbs'] = $grupo;
        $url = '/api/v1/nfses/1.02';
        $this->postJson($url, $dados, ['Idempotency-Key' => 'nt009-sem-desconto'])->assertUnprocessable()->assertJsonValidationErrors('descontos');
        $dados['descontos'] = ['vDescIncond' => '2.50'];
        $this->postJson($url, ['valor_servico' => 101] + $dados, ['Idempotency-Key' => 'nt009-valor-incorreto'])->assertUnprocessable()->assertJsonValidationErrors('valor_servico');
        $id = $this->postJson($url, $dados, ['Idempotency-Key' => 'nt009-imovel-ok'])->assertCreated()->json('data.id');
        $this->assertSame(1, (int) Nfse::findOrFail($id)->numero_dps);
    }

    public function test_nt009_renders_special_danfse_with_alphanumeric_key_and_ordered_goods(): void
    {
        $this->login();
        $dados = $this->nfsePayload($this->company());
        $dados['servico']['codigo_tributacao_nacional'] = '990401';
        $dados['ibs_cbs'] = ['classificacao_tributaria' => '000001', 'situacao_tributaria' => '000', 'indicador_operacao' => '010101'];
        $this->postJson('/api/v1/nfses/1.02', $dados, ['Idempotency-Key' => 'sem-bens-001'])->assertUnprocessable()->assertJsonValidationErrors('ibs_cbs.bens_moveis');
        $dados['ibs_cbs']['bens_moveis'] = [['qtdNCMBemMovel' => 2, 'xNCMBemMovel' => 'Equipamento', 'cNCMBemMovel' => '84713012']];
        $this->postJson('/api/v1/nfses/1.01', $dados, ['Idempotency-Key' => 'legado-bens-001'])->assertUnprocessable();
        $id = $this->postJson('/api/v1/nfses/1.02', $dados, ['Idempotency-Key' => 'com-bens-001'])->assertCreated()->json('data.id');
        $nota = Nfse::findOrFail($id);
        $this->assertStringContainsString('<tribISSQN>4</tribISSQN>', $nota->xml_assinado);
        $chave = str_repeat('1', 45).'AB9Z1';
        $dps = substr($nota->xml_dps, strpos($nota->xml_dps, '<DPS '));
        $xml = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.02"><infNFSe Id="NFS'.$chave.'"><nNFSe>11</nNFSe>'.$dps.'</infNFSe></NFSe>';
        $this->assertSame($chave, app(NfseRecebidaXmlParser::class)->parseNfse($xml)['chave_acesso']);
        $nota->update(['xml_nfse' => $xml, 'status' => 'autorizada', 'chave_acesso' => $chave]);

        $pdf = $this->get("/api/v1/nfses/$id/danfse")->assertOk()->getContent();
        foreach (['DANFSe Especial v1.0', 'Equipamento', '84713012', '000 / 000001', $chave, '/Count 1'] as $campo) {
            $this->assertStringContainsString($campo, $pdf);
        }
        $this->assertStringNotContainsString('Indicador Municipal', $pdf);
        $this->assertStringNotContainsString(iconv('UTF-8', 'Windows-1252', 'TRIBUTAÇÃO MUNICIPAL'), $pdf);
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

    public function test_nfse_pdf_renders_nt008_fields_from_authorized_xml(): void
    {
        $this->login();
        $empresa = $this->company();
        $id = $this->postJson('/api/v1/nfses', $this->nfsePayload($empresa), ['Idempotency-Key' => 'danfse-nt008'])->assertCreated()->json('data.id');
        Nfse::findOrFail($id)->update([
            'status' => Nfse::STATUS_AUTORIZADA,
            'chave_acesso' => str_repeat('1', 50),
            'ambiente' => 'producao',
            'prestador_razao_social' => 'Cadastro alterado',
            'valor_servico' => '9999.99',
            'xml_nfse' => file_get_contents(base_path('tests/Fixtures/danfse-nt008.xml')),
        ]);

        $pdf = $this->get('/api/v1/nfses/'.$id.'/danfse')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->getContent();

        foreach ([
            'DANFSe v2.1', 'NFS-e SEM VALIDADE JURÍDICA', 'Prestadora Horizonte Ltda.', 'Operações Farol Ltda.',
            'Intermediação Ponte Ltda.', 'Suporte técnico em sistemas', '20/11/2026', '21/11/2026 14:35:42',
            '21/11/2026 14:20:10', 'Retido pelo Tomador', 'R$ 2.400,00', 'R$ 111,60', 'R$ 195,60',
            'R$ 2.204,40', 'R$ 22,64', '000 / 000001', '030101 / 3550308 / São Paulo / SP',
            '9,25%', 'Item Ped.: 01, 02',
        ] as $texto) {
            $this->assertStringContainsString(iconv('UTF-8', 'Windows-1252', $texto), $pdf);
        }
        $this->assertStringNotContainsString('Cadastro alterado', $pdf);
        $this->assertStringNotContainsString('R$ 9.999,99', $pdf);
        Http::assertNothingSent();
    }

    public function test_received_nfse_pdf_marks_cancellation_and_compacts_empty_sections(): void
    {
        $this->login();
        $empresa = $this->company();
        $xml = new \DOMDocument;
        $xml->load(base_path('tests/Fixtures/danfse-nt008.xml'));
        $xml->getElementsByTagName('tpAmb')->item(0)->textContent = '1';
        $xml->getElementsByTagName('dCompet')->item(0)->textContent = '2027-01-01';
        $xml->getElementsByTagName('tribISSQN')->item(0)->textContent = '4';
        $xml->getElementsByTagName('interm')->item(0)->remove();
        $xml->getElementsByTagName('dest')->item(0)->remove();
        $indicadorDestinatario = $xml->getElementsByTagName('indDest')->item(0);
        $indicadorDestinatario->textContent = '0';
        $xml->getElementsByTagName('infDPS')->item(0)->appendChild($indicadorDestinatario);
        $nota = NfseRecebida::create([
            'cedente_id' => $empresa->id,
            'nsu' => 1,
            'chave_acesso' => str_repeat('1', 50),
            'direcao' => NfseRecebida::DIRECAO_TOMADA,
            'situacao' => NfseRecebida::SITUACAO_CANCELADA,
            'prestador_documento' => '00000000000100',
            'xml' => $xml->saveXML(),
        ]);

        $pdf = $this->get('/api/v1/recebidas/nfse/'.$nota->id.'/pdf')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->getContent();

        $this->assertMatchesRegularExpression('/q 0\.70711 0\.70711 -0\.70711 0\.70711 [^\n]+ cm\n[^\n]*\(CANCELADA\)/', $pdf);
        foreach ([
            'O DESTINATÁRIO É O PRÓPRIO TOMADOR/ADQUIRENTE DA OPERAÇÃO',
            'INTERMEDIÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e',
            'OPERAÇÃO NÃO SUJEITA AO ISSQN',
        ] as $texto) {
            $this->assertStringContainsString(iconv('UTF-8', 'Windows-1252', $texto), $pdf);
        }
        $this->assertStringNotContainsString(iconv('UTF-8', 'Windows-1252', 'NFS-e SEM VALIDADE JURÍDICA'), $pdf);
        $this->assertStringNotContainsString(iconv('UTF-8', 'Windows-1252', 'PIS - Débito Apuração Própria'), $pdf);
        Http::assertNothingSent();
    }

    public function test_nfse_pdf_storage_replaces_legacy_layout_for_known_notes(): void
    {
        $this->login();
        $empresa = $this->company();
        $id = $this->postJson('/api/v1/nfses', $this->nfsePayload($empresa), ['Idempotency-Key' => 'danfse-cache'])->assertCreated()->json('data.id');
        $chave = str_repeat('1', 50);
        $nfse = Nfse::findOrFail($id);
        $nfse->update(['status' => Nfse::STATUS_AUTORIZADA, 'chave_acesso' => $chave, 'numero_nfse' => '1']);
        Storage::disk('local')->put('nfse/'.$chave.'.pdf', 'PDF legado');

        $caminho = app(ObterPdfNfseAction::class)->execute($chave);

        $pdf = file_get_contents($caminho);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertStringContainsString('VALOR TOTAL DA NFS-E', $pdf);
    }

    /** @return array{Nfe, Cliente} */
    private function vendaParaConversao(): array
    {
        $this->login();
        $empresa = $this->company();
        $cliente = Cliente::create([
            'project_id' => $this->project->id,
            'razao_social' => 'Comprador', 'cpf' => '12345678901', 'logradouro' => 'Rua Teste', 'numero' => '12',
            'bairro' => 'Centro', 'cidade' => 'São Paulo', 'uf' => 'SP', 'cep' => '01001000', 'codigo_municipio' => '3550308',
        ]);
        $produto = Produto::create(['project_id' => $this->project->id, 'nome' => 'Produto de balcão', 'ncm' => '84713012', 'unidade' => 'UN', 'origem' => 0]);
        $id = $this->postJson('/api/v1/nfces', [
            'empresa_id' => $empresa->id, 'natureza_operacao_id' => $this->naturezaId, 'serie_nfce' => 8,
            'itens' => [['produto_id' => $produto->id, 'quantidade' => 2, 'valor_unitario' => 15, 'desconto' => 2]],
            'forma_pagamento' => '04', 'integracao' => ['tpIntegra' => 2],
        ], ['Idempotency-Key' => 'prepara-conversao'])->assertCreated()->json('data.id');

        return [Nfe::findOrFail($id), $cliente];
    }

    public function test_nfce_conversion_creates_one_presential_nfe_and_blocks_the_original_draft(): void
    {
        [$origem, $cliente] = $this->vendaParaConversao();
        $url = "/api/v1/nfces/$origem->id/converter-em-nfe";
        $dados = ['cliente_id' => $cliente->id];
        $headers = ['Idempotency-Key' => 'converter-rascunho'];
        $this->postJson($url, [], ['Idempotency-Key' => 'converter-sem-cliente'])->assertUnprocessable()->assertJsonValidationErrors('cliente_id');

        $id = $this->postJson($url, $dados, $headers)->assertCreated()
            ->assertJsonPath('data.modelo', 55)->assertJsonPath('data.serie', 1)
            ->assertJsonPath('data.status', 'rascunho')->assertJsonPath('data.numero', null)
            ->assertJsonPath('data.nfce_origem_id', $origem->id)->assertJsonPath('data.cliente_id', $cliente->id)
            ->assertJsonPath('data.valor_total', '28.00')->assertJsonPath('data.itens.0.valor_desconto', '2.00')
            ->assertJsonPath('data.pagamentos.0.integracao.tpIntegra', 2)->json('data.id');

        $this->postJson($url, $dados, $headers)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $id);
        $this->postJson($url, $dados, ['Idempotency-Key' => 'converter-outra-chave'])->assertConflict();
        $this->postJson("/api/v1/nfces/$id/converter-em-nfe", $dados, ['Idempotency-Key' => 'converter-modelo-55'])->assertUnprocessable();
        $this->assertDatabaseCount('nfes', 2);
        $this->assertSame('convertida', $origem->fresh()->status->value);
        $this->postJson("/api/v1/nfes/$origem->id/transmitir", [], ['Idempotency-Key' => 'envio-antigo-65'])->assertUnprocessable();
        $nota = Nfe::findOrFail($id);
        $nota->numero = 1;
        $xml = app(PrepararNfeAction::class)->execute($nota);
        $this->assertStringContainsString('<mod>55</mod>', $xml);
        $this->assertStringContainsString('<finNFe>1</finNFe>', $xml);
        $this->assertStringContainsString('<indPres>1</indPres>', $xml);
        $this->assertStringNotContainsString('<refNFe>', $xml);
    }

    public function test_nfce_conversion_requires_consent_and_checks_expiry_before_cancellation(): void
    {
        [$origem, $cliente] = $this->vendaParaConversao();
        $origem->update([
            'status' => 'autorizada', 'numero' => 1, 'cliente_id' => $cliente->id,
            'chave_acesso' => str_repeat('1', 44), 'protocolo' => '123456789012345', 'autorizada_em' => now()->subMinutes(31),
        ]);
        $this->app->instance(NfeGatewayContract::class, \Mockery::mock(NfeGatewayContract::class));
        $url = "/api/v1/nfces/$origem->id/converter-em-nfe";
        $this->postJson($url, [], ['Idempotency-Key' => 'nao-cancelar'])->assertConflict();
        $dados = ['cancelar_nfce' => 1, 'justificativa' => 'Cliente solicitou NF-e antes da retirada'];
        $this->postJson($url, $dados, ['Idempotency-Key' => 'sem-confirmacao'])->assertUnprocessable()->assertJsonValidationErrors('sem_circulacao');
        $this->postJson($url, $dados + ['sem_circulacao' => true], ['Idempotency-Key' => 'prazo-expirado'])->assertUnprocessable();
        $this->assertDatabaseCount('nfes', 1);
        $this->assertDatabaseCount('nfe_eventos', 0);
    }

    /** @return array<string, array{string, string, int}> */
    public static function retornosCancelamentoNfce(): array
    {
        return [
            'confirmado' => ['135', 'registrado', 201],
            'sem vínculo' => ['136', 'pendente', 409],
            'recusado' => ['220', 'recusado', 409],
        ];
    }

    #[DataProvider('retornosCancelamentoNfce')]
    public function test_nfce_conversion_requires_confirmed_cancellation(string $codigo, string $statusEvento, int $http): void
    {
        [$origem, $cliente] = $this->vendaParaConversao();
        $origem->update([
            'status' => 'autorizada', 'numero' => 1, 'cliente_id' => $cliente->id,
            'chave_acesso' => str_repeat('1', 44), 'protocolo' => '123456789012345', 'autorizada_em' => now()->subMinute(),
        ]);
        $gateway = \Mockery::mock(NfeGatewayContract::class);
        $gateway->shouldReceive('cancelar')->once()->andReturn(new RespostaSefaz(codigo: $codigo, motivo: 'Retorno da SEFAZ', protocolo: '123456789012346'));
        $this->app->instance(NfeGatewayContract::class, $gateway);

        $this->postJson("/api/v1/nfces/$origem->id/converter-em-nfe", [
            'cancelar_nfce' => true, 'sem_circulacao' => true, 'justificativa' => 'Solicitação do cliente antes da retirada',
        ], ['Idempotency-Key' => 'conversao-autorizada'])->assertStatus($http);
        $this->assertDatabaseHas('nfe_eventos', ['nfe_id' => $origem->id, 'status' => $statusEvento, 'codigo_retorno' => $codigo]);
        $this->assertDatabaseHas('nfes', ['id' => $origem->id, 'status' => $codigo === '135' ? 'cancelada' : 'autorizada']);
        $this->assertSame($codigo === '135' ? 1 : 0, Nfe::where('nfce_origem_id', $origem->id)->count());
    }

    public function test_nfce_conversion_recovers_pending_cancellation_without_resending_it(): void
    {
        [$origem, $cliente] = $this->vendaParaConversao();
        $origem->update([
            'status' => 'autorizada', 'numero' => 1, 'chave_acesso' => str_repeat('1', 44),
            'protocolo' => '123456789012345', 'autorizada_em' => now()->subMinute(),
        ]);
        $gateway = \Mockery::mock(NfeGatewayContract::class);
        $gateway->shouldReceive('cancelar')->once()->andReturn(new RespostaSefaz(codigo: '136', motivo: 'Evento sem vínculo'));
        $gateway->shouldReceive('consultarChave')->once()->andReturn(new RespostaSefaz(codigo: '101', motivo: 'Cancelamento homologado', chave: $origem->chave_acesso));
        $this->app->instance(NfeGatewayContract::class, $gateway);
        $url = "/api/v1/nfces/$origem->id/converter-em-nfe";
        $dados = ['cliente_id' => $cliente->id, 'cancelar_nfce' => true, 'sem_circulacao' => true, 'justificativa' => 'Solicitação do cliente antes da retirada'];
        $this->postJson($url, $dados, ['Idempotency-Key' => 'cancela-pendente'])->assertConflict();
        $this->postJson($url, $dados, ['Idempotency-Key' => 'cancela-repetida'])->assertConflict();
        $this->postJson("/api/v1/nfes/$origem->id/reconciliar", [], ['Idempotency-Key' => 'verifica-cancelamento'])
            ->assertOk()->assertJsonPath('data.status', 'cancelada');
        $this->postJson($url, ['cliente_id' => $cliente->id], ['Idempotency-Key' => 'converte-cancelada'])
            ->assertCreated()->assertJsonPath('data.nfce_origem_id', $origem->id);
        $this->assertDatabaseCount('nfe_eventos', 1);
    }

    public function test_nfce_signs_anonymous_sale_with_qr_code_and_independent_numbering(): void
    {
        $this->login();
        $empresa = $this->company();
        $produto = Produto::create(['project_id' => $this->project->id, 'nome' => 'Produto NFC-e', 'ncm' => '84713012', 'unidade' => 'UN', 'origem' => 0]);
        $dados = [
            'empresa_id' => $empresa->id,
            'natureza_operacao_id' => $this->naturezaId,
            'itens' => [['produto_id' => $produto->id, 'quantidade' => 1, 'valor_unitario' => 15]],
            'forma_pagamento' => '03',
        ];
        $this->postJson('/api/v1/nfces', $dados, ['Idempotency-Key' => 'nfce-cartao-65'])->assertUnprocessable()->assertJsonValidationErrors('integracao');
        $dados['integracao'] = ['tpIntegra' => 1, 'CNPJ' => '12345678000195', 'tBand' => '01', 'cAut' => 'ABC123'];
        $this->postJson('/api/v1/nfes', $dados, ['Idempotency-Key' => 'nfce-anonima-55'])->assertUnprocessable()->assertJsonValidationErrors('cliente_id');
        $this->postJson('/api/v1/nfces', $dados + ['valor_frete' => 10], ['Idempotency-Key' => 'nfce-frete-65'])->assertUnprocessable();
        $id = $this->postJson('/api/v1/nfces', $dados, ['Idempotency-Key' => 'nfce-anonima-65'])->assertCreated()
            ->assertJsonPath('data.modelo', 65)->json('data.id');
        $this->putJson("/api/v1/nfes/$id", $dados + ['modelo' => 55], ['Idempotency-Key' => 'nfce-edit-55'])->assertUnprocessable();

        $numeracao = app(SequenciaNfeService::class);
        $numeracao->definirUltimaNotaEmitida($empresa->id, 1, AmbienteNfe::Homologacao, 10);
        $gateway = app(SpedNfeGateway::class);
        $fake = \Mockery::mock(NfeGatewayContract::class);
        $fake->shouldReceive('assinar')->once()->andReturnUsing($gateway->assinar(...));
        $fake->shouldReceive('transmitir')->once()->andReturnUsing(function (Cedente $emitente, string $xml): RespostaSefaz {
            $this->assertSame(65, $emitente->modeloNfe);
            $documento = new \DOMDocument;
            $documento->loadXML($xml);
            $chave = substr($documento->getElementsByTagName('infNFe')->item(0)->getAttribute('Id'), 3);
            $this->assertSame('65', substr($chave, 20, 2));
            $this->assertStringContainsString($chave.'|3|2', $documento->getElementsByTagName('qrCode')->item(0)->textContent);
            $this->assertStringContainsString('<tpImp>4</tpImp>', $xml);
            $this->assertStringContainsString('<cAut>ABC123</cAut>', $xml);
            $this->assertStringContainsString('<indPres>1</indPres>', $xml);
            $this->assertStringNotContainsString('<dest>', $xml);
            $this->assertStringContainsString('NOTA FISCAL EMITIDA EM AMBIENTE DE HOMOLOGACAO', $xml);
            $protocolo = '<protNFe versao="4.00"><infProt><tpAmb>2</tpAmb><chNFe>'.$chave.'</chNFe><dhRecbto>2026-12-18T12:00:00-03:00</dhRecbto><nProt>123456789012345</nProt><cStat>100</cStat><xMotivo>Autorizado</xMotivo></infProt></protNFe>';
            $autorizado = '<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'.$documento->saveXML($documento->documentElement).$protocolo.'</nfeProc>';

            return new RespostaSefaz(codigo: '100', motivo: 'Autorizado', protocolo: '123456789012345', chave: $chave, xmlProtocolado: $autorizado);
        });
        $this->app->instance(NfeGatewayContract::class, $fake);
        $this->postJson("/api/v1/nfes/$id/transmitir", [], ['Idempotency-Key' => 'nfce-envio-65'])->assertOk()->assertJsonPath('data.numero', 1);
        $this->assertSame(11, $numeracao->espiarProximoNumero($empresa->id, 1, AmbienteNfe::Homologacao));
        $this->assertSame(2, $numeracao->espiarProximoNumero($empresa->id, 1, AmbienteNfe::Homologacao, 65));
        $pdf = $this->get("/api/v1/nfes/$id/danfe")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->postJson("/api/v1/nfes/$id/carta-correcao", ['correcao' => 'Dados complementares corrigidos'], ['Idempotency-Key' => 'nfce-carta-65'])->assertUnprocessable();
    }

    public function test_wuzapi_requires_authentication_and_returns_a_private_pairing_qr_code(): void
    {
        $this->getJson('/api/v1/whatsapp/qr')->assertUnauthorized();
        $this->login();
        $this->getJson('/api/v1/whatsapp/qr')->assertForbidden();
        $this->postJson('/api/v1/whatsapp/conectar', [], ['Idempotency-Key' => 'wuz-connect-forbidden'])->assertForbidden();
        $this->loginInstallationAdmin();
        config(['services.wuzapi.url' => 'https://wuz.test', 'services.wuzapi.token' => 'segredo']);
        Http::fake([
            'https://wuz.test/session/connect' => Http::response(['success' => true, 'data' => ['details' => 'Connected!']]),
            'https://wuz.test/session/qr' => Http::response(['success' => true, 'data' => ['QRCode' => 'data:image/png;base64,AAAA']]),
        ]);

        $this->postJson('/api/v1/whatsapp/conectar', [], ['Idempotency-Key' => 'wuz-connect-001'])->assertOk();
        $this->getJson('/api/v1/whatsapp/qr')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.qr_code', 'data:image/png;base64,AAAA');
        Http::assertSentCount(2);
    }

    public function test_wuzapi_filters_session_credentials_and_sends_text_only_once(): void
    {
        $this->login();
        $this->getJson('/api/v1/whatsapp/status')->assertForbidden();
        $this->postJson('/api/v1/whatsapp/mensagens', ['telefone' => '5511999999999', 'mensagem' => 'Bloqueado'], ['Idempotency-Key' => 'whatsapp-msg-forbidden'])->assertForbidden();
        $this->loginInstallationAdmin();
        config(['services.wuzapi.url' => 'https://wuz.test', 'services.wuzapi.token' => 'segredo']);
        Http::fake([
            'https://wuz.test/session/status' => Http::response(['success' => true, 'data' => ['connected' => true, 'loggedIn' => true, 'token' => 'segredo']]),
            'https://wuz.test/chat/send/text' => Http::response(['success' => true, 'data' => ['Id' => 'MSG1']]),
        ]);
        $this->getJson('/api/v1/whatsapp/status')->assertExactJson(['data' => ['conectado' => true, 'autenticado' => true]]);
        $dados = ['telefone' => '5511999999999', 'mensagem' => 'Pedido pronto'];
        $cabecalho = ['Idempotency-Key' => 'whatsapp-msg-001'];
        $this->postJson('/api/v1/whatsapp/mensagens', $dados, $cabecalho)->assertOk()->assertJsonPath('data.id', 'MSG1');
        $this->postJson('/api/v1/whatsapp/mensagens', $dados, $cabecalho)->assertHeader('Idempotency-Replayed', 'true');
        Http::assertSent(fn (HttpRequest $r): bool => $r->hasHeader('token', 'segredo') && $r->data() === ['Phone' => '5511999999999', 'Body' => 'Pedido pronto']);
        Http::assertSentCount(2);
    }

    public function test_wuzapi_sends_only_authorized_documents_and_does_not_retry_uncertain_delivery(): void
    {
        $this->login();
        config(['services.wuzapi.url' => 'https://wuz.test', 'services.wuzapi.token' => 'segredo']);
        $id = $this->postJson('/api/v1/nfses', $this->nfsePayload($this->company()), ['Idempotency-Key' => 'wuz-dps-001'])->assertCreated()->json('data.id');
        $url = "/api/v1/nfses/$id/whatsapp";
        $dados = ['telefone' => '5511999999999', 'formato' => 'pdf', 'legenda' => 'Sua nota'];
        $this->postJson($url, $dados, ['Idempotency-Key' => 'wuz-pendente'])->assertConflict();
        Http::assertNothingSent();
        $xml = file_get_contents(base_path('tests/Fixtures/danfse-nt008.xml'));
        Nfse::findOrFail($id)->update(['status' => 'autorizada', 'chave_acesso' => str_repeat('1', 50), 'xml_nfse' => $xml]);
        Http::fake(['https://wuz.test/chat/send/document' => Http::sequence()
            ->push(['success' => true, 'data' => ['Id' => 'DOC1']])
            ->push(['success' => false, 'error' => 'segredo'], 500)]);
        $this->postJson($url, $dados, ['Idempotency-Key' => 'wuz-pdf-001'])->assertOk()->assertJsonPath('data.id', 'DOC1');
        Http::assertSent(fn (HttpRequest $r): bool => $r['MimeType'] === 'application/pdf' && str_starts_with($r['Document'], 'data:application/octet-stream;base64,JVBER') && $r['Caption'] === 'Sua nota');

        $dados['formato'] = 'xml';
        $this->postJson($url, $dados, ['Idempotency-Key' => 'wuz-xml-001'])->assertStatus(502)->assertDontSee('segredo');
        $this->postJson($url, $dados, ['Idempotency-Key' => 'wuz-xml-001'])->assertConflict();
        Http::assertSent(fn (HttpRequest $r): bool => $r['Document'] === 'data:application/octet-stream;base64,'.base64_encode($xml));
        Http::assertSentCount(2);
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
