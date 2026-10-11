<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authentication boundary for the Web Individual Customer purchase adapter.
 *
 * Web customer bearer tokens are authenticated by the existing
 * AuthenticateWebCustomerToken middleware. This adapter deliberately does
 * not introduce or depend on a separate "customer" auth guard.
 *
 * Existing mobile/App purchase routes are not changed by this middleware.
 */
class AuthenticateCustomerPurchaseAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        return app(AuthenticateWebCustomerToken::class)->handle(
            $request,
            $next
        );
    }
}
