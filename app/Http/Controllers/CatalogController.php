<?php

namespace App\Http\Controllers;

use App\Models\Cedente;
use App\Models\Fiscal;
use App\Models\NfeConfiguracao;
use App\Models\NfeNsuSincronizacao;
use App\Models\NsuSincronizacao;
use App\Services\CertificadoPfxService;
use App\Services\Projects\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CatalogController
{
    private function definition(string $catalog): array
    {
        $v = config('catalogs.'.$catalog);
        abort_unless($v, 404);

        return $v;
    }

    public function index(Request $r, string $catalog)
    {
        [$m] = $this->definition($catalog);
        $access = app(ProjectAccess::class);
        $query = $m::query();
        if (in_array($catalog, ['clientes', 'produtos', 'naturezas-operacao'], true)) {
            $query = $access->scopeProjects($query, $r);
        } elseif ($catalog === 'empresas') {
            $projectIds = $r->attributes->get('active_project_id') ? [$r->attributes->get('active_project_id')] : $access->readableIds($r);
            $query->whereHas('projects', fn ($projects) => $projects->whereIn('projects.id', $projectIds));
        }

        return $query->orderBy('id')->paginate(min(100, max(1, (int) $r->query('per_page', 20))));
    }

    public function show(string $catalog, int $id)
    {
        [$m] = $this->definition($catalog);
        $obj = $m::findOrFail($id);
        $access = app(ProjectAccess::class);
        if (in_array($catalog, ['clientes', 'produtos', 'naturezas-operacao'], true)) {
            $access->authorizeProject(request(), (int) $obj->project_id);
        } elseif ($catalog === 'empresas') {
            $access->authorizeCedente(request(), $obj->id);
        }

        return $obj;
    }

    public function save(Request $r, string $catalog, ?int $id = null)
    {
        [$m,$rules] = $this->definition($catalog);
        $data = $r->validate($rules);
        $access = app(ProjectAccess::class);
        $globalCatalog = in_array($catalog, ['municipios', 'aliquotas-icms'], true);
        abort_unless(! $globalCatalog || $r->attributes->get('manage_global_catalogs'), 403, 'Catálogo global restrito à administração fiscal.');
        $projectId = $r->attributes->get('manage_global_catalogs') ? null : $access->activeId($r);
        $projectOwned = in_array($catalog, ['clientes', 'produtos', 'naturezas-operacao'], true);
        if ($catalog === 'empresas') {
            $r->validate(['cnpj' => Rule::unique('cedentes')->ignore($id)]);
        }
        $obj = DB::transaction(function () use ($m, $id, $data, $catalog, $projectOwned, $projectId, $access, $r) {
            $obj = $id ? $m::findOrFail($id) : new $m;
            if ($projectOwned && $id) {
                $access->authorizeProject($r, (int) $obj->project_id, 'write');
            }
            if ($catalog === 'empresas' && $id) {
                $access->authorizeCedente($r, $obj->id, 'write');
            }
            if ($projectOwned) {
                $data['project_id'] = $projectId;
            }
            $obj->fill($data)->save();
            if ($catalog === 'empresas') {
                Fiscal::firstOrCreate(['cedente_id' => $obj->id], ['ambiente_nfse' => 'homologacao']);
                $obj->projects()->syncWithoutDetaching([$projectId]);
            }

            return $obj;
        });

        return response()->json(['data' => $obj], $id ? 200 : 201);
    }

    public function fiscal(Cedente $empresa, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $empresa->id, $r->isMethod('PUT') ? 'write' : 'read');
        $f = $empresa->fiscal;
        if ($r->isMethod('PUT')) {
            $data = $r->validate(['ambiente_nfse' => 'required|in:homologacao,producao', 'codigo_municipio_ibge' => 'required|digits:7|exists:municipios,codigo_ibge', 'opSimpNac' => 'required|in:1,2,3', 'regApTribSN' => 'nullable|in:1,2,3', 'regEspTrib' => 'required|in:0,1,2,3,4,5,6']);
            if ($data['ambiente_nfse'] !== $f->ambiente_nfse) {
                abort_if(NsuSincronizacao::where('cedente_id', $empresa->id)->exists(), 409, 'O ambiente NFS-e não pode mudar após iniciar NSU. Use outro cadastro de empresa para outro ambiente.');
            }
            $f->update($data);
        }

        return ['data' => $f->fresh()];
    }

    public function nfe(Cedente $empresa, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $empresa->id, $r->isMethod('PUT') ? 'write' : 'read');
        if ($r->isMethod('PUT')) {
            $d = $r->validate(['nfe_habilitada' => 'required|boolean', 'ambiente_nfe' => 'required|in:homologacao,producao', 'crt' => 'required|integer|in:1,2,3,4', 'serie' => 'required|integer|between:1,999', 'natureza_operacao_padrao_id' => 'nullable|exists:nfe_naturezas_operacao,id', 'informacoes_complementares' => 'nullable|string|max:5000']);
            $old = $empresa->configuracaoNfe;
            abort_if($old && $old->ambiente_nfe->value !== $d['ambiente_nfe'] && NfeNsuSincronizacao::where('cedente_id', $empresa->id)->exists(), 409, 'Ambiente NF-e bloqueado após iniciar NSU.');
            $c = NfeConfiguracao::updateOrCreate(['cedente_id' => $empresa->id], $d);
            DB::table('nfe_numeracoes')->insertOrIgnore(['cedente_id' => $empresa->id, 'serie' => $d['serie'], 'ambiente' => $d['ambiente_nfe'], 'proximo_numero' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['data' => $empresa->fresh('configuracaoNfe')->configuracaoNfe];
    }

    public function certificado(Cedente $empresa, Request $r)
    {
        app(ProjectAccess::class)->authorizeCedente($r, $empresa->id, 'write');
        $r->validate(['certificado' => 'required|file|max:2048', 'senha' => 'required|string|max:255', 'aceitar_cnpj_divergente' => 'sometimes|boolean']);
        $bytes = file_get_contents($r->file('certificado')->getRealPath());
        $service = app(CertificadoPfxService::class);
        $reading = $service->ler($bytes, $r->input('senha'));
        abort_unless($reading, 422, 'Arquivo PKCS12 ou senha inválidos.');
        $parts = $reading['certificados'];
        $bytes = $reading['conteudo'];
        $meta = $service->informacoes($reading);
        abort_unless($meta, 422, 'Chave privada não corresponde ao certificado.');
        abort_unless($meta['cnpj'] === $empresa->cnpj || $r->boolean('aceitar_cnpj_divergente'), 422, 'CNPJ do certificado diferente ou não identificado. Para aceitar conscientemente, envie aceitar_cnpj_divergente=1.');
        $info = openssl_x509_parse($parts['cert']);
        abort_unless($info && $info['validFrom_time_t'] <= time() && $info['validTo_time_t'] > time(), 422, 'Certificado fora da validade.');
        $path = 'certificates/'.$empresa->id.'/'.Str::uuid().'.pfx';
        abort_unless(Storage::disk('local')->put($path, $bytes), 500, 'Falha ao salvar certificado.');
        chmod(Storage::disk('local')->path($path), 0600);
        try {
            $empresa->fiscal->update(['certificado_path' => $path, 'certificado_senha' => $r->input('senha'), 'certificado_validade' => date('Y-m-d H:i:s', $info['validTo_time_t'])]);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        return ['message' => 'Certificado instalado.', 'validade' => date(DATE_ATOM, $info['validTo_time_t']), 'titular' => $info['subject']['CN'] ?? null];
    }
}
