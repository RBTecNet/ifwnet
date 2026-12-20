<?php

namespace App\Http\Middleware;

use App\Services\Projects\ProjectAccess as ProjectAuthorization;
use Closure;
use Illuminate\Http\Request;

class ProjectAccess
{
    public function handle(Request $request, Closure $next)
    {
        $access = app(ProjectAuthorization::class);
        $access->setRequestContext($request, $access->permissionsFor($request));

        return $next($request);
    }
}
