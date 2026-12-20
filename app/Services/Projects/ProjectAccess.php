<?php

namespace App\Services\Projects;

use App\Models\Cedente;
use App\Models\ProjectApiKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ProjectAccess
{
    public function readableIds(Request $request): array
    {
        return $request->attributes->get('project_read_ids', []);
    }

    public function writableIds(Request $request): array
    {
        return $request->attributes->get('project_write_ids', []);
    }

    public function activeId(Request $request): int
    {
        $id = $request->attributes->get('active_project_id');
        abort_unless($id, 403, 'Selecione um projeto autorizado.');

        return $id;
    }

    public function authorizeProject(Request $request, int $projectId, string $permission = 'read'): void
    {
        $active = $request->attributes->get('active_project_id');
        if ($active) {
            abort_unless((int) $active === $projectId, 404);

            return;
        }
        $allowed = $permission === 'write' ? $this->writableIds($request) : $this->readableIds($request);
        abort_unless(in_array($projectId, $allowed, true), 404);
    }

    public function authorizeCedente(Request $request, int $cedenteId, string $permission = 'read'): void
    {
        $projectIds = $permission === 'write' ? [$this->activeId($request)] : ($request->attributes->get('active_project_id') ? [$request->attributes->get('active_project_id')] : $this->readableIds($request));
        abort_unless(Cedente::query()->whereKey($cedenteId)->whereHas('projects', fn ($query) => $query->whereIn('projects.id', $projectIds))->exists(), 404);
    }

    public function authorizeFiscalRecord(Request $request, int $projectId, int $cedenteId, string $permission = 'read'): void
    {
        $this->authorizeProject($request, $projectId, $permission);
        abort_unless(Cedente::query()->whereKey($cedenteId)->whereHas('projects', fn ($projects) => $projects->where('projects.id', $projectId))->exists(), 404);
    }

    public function scopeFiscalRecords(Builder $query, Request $request): Builder
    {
        $this->scopeProjects($query, $request);
        $projectIds = $request->attributes->get('active_project_id') ? [$request->attributes->get('active_project_id')] : $this->readableIds($request);

        $projectColumn = $query->getModel()->qualifyColumn('project_id');

        return $query->whereHas('cedente.projects', fn ($projects) => $projects->whereColumn('projects.id', $projectColumn)->whereIn('projects.id', $projectIds));
    }

    public function scopeProjects(Builder $query, Request $request): Builder
    {
        $active = $request->attributes->get('active_project_id');

        return $query->whereIn('project_id', $active ? [$active] : $this->readableIds($request));
    }

    public function permissionsFor(Request $request): array
    {
        $token = $request->user()?->currentAccessToken();
        abort_unless($token, 401);
        $tokenName = (string) ($token->name ?? '');

        if (preg_match('/^project-api-key:(\d+)$/', $tokenName, $matches)) {
            $key = ProjectApiKey::query()->with('project')->whereKey((int) $matches[1])->where('user_id', $request->user()->id)->whereNull('revoked_at')->first();
            abort_unless($key && $key->project->ativo, 401, 'Credencial de projeto revogada ou inativa.');
            $abilities = $token->abilities ?? [];
            $permissions = array_values(array_filter($key->permissions, fn ($permission) => in_array('project:'.$key->project_id.':'.$permission, $abilities, true)));
            if (in_array('write', $permissions, true)) {
                $permissions[] = 'read';
            }

            return [$key->project_id => array_values(array_intersect($permissions, ['read', 'write']))];
        }

        $abilities = $token->abilities ?? [];
        abort_if(in_array('*', $abilities, true), 403, 'Token antigo sem escopo de projeto. Emita um novo token.');

        $grants = $request->user()->projects()
            ->where('projects.ativo', true)
            ->get(['projects.id', 'project_user.role']);
        $permissions = [];
        foreach ($grants as $grant) {
            $read = 'project:'.$grant->id.':read';
            $write = 'project:'.$grant->id.':write';
            if (in_array($read, $abilities, true)) {
                $permissions[$grant->id] = ['read'];
                if ($grant->role === 'operator' && in_array($write, $abilities, true)) {
                    $permissions[$grant->id][] = 'write';
                }
            }
        }

        return $permissions;
    }

    public function setRequestContext(Request $request, array $permissions): void
    {
        $readIds = array_map('intval', array_keys(array_filter($permissions, fn ($values) => in_array('read', $values, true))));
        $writeIds = array_map('intval', array_keys(array_filter($permissions, fn ($values) => in_array('write', $values, true))));
        $selected = $request->header('X-Project-ID');
        $abilities = $request->user()->currentAccessToken()->abilities ?? [];

        if ($this->isGlobalWhatsAppRoute($request)) {
            abort_unless(in_array('catalogs:manage', $abilities, true), 403, 'Somente a administração fiscal pode gerenciar a sessão global do WhatsApp.');
            $request->attributes->set('manage_global_catalogs', true);
            $request->attributes->set('project_read_ids', $readIds);
            $request->attributes->set('project_write_ids', $writeIds);

            return;
        }

        if ($request->isMethodSafe() && $this->isGlobalCatalogRoute($request)
            || ! $request->isMethodSafe() && $this->isGlobalCatalogRoute($request) && in_array('catalogs:manage', $abilities, true)) {
            if (! $request->isMethodSafe()) {
                abort_unless(in_array('catalogs:manage', $abilities, true), 403, 'Somente a administração fiscal pode alterar catálogos globais.');
            }
            $request->attributes->set('manage_global_catalogs', true);
            $request->attributes->set('project_read_ids', $readIds);
            $request->attributes->set('project_write_ids', $writeIds);

            return;
        }

        if ($request->isMethod('DELETE') && $request->is('api/v1/auth/token')) {
            $request->attributes->set('project_read_ids', $readIds);
            $request->attributes->set('project_write_ids', $writeIds);

            return;
        }

        abort_unless($request->isMethodSafe() ? $readIds !== [] : $writeIds !== [], 403, 'Usuário sem permissão para esta operação fiscal.');

        if ($selected !== null) {
            abort_unless(ctype_digit((string) $selected), 422, 'X-Project-ID inválido.');
            $selected = (int) $selected;
            $this->assertAllowedSelection($selected, $request->isMethodSafe() ? $readIds : $writeIds);
        } elseif (! $request->isMethodSafe()) {
            abort_unless(count($writeIds) === 1, count($writeIds) ? 422 : 403, 'Informe X-Project-ID para selecionar um projeto autorizado.');
            $selected = $writeIds[0];
        }

        $request->attributes->set('project_read_ids', $readIds);
        $request->attributes->set('project_write_ids', $writeIds);
        $request->attributes->set('active_project_id', $selected);
    }

    private function assertAllowedSelection(int $projectId, array $allowed): void
    {
        abort_unless(in_array($projectId, $allowed, true), 404);
    }

    private function isGlobalCatalogRoute(Request $request): bool
    {
        return $request->is('api/v1/catalogos/municipios', 'api/v1/catalogos/municipios/*', 'api/v1/catalogos/aliquotas-icms', 'api/v1/catalogos/aliquotas-icms/*');
    }

    private function isGlobalWhatsAppRoute(Request $request): bool
    {
        return $request->is('api/v1/whatsapp/status', 'api/v1/whatsapp/qr', 'api/v1/whatsapp/conectar', 'api/v1/whatsapp/mensagens');
    }
}
