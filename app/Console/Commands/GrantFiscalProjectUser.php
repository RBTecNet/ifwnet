<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GrantFiscalProjectUser extends Command
{
    protected $signature = 'fiscal:project:grant-user {project} {user} {role=reader}';

    protected $description = 'Concede acesso de leitura ou operação de um projeto a um usuário';

    public function handle(): int
    {
        $project = Project::findOrFail($this->argument('project'));
        $user = User::findOrFail($this->argument('user'));
        $role = $this->argument('role');
        if ($role === 'revoke') {
            $project->users()->detach($user->id);
            $this->info('Acesso removido.');

            return self::SUCCESS;
        }
        if (! in_array($role, ['reader', 'operator'], true)) {
            $this->error('Perfil deve ser reader, operator ou revoke.');

            return self::FAILURE;
        }
        DB::table('project_user')->updateOrInsert(
            ['project_id' => $project->id, 'user_id' => $user->id],
            ['role' => $role, 'updated_at' => now(), 'created_at' => now()],
        );
        $this->info('Acesso concedido.');

        return self::SUCCESS;
    }
}
