<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OperationController
{
    public function index(Request $r)
    {
        return DB::table('api_operations')->where('scope', 'like', $r->user()->id.':%')->select('id', 'scope', 'key', 'state', 'status', 'created_at', 'updated_at')->orderByDesc('id')->paginate(20);
    }
}
