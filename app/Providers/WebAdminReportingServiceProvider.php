<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Stage 36.1 Web Admin eVoucher reporting, registered additively.
 *
 * Must be listed after RouteServiceProvider so routes/api.php is already
 * loaded when the collision check runs.
 */
class WebAdminReportingServiceProvider extends ServiceProvider
{
    /**
     * @var list<array{0: string, 1: string}>
     */
    public const ROUTES = [
        ['GET', 'api/v1/admin/evoucher/dashboard'],
        ['GET', 'api/v1/admin/evoucher/activity'],
    ];

    public function boot(): void
    {
        RateLimiter::for('web-admin-reporting', fn (Request $request) => Limit::perMinute(
            (int) config('web_admin_reporting.throttle_per_minute', 60)
        )->by('web-admin-reporting:'.($request->user()?->getKey() ?? $request->ip())));

        if (! config('web_admin_reporting.enabled') || $this->app->routesAreCached()) {
            return;
        }

        self::registerRoutes($this->app['router'], (bool) config('web_admin_reporting.allow_route_override'));
    }

    /**
     * Register the Stage 36.1 routes unless an existing route already owns one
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
            Log::warning('Stage 36.1 web admin reporting routes were not registered: paths already in use.', [
                'paths' => $collisions,
            ]);

            return false;
        }

        $router->middleware('api')->prefix('api')->group(base_path('routes/web_admin_reporting.php'));
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();

        return true;
    }
}
