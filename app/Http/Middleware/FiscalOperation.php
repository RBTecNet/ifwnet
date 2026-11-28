<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Durable idempotency: ambiguous remote failures are retained for manual reconciliation. */
class FiscalOperation
{
    public function handle(Request $r, Closure $next)
    {
        $key = $r->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[A-Za-z0-9_.:-]{8,100}$/D', $key), 422, 'Envie Idempotency-Key com 8 a 100 caracteres (letras, números, _ . : -).');
        $scope = $r->user()->id.':'.$r->method().':'.$r->path();
        $body = $r->except('certificado');
        if ($r->hasFile('certificado')) {
            $body['certificado_sha256'] = hash_file('sha256', $r->file('certificado')->getRealPath());
        }
        $hash = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
        // Serialize fiscal operations per installation, including configuration and sequences.
        $lock = Cache::lock('fiscal-installation-'.$r->user()->id, config('fiscal.lock_seconds'));
        abort_unless($lock->get(), 409, 'Outra operação fiscal está em andamento.');
        try {
            $op = DB::table('api_operations')->where(compact('scope', 'key'))->first();
            if ($op) {
                abort_unless(hash_equals($op->hash, $hash), 409, 'Chave de idempotência já utilizada com outro conteúdo.');
                abort_unless($op->state === 'complete', 409, 'Operação pendente de reconciliação. Consulte o documento e o endpoint de operações antes de tentar novamente.');

                return response($op->response, $op->status)->header('Content-Type', 'application/json')->header('Idempotency-Replayed', 'true');
            }
            $id = DB::table('api_operations')->insertGetId(['scope' => $scope, 'key' => $key, 'hash' => $hash, 'created_at' => now(), 'updated_at' => now()]);
            try {
                $response = $next($r);
            } catch (ValidationException|ModelNotFoundException $e) {
                DB::table('api_operations')->where('id', $id)->delete();
                throw $e;
            } catch (\Throwable $e) {
                $response = app(ExceptionHandler::class)->render($r, $e);
                if ($response->getStatusCode() >= 500) {
                    report($e);
                }
            }
            if ($response->getStatusCode() < 500) {
                DB::table('api_operations')->where('id', $id)->update(['state' => 'complete', 'status' => $response->getStatusCode(), 'response' => $response->getContent(), 'updated_at' => now()]);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }
}
