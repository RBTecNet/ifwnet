<?php

use App\Services\Fiscal\FiscalGuard;
use Illuminate\Contracts\Console\Kernel;

if (getenv('APP_ENV') !== 'testing'
    || ! str_starts_with((string) getenv('DB_DATABASE'), sys_get_temp_dir().'/ifw-test-')) {
    exit(1);
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$owner = $app->make(FiscalGuard::class)->acquire();
if ($owner === null) {
    echo 'ocupado';
    exit(0);
}

echo 'adquirido';
