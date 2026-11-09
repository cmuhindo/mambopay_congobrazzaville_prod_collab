<?php

namespace App\Http\Middleware;

use App\Support\AdminApiAuthorizer;
use Closure;
use Illuminate\Http\Request;

class SanctumActive
{
    public function handle(Request $request, Closure $next)
    {
        if (! AdminApiAuthorizer::isActive($request->user())) {
            return response()->json(['message' => 'Account inactive'], 403);
        }

        return $next($request);
    }
}
