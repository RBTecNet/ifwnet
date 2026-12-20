<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class InstallFiscal extends Command
{
    protected $signature = 'fiscal:install {--rotate-key : Revoga tokens e substitui a chave da instalação}';

    protected $description = 'Instala o banco próprio da API e gera a chave de acesso uma única vez';

    public function handle(): int
    {
        $environmentFile = app()->environmentPath().'/.env';
        if (! is_file($environmentFile)) {
            copy(base_path('.env.example'), $environmentFile);
            $this->warn('.env criado. Configure o banco e execute novamente.');

            return self::FAILURE;
        }
        if (! config('app.key')) {
            $this->call('key:generate', ['--force' => true]);
            $this->warn('APP_KEY criada. Execute fiscal:install novamente.');

            return self::FAILURE;
        }
        if (config('database.default') === 'sqlite') {
            $p = config('database.connections.sqlite.database');
            if ($p !== ':memory:' && ! file_exists($p)) {
                touch($p);
            }
        }
        $this->call('migrate', ['--force' => true]);
        $u = User::firstOrCreate(['email' => 'installation@localhost'], ['name' => 'Instalação API Fiscal', 'password' => Hash::make(bin2hex(random_bytes(32)))]);
        if ($u->api_key_hash && ! $this->option('rotate-key')) {
            $this->info('Instalação já configurada. A chave existente foi preservada.');

            return self::SUCCESS;
        }
        $key = 'ifw_'.bin2hex(random_bytes(32));
        DB::transaction(function () use ($u, $key) {
            $u->forceFill(['api_key_hash' => hash('sha256', $key)])->save();
            $u->tokens()->delete();
        });
        $this->info('Guarde a chave abaixo. Ela não será exibida novamente:');
        $this->line($key);

        return self::SUCCESS;
    }
}
