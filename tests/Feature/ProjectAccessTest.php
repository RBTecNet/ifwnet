<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class ProjectAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_api_key_issues_a_token_limited_to_its_project(): void
    {
        $projectId = DB::table('projects')->insertGetId([
            'name' => 'Projeto Alpha',
            'slug' => 'projeto-alpha',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = User::factory()->create();
        DB::table('project_api_keys')->insert([
            'project_id' => $projectId,
            'user_id' => $user->id,
            'name' => 'Aplicativo Alpha',
            'key_hash' => hash('sha256', 'key-alpha'),
            'permissions' => json_encode(['read', 'write'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'key-alpha'])
            ->assertOk()
            ->json('access_token');

        $accessToken = PersonalAccessToken::findToken($token);

        $this->assertSame(['project:'.$projectId.':read', 'project:'.$projectId.':write'], $accessToken->abilities);
        $this->assertNotContains('*', $accessToken->abilities);
    }

    public function test_project_token_lists_only_its_own_nfse_records(): void
    {
        $firstProject = $this->project('Projeto Alpha', 'projeto-alpha');
        $secondProject = $this->project('Projeto Beta', 'projeto-beta');
        $user = User::factory()->create();
        $this->projectKey($firstProject, $user, 'key-alpha');
        $firstCedente = $this->cedente('12345678000195');
        $secondCedente = $this->cedente('98765432000110');
        $this->linkCompany($firstProject, $firstCedente);
        $this->linkCompany($secondProject, $secondCedente);
        $this->nfse($firstProject, $firstCedente);
        $this->nfse($secondProject, $secondCedente);

        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'key-alpha'])->assertOk()->json('access_token');

        $response = $this->withToken($token)->getJson('/api/v1/nfses')->assertOk();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame($firstProject, $response->json('data.0.project_id'));
    }

    public function test_user_token_can_aggregate_only_projects_granted_to_that_user(): void
    {
        $firstProject = $this->project('Projeto Alpha', 'projeto-alpha');
        $secondProject = $this->project('Projeto Beta', 'projeto-beta');
        $outsideProject = $this->project('Projeto Gamma', 'projeto-gamma');
        $user = User::factory()->create(['api_key_hash' => hash('sha256', 'user-key')]);
        DB::table('project_user')->insert([
            ['project_id' => $firstProject, 'user_id' => $user->id, 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()],
            ['project_id' => $secondProject, 'user_id' => $user->id, 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $firstCedente = $this->cedente('12345678000195');
        $secondCedente = $this->cedente('98765432000110');
        $outsideCedente = $this->cedente('11223344000155');
        $this->linkCompany($firstProject, $firstCedente);
        $this->linkCompany($secondProject, $secondCedente);
        $this->linkCompany($outsideProject, $outsideCedente);
        $this->nfse($firstProject, $firstCedente);
        $this->nfse($secondProject, $secondCedente);
        $this->nfse($outsideProject, $outsideCedente);

        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'user-key'])->assertOk()->json('access_token');

        $response = $this->withToken($token)->getJson('/api/v1/nfses')->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertEqualsCanonicalizing([$firstProject, $secondProject], array_column($response->json('data'), 'project_id'));
    }

    public function test_selected_project_cannot_read_another_granted_project_record_by_id(): void
    {
        $firstProject = $this->project('Projeto Alpha', 'projeto-alpha');
        $secondProject = $this->project('Projeto Beta', 'projeto-beta');
        $user = User::factory()->create(['api_key_hash' => hash('sha256', 'user-key')]);
        DB::table('project_user')->insert([
            ['project_id' => $firstProject, 'user_id' => $user->id, 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()],
            ['project_id' => $secondProject, 'user_id' => $user->id, 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $firstCedente = $this->cedente('12345678000195');
        $secondCedente = $this->cedente('98765432000110');
        $this->linkCompany($firstProject, $firstCedente);
        $this->linkCompany($secondProject, $secondCedente);
        $this->nfse($firstProject, $firstCedente);
        $secondNoteId = DB::table('nfses')->insertGetId([
            'project_id' => $secondProject,
            'cedente_id' => $secondCedente,
            'status' => 'pendente',
            'ambiente' => 'homologacao',
            'serie_dps' => '1',
            'numero_dps' => '2',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'user-key'])->assertOk()->json('access_token');

        $this->withToken($token)->withHeader('X-Project-ID', (string) $firstProject)
            ->getJson('/api/v1/nfses/'.$secondNoteId)->assertNotFound();
    }

    public function test_note_requires_the_same_project_to_be_authorized_for_its_cnpj(): void
    {
        $noteProject = $this->project('Projeto Nota', 'projeto-nota');
        $companyProject = $this->project('Projeto CNPJ', 'projeto-cnpj');
        $user = User::factory()->create(['api_key_hash' => hash('sha256', 'user-key')]);
        DB::table('project_user')->insert([
            ['project_id' => $noteProject, 'user_id' => $user->id, 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()],
            ['project_id' => $companyProject, 'user_id' => $user->id, 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $cedenteId = $this->cedente('12345678000195');
        $this->linkCompany($companyProject, $cedenteId);
        $this->nfse($noteProject, $cedenteId);
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'user-key'])->assertOk()->json('access_token');

        $this->withToken($token)->getJson('/api/v1/nfses')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_installation_key_has_no_fiscal_data_permissions(): void
    {
        $user = User::factory()->create(['email' => 'installation@localhost', 'api_key_hash' => hash('sha256', 'admin-key')]);

        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'admin-key'])->assertOk()->json('access_token');

        $accessToken = PersonalAccessToken::findToken($token);
        $this->assertSame(['projects:manage', 'catalogs:manage'], $accessToken->abilities);
        $this->withToken($token)->getJson('/api/v1/nfses')->assertForbidden();
    }

    public function test_project_operator_cannot_change_installation_wide_tax_catalogs(): void
    {
        $projectId = $this->project('Projeto Alpha', 'projeto-alpha');
        $user = User::factory()->create(['api_key_hash' => hash('sha256', 'user-key')]);
        DB::table('project_user')->insert(['project_id' => $projectId, 'user_id' => $user->id, 'role' => 'operator', 'created_at' => now(), 'updated_at' => now()]);
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'user-key'])->assertOk()->json('access_token');

        $this->withToken($token)->postJson('/api/v1/catalogos/municipios', ['codigo_ibge' => '3550308', 'nome' => 'São Paulo', 'uf' => 'SP'], ['Idempotency-Key' => 'cidade-projeto-01'])->assertForbidden();
    }

    public function test_installation_catalog_admin_can_change_global_tax_catalogs(): void
    {
        User::factory()->create(['email' => 'installation@localhost', 'api_key_hash' => hash('sha256', 'admin-key')]);
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'admin-key'])->assertOk()->json('access_token');

        $this->withToken($token)->postJson('/api/v1/catalogos/municipios', ['codigo_ibge' => '3550308', 'nome' => 'São Paulo', 'uf' => 'SP'], ['Idempotency-Key' => 'cidade-admin-01'])->assertCreated();
    }

    public function test_project_setup_commands_create_and_grant_project_credentials(): void
    {
        $user = User::factory()->create();

        $this->artisan('fiscal:project:create', ['name' => 'Projeto Operação', 'slug' => 'operacao'])
            ->assertSuccessful();
        $projectId = DB::table('projects')->where('slug', 'operacao')->value('id');
        $this->artisan('fiscal:project:grant-user', ['project' => $projectId, 'user' => $user->id, 'role' => 'operator'])
            ->assertSuccessful();
        $this->assertSame(0, Artisan::call('fiscal:project:key', ['project' => $projectId, 'name' => 'App de Operação', '--user' => $user->id]));

        $credential = DB::table('project_api_keys')->where('project_id', $projectId)->first();
        $key = trim(Artisan::output());

        $this->assertDatabaseHas('project_user', ['project_id' => $projectId, 'user_id' => $user->id, 'role' => 'operator']);
        $this->assertNotEmpty($key);
        $this->assertSame(hash('sha256', $key), $credential->key_hash);
    }

    public function test_revoking_project_key_invalidates_issued_tokens(): void
    {
        $projectId = $this->project('Projeto Alpha', 'projeto-alpha');
        $user = User::factory()->create();
        $this->projectKey($projectId, $user, 'key-alpha');
        $keyId = DB::table('project_api_keys')->where('key_hash', hash('sha256', 'key-alpha'))->value('id');
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'key-alpha'])->assertOk()->json('access_token');

        $this->artisan('fiscal:project:key', ['--revoke' => $keyId])->assertSuccessful();

        $this->withToken($token)->getJson('/api/v1/nfses')->assertUnauthorized();
    }

    public function test_project_catalogs_do_not_expose_records_from_another_project(): void
    {
        $firstProject = $this->project('Projeto Alpha', 'projeto-alpha');
        $secondProject = $this->project('Projeto Beta', 'projeto-beta');
        $user = User::factory()->create();
        $this->projectKey($firstProject, $user, 'key-alpha');
        DB::table('clientes')->insert([
            ['project_id' => $firstProject, 'razao_social' => 'Cliente Alpha', 'created_at' => now(), 'updated_at' => now()],
            ['project_id' => $secondProject, 'razao_social' => 'Cliente Beta', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'key-alpha'])->assertOk()->json('access_token');

        $this->withToken($token)->getJson('/api/v1/catalogos/clientes')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.razao_social', 'Cliente Alpha');
    }

    public function test_revoking_human_project_grant_invalidates_existing_token_access(): void
    {
        $projectId = $this->project('Projeto Alpha', 'projeto-alpha');
        $user = User::factory()->create(['api_key_hash' => hash('sha256', 'user-key')]);
        DB::table('project_user')->insert(['project_id' => $projectId, 'user_id' => $user->id, 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()]);
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'user-key'])->assertOk()->json('access_token');
        DB::table('project_user')->where('project_id', $projectId)->where('user_id', $user->id)->delete();

        $this->withToken($token)->getJson('/api/v1/nfses')->assertForbidden();
    }

    public function test_selected_project_also_scopes_operation_history(): void
    {
        $firstProject = $this->project('Projeto Alpha', 'projeto-alpha');
        $secondProject = $this->project('Projeto Beta', 'projeto-beta');
        $user = User::factory()->create(['api_key_hash' => hash('sha256', 'user-key')]);
        DB::table('project_user')->insert([
            ['project_id' => $firstProject, 'user_id' => $user->id, 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()],
            ['project_id' => $secondProject, 'user_id' => $user->id, 'role' => 'reader', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('api_operations')->insert([
            ['project_id' => $firstProject, 'scope' => 'alpha', 'key' => 'op-alpha-0001', 'hash' => 'alpha', 'created_at' => now(), 'updated_at' => now()],
            ['project_id' => $secondProject, 'scope' => 'beta', 'key' => 'op-beta-0001', 'hash' => 'beta', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $token = $this->postJson('/api/v1/auth/token', ['api_key' => 'user-key'])->assertOk()->json('access_token');

        $this->withToken($token)->withHeader('X-Project-ID', (string) $firstProject)->getJson('/api/v1/operacoes')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.project_id', $firstProject);
    }

    private function project(string $name, string $slug): int
    {
        return DB::table('projects')->insertGetId([
            'name' => $name,
            'slug' => $slug,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function projectKey(int $projectId, User $user, string $key): void
    {
        DB::table('project_api_keys')->insert([
            'project_id' => $projectId,
            'user_id' => $user->id,
            'name' => 'Aplicativo',
            'key_hash' => hash('sha256', $key),
            'permissions' => json_encode(['read', 'write'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function cedente(string $cnpj): int
    {
        return DB::table('cedentes')->insertGetId([
            'cnpj' => $cnpj,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function nfse(int $projectId, int $cedenteId): void
    {
        DB::table('nfses')->insert([
            'project_id' => $projectId,
            'cedente_id' => $cedenteId,
            'status' => 'pendente',
            'ambiente' => 'homologacao',
            'serie_dps' => '1',
            'numero_dps' => '1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function linkCompany(int $projectId, int $cedenteId): void
    {
        DB::table('project_cedente')->insert([
            'project_id' => $projectId,
            'cedente_id' => $cedenteId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
