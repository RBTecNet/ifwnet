<?php

use App\Http\Middleware\FiscalOperation;
use App\Http\Middleware\ProjectAccess;
use App\NotaFiscal\Exceptions\NfeNaoPodeSerEmitidaException;
use App\NotaNacional\Exceptions\NfseHttpException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $m): void {
        $m->alias(['fiscal.operation' => FiscalOperation::class, 'project.access' => ProjectAccess::class]);
    })
    ->withExceptions(function (Exceptions $e): void {
        $e->shouldRenderJsonWhen(fn (Request $r, Throwable $t) => true);
        $e->dontFlash(['api_key', 'client_id', 'client_secret', 'password', 'certificado_senha', 'senha', 'certificado']);
        $e->render(function (NfeNaoPodeSerEmitidaException $e) {
            return response()->json(['message' => $e->getMessage(), 'pendencias' => $e->pendencias], 422);
        });
        $e->render(function (NfseHttpException $e) {
            return response()->json(['message' => $e->getMessage(), 'upstream_status' => $e->statusHttp()], 502);
        });
        $e->render(function (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        });
        $e->render(function (RuntimeException $e) {
            if ($e instanceof QueryException) {
                return null;
            }
            if (str_starts_with(get_class($e), 'App\\') || str_contains($e->getFile(), DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Nota')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return null;
        });
    })->create();
