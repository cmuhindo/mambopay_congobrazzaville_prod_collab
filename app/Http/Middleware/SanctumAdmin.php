<?php

namespace App\Http\Middleware;

use App\Support\AdminApiAuthorizer;
use Closure;
use Illuminate\Http\Request;

class SanctumAdmin
{
    public function handle(Request $request, Closure $next)
    {
        if (! AdminApiAuthorizer::isActiveAdmin($request->user())) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return $next($request);
    }
}
