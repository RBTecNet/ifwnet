<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class ManageFiscalUserKey extends Command
{
    protected $signature = 'fiscal:user:key {user} {--revoke}';

    protected $description = 'Emite, rotaciona ou revoga a chave de acesso de um usuário';

    public function handle(): int
    {
        $user = User::findOrFail($this->argument('user'));
        if ($this->option('revoke')) {
            $user->forceFill(['api_key_hash' => null])->save();
            $user->tokens()->delete();
            $this->info('Chave e tokens do usuário revogados.');

            return self::SUCCESS;
        }

        $key = 'ifw_user_'.bin2hex(random_bytes(32));
        $user->forceFill(['api_key_hash' => hash('sha256', $key)])->save();
        $user->tokens()->delete();
        $this->line($key);

        return self::SUCCESS;
    }
}
