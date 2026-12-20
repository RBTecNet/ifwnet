<?php

namespace App\Http\Controllers;

use App\Services\Projects\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OperationController
{
    public function index(Request $r)
    {
        $projectIds = $r->attributes->get('active_project_id') ? [$r->attributes->get('active_project_id')] : app(ProjectAccess::class)->readableIds($r);

        return DB::table('api_operations')->whereIn('project_id', $projectIds)->select('id', 'project_id', 'scope', 'key', 'state', 'status', 'created_at', 'updated_at')->orderByDesc('id')->paginate(20);
    }
}
