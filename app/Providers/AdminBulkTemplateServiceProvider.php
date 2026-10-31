<?php

namespace App\Providers;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the admin bulk-template routes without replacing routes/api.php.
 *
 * When routes are cached, Laravel skips service-provider route loading.
 * Staging must rebuild or clear the route cache after this provider is added.
 * If GET api/v1/bulk-template is already registered, this provider does nothing.
 */
class AdminBulkTemplateServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        self::registerRoutes($this->app['router']);
    }

    public static function registerRoutes(Router $router): bool
    {
        $existing = $router->getRoutes()->getRoutesByMethod();
        if (isset($existing['GET']['api/v1/bulk-template'])) {
            return false;
        }

        $router->middleware('api')->prefix('api')->group(
            base_path('routes/admin_bulk_template.php')
        );
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();

        return true;
    }
}
