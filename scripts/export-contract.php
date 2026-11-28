<?php

use App\Enums\UnidadeMedida;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$out = [];
foreach (config('catalogs') as $name => [$model,$fields]) {
    foreach ($fields as $key => $rule) {
        if (is_array($rule)) {
            $fields[$key] = implode('|', array_map(fn ($r) => is_string($r) ? $r : ('enum:'.implode(',', array_map(fn ($e) => $e->value, UnidadeMedida::cases()))), $rule));
        }
    }
    $out[$name] = $fields;
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
