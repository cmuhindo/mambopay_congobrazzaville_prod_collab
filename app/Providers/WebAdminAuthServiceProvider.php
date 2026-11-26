<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Stage 36 Web Admin API authentication, registered additively.
 *
 * Must be listed after RouteServiceProvider so routes/api.php is already
 * loaded when the collision check runs. GET /api/user is intentionally absent:
 * the existing auth:sanctum route is reused.
 */
class WebAdminAuthServiceProvider extends ServiceProvider
{
    /**
     * @var list<array{0: string, 1: string}>
     */
    public const ROUTES = [
        ['POST', 'api/v1/auth/login'],
        ['POST', 'api/logout'],
        ['GET', 'api/v1/me/capabilities'],
    ];

    /**
     * @var list<array{0: string, 1: string}>
     */
    public const MANAGEMENT_ROUTES = [
        ['GET', 'api/v1/users'],
        ['GET', 'api/v1/users/{id}'],
        ['POST', 'api/v1/users'],
        ['PUT', 'api/v1/users/{id}'],
        ['PUT', 'api/v1/users/{id}/status'],
        ['POST', 'api/v1/users/{id}/password/reset'],
        ['GET', 'api/v1/roles/catalog'],
        ['GET', 'api/v1/roles'],
        ['POST', 'api/v1/roles'],
        ['GET', 'api/v1/roles/{id}'],
        ['PUT', 'api/v1/roles/{id}'],
        ['PUT', 'api/v1/roles/{id}/capabilities'],
        ['DELETE', 'api/v1/roles/{id}'],
        ['GET', 'api/v1/settings'],
        ['PUT', 'api/v1/settings'],
    ];

    public function boot(): void
    {
        RateLimiter::for('web-admin-login', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(5)->by('web-admin-login:'.$email.'|'.$request->ip());
        });

        if (! config('web_admin_auth.enabled') || $this->app->routesAreCached()) {
            return;
        }

        self::registerRoutes($this->app['router'], (bool) config('web_admin_auth.allow_route_override'));
    }

    /**
     * Register the Stage 36 routes unless an existing route already owns one
     * of the paths and overriding has not been explicitly allowed.
     */
    public static function registerRoutes(Router $router, bool $allowOverride = false): bool
    {
        $existing = $router->getRoutes()->getRoutesByMethod();
        $collisions = [];
        foreach (self::ROUTES as [$method, $uri]) {
            if (isset($existing[$method][$uri])) {
                $collisions[] = $method.' '.$uri;
            }
        }

        if ($collisions !== [] && ! $allowOverride) {
            Log::warning('Stage 36 web admin auth routes were not registered: paths already in use.', [
                'paths' => $collisions,
            ]);

            return false;
        }

        $router->middleware('api')->prefix('api')->group(base_path('routes/web_admin_auth.php'));
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();

        // Check management collisions separately: they must never suppress
        // the already-registered login/logout/capabilities routes.
        $existing = $router->getRoutes()->getRoutesByMethod();
        $managementCollisions = [];

        foreach (self::MANAGEMENT_ROUTES as [$method, $uri]) {
            if (isset($existing[$method][$uri])) {
                $managementCollisions[] = $method.' '.$uri;
            }
        }

        if ($managementCollisions !== [] && ! $allowOverride) {
            Log::warning('Web admin management routes were not registered: paths already in use.', [
                'paths' => $managementCollisions,
            ]);

            return true;
        }

        $router->middleware('api')->prefix('api')->group(
            base_path('routes/web_admin_management.php')
        );
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();

        return true;
    }
}
