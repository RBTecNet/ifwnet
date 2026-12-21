<?php

namespace App\Http\Middleware;

use App\NotaNacional\Exceptions\NfseRejeitadaException;
use App\Services\Fiscal\FiscalGuard;
use App\Services\Projects\ProjectAccess;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Durable idempotency: ambiguous remote failures are retained for manual reconciliation. */
class FiscalOperation
{
    public function handle(Request $r, Closure $next)
    {
        $key = $r->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[A-Za-z0-9_.:-]{8,100}$/D', $key), 422, 'Envie Idempotency-Key com 8 a 100 caracteres (letras, números, _ . : -).');
        $projectId = $r->attributes->get('manage_global_catalogs') ? null : app(ProjectAccess::class)->activeId($r);
        $scope = ($projectId ?? 'global').':'.$r->method().':'.$r->path();
        $body = $r->except('certificado');
        if ($r->hasFile('arquivo') && $r->file('arquivo') instanceof UploadedFile) {
            $body['arquivo'] = hash_file('sha256', $r->file('arquivo')->getRealPath());
        }
        if ($r->hasFile('certificado')) {
            $body['certificado_sha256'] = hash_file('sha256', $r->file('certificado')->getRealPath());
        }
        $hash = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
        $resource = FiscalGuard::resolveFromRequest($r);
        // The cache lock also protects transition from installations running older code.
        $lock = Cache::lock('fiscal-guard-'.$resource, config('fiscal.lock_seconds'));
        abort_unless($lock->get(), 409, 'Outra operação fiscal está em andamento.');
        $owner = null;
        $retainGuard = true;
        try {
            $owner = app(FiscalGuard::class)->acquire($resource);
            abort_unless($owner, 409, 'Operação fiscal em andamento ou pendente de conferência.');
            $op = DB::table('api_operations')->where(['project_id' => $projectId, 'scope' => $scope, 'key' => $key])->first();
            if ($op) {
                $retainGuard = false;
                abort_unless(hash_equals($op->hash, $hash), 409, 'Chave de idempotência já utilizada com outro conteúdo.');
                abort_unless($op->state === 'complete', 409, 'Operação pendente de reconciliação. Consulte o documento e o endpoint de operações antes de tentar novamente.');

                return response($op->response, $op->status)->header('Content-Type', 'application/json')->header('Idempotency-Replayed', 'true');
            }
            $id = DB::table('api_operations')->insertGetId(['project_id' => $projectId, 'scope' => $scope, 'key' => $key, 'hash' => $hash, 'created_at' => now(), 'updated_at' => now()]);
            $completedNormally = false;
            try {
                $response = $next($r);
                $exception = $response->exception ?? null;
                $completedNormally = $exception === null
                    || $exception instanceof ValidationException
                    || $exception instanceof ModelNotFoundException
                    || $exception instanceof NfseRejeitadaException
                    || ($exception instanceof HttpException && $exception->getStatusCode() < 500);
            } catch (ValidationException|ModelNotFoundException $e) {
                DB::table('api_operations')->where('id', $id)->delete();
                $retainGuard = false;
                throw $e;
            } catch (\Throwable $e) {
                $response = app(ExceptionHandler::class)->render($r, $e);
                if ($response->getStatusCode() >= 500) {
                    report($e);
                }
            }
            if ($completedNormally && $response->getStatusCode() < 500) {
                DB::table('api_operations')->where('id', $id)->update(['state' => 'complete', 'status' => $response->getStatusCode(), 'response' => $response->getContent(), 'updated_at' => now()]);
                $retainGuard = false;
            }

            return $response;
        } finally {
            if ($owner && ! $retainGuard) {
                app(FiscalGuard::class)->release($owner, $resource);
            }
            $lock->release();
        }
    }
}
