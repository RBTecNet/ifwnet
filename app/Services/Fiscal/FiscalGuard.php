<?php

namespace App\Services\Fiscal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FiscalGuard
{
    public function acquire(): ?string
    {
        $owner = (string) Str::uuid();
        $inserted = DB::table('fiscal_guards')->insertOrIgnore([
            'resource' => 'installation',
            'owner' => $owner,
            'created_at' => now(),
        ]);

        return $inserted === 1 ? $owner : null;
    }

    public function release(string $owner): bool
    {
        return DB::table('fiscal_guards')->where('resource', 'installation')->where('owner', $owner)->delete() === 1;
    }
}
