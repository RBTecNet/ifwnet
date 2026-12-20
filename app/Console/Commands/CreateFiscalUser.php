<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class CreateFiscalUser extends Command
{
    protected $signature = 'fiscal:user:create {name} {email}';

    protected $description = 'Cria um usuário de integração autorizado por projeto';

    public function handle(): int
    {
        $user = User::create([
            'name' => $this->argument('name'),
            'email' => $this->argument('email'),
            'password' => Hash::make(bin2hex(random_bytes(32))),
        ]);
        $key = 'ifw_user_'.bin2hex(random_bytes(32));
        $user->forceFill(['api_key_hash' => hash('sha256', $key)])->save();
        $this->info('Usuário criado: '.$user->id);
        $this->line($key);

        return self::SUCCESS;
    }
}
