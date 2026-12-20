<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\ProjectApiKey;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ManageFiscalProjectKey extends Command
{
    protected $signature = 'fiscal:project:key {project?} {name?} {--user=} {--permission=*} {--revoke=}';

    protected $description = 'Emite ou revoga uma credencial de integração vinculada a um projeto';

    public function handle(): int
    {
        if ($this->option('revoke')) {
            $key = ProjectApiKey::findOrFail($this->option('revoke'));
            DB::transaction(function () use ($key) {
                $key->update(['revoked_at' => now()]);
                $key->user->tokens()->where('name', 'project-api-key:'.$key->id)->delete();
            });
            $this->info('Credencial revogada.');

            return self::SUCCESS;
        }

        $project = Project::findOrFail($this->argument('project'));
        $user = $this->option('user') ? User::findOrFail($this->option('user')) : User::where('email', 'installation@localhost')->firstOrFail();
        $permissions = $this->option('permission') ?: ['read', 'write'];
        if ($permissions === [] || array_diff($permissions, ['read', 'write']) !== []) {
            $this->error('Permissões aceitas: read e write.');

            return self::FAILURE;
        }
        if (in_array('write', $permissions, true)) {
            $permissions[] = 'read';
        }
        $key = 'ifw_proj_'.bin2hex(random_bytes(32));
        ProjectApiKey::create([
            'project_id' => $project->id,
            'user_id' => $user->id,
            'name' => $this->argument('name'),
            'key_hash' => hash('sha256', $key),
            'permissions' => array_values(array_unique($permissions)),
        ]);
        $this->line($key);

        return self::SUCCESS;
    }
}
