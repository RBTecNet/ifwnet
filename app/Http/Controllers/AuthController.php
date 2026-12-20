<?php

namespace App\Http\Controllers;

use App\Models\ProjectApiKey;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthController
{
    public function token(Request $r)
    {
        $data = $r->validate(['api_key' => 'required|string|max:200']);
        $hash = hash('sha256', $data['api_key']);
        $projectKey = ProjectApiKey::with('user')->where('key_hash', $hash)->whereNull('revoked_at')->whereHas('project', fn ($query) => $query->where('ativo', true))->first();
        $user = $projectKey?->user ?? User::where('api_key_hash', $hash)->first();
        abort_unless($user, 401, 'Chave de API inválida.');
        if ($projectKey) {
            abort_unless($projectKey->permissions && count(array_diff($projectKey->permissions, ['read', 'write'])) === 0, 403, 'Permissões da credencial inválidas.');
            if (in_array('write', $projectKey->permissions, true) && ! in_array('read', $projectKey->permissions, true)) {
                $projectKey->permissions[] = 'read';
            }
        }
        $abilities = $projectKey
            ? collect($projectKey->permissions)->map(fn ($permission) => 'project:'.$projectKey->project_id.':'.$permission)->all()
            : $this->userAbilities($user);
        $expires = now()->addMinutes(config('fiscal.token_minutes'));
        $name = $projectKey ? 'project-api-key:'.$projectKey->id : 'fiscal-api';
        $token = $user->createToken($name, $abilities, $expires);
        if ($projectKey) {
            $projectKey->forceFill(['updated_at' => now()])->save();
        }

        return response()->json(['token_type' => 'Bearer', 'access_token' => $token->plainTextToken, 'expires_at' => $expires->toIso8601String()]);
    }

    private function userAbilities(User $user): array
    {
        if ($user->email === 'installation@localhost') {
            return ['projects:manage', 'catalogs:manage'];
        }

        return DB::table('project_user')
            ->join('projects', 'projects.id', '=', 'project_user.project_id')
            ->where('project_user.user_id', $user->id)
            ->where('projects.ativo', true)
            ->orderBy('project_user.project_id')
            ->get(['project_user.project_id', 'project_user.role'])
            ->flatMap(fn ($grant) => $grant->role === 'reader'
                ? ['project:'.$grant->project_id.':read']
                : ['project:'.$grant->project_id.':read', 'project:'.$grant->project_id.':write'])
            ->all();
    }

    public function revoke(Request $r)
    {
        $r->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Token revogado.']);
    }
}
