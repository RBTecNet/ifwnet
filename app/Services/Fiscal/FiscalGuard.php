<?php

namespace App\Services\Fiscal;

use App\Models\Cedente;
use App\Models\Nfe;
use App\Models\NfeRecebida;
use App\Models\Nfse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FiscalGuard
{
    public const GLOBAL = 'installation:global';

    public const FALLBACK = 'installation';

    public function acquire(string $resource = self::FALLBACK): ?string
    {
        $owner = (string) Str::uuid();
        $inserted = DB::table('fiscal_guards')->insertOrIgnore([
            'resource' => $resource,
            'owner' => $owner,
            'created_at' => now(),
        ]);

        return $inserted === 1 ? $owner : null;
    }

    public function release(string $owner, string $resource = self::FALLBACK): bool
    {
        return DB::table('fiscal_guards')->where('resource', $resource)->where('owner', $owner)->delete() === 1;
    }

    public static function forCedente(int $cedenteId): string
    {
        return 'cedente:'.$cedenteId;
    }

    public static function resolveFromRequest(Request $request): string
    {
        if ($request->attributes->get('manage_global_catalogs')) {
            return self::GLOBAL;
        }

        foreach (['empresa', 'nfe', 'nfce', 'nfse', 'recebida'] as $param) {
            $value = $request->route($param);
            if ($value instanceof Cedente) {
                return self::forCedente((int) $value->id);
            }
            if ($value instanceof Nfe || $value instanceof Nfse || $value instanceof NfeRecebida) {
                return self::forCedente((int) $value->cedente_id);
            }
        }

        $empresaId = $request->input('empresa_id');
        if (is_numeric($empresaId) && (int) $empresaId > 0) {
            return self::forCedente((int) $empresaId);
        }

        return self::FALLBACK;
    }
}
