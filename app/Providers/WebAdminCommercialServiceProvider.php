<?php

namespace App\Providers;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class WebAdminCommercialServiceProvider extends ServiceProvider
{
    private const ROUTES = [
        'POST|api/v1/admin/customer/{customer}/pin/reset',
        'GET|api/v1/admin/customer-offerings',
        'POST|api/v1/admin/customer-offerings',
        'GET|api/v1/admin/customer-offerings/{id}',
        'PUT|api/v1/admin/customer-offerings/{id}',
        'PATCH|api/v1/admin/customer-offerings/{id}',
        'POST|api/v1/admin/customer-offerings/{id}',
        'DELETE|api/v1/admin/customer-offerings/{id}',

        'GET|api/v1/admin/hero-slides',
        'POST|api/v1/admin/hero-slides',
        'POST|api/v1/admin/hero-slides/reorder',
        'GET|api/v1/admin/hero-slides/settings',
        'PUT|api/v1/admin/hero-slides/settings',
        'GET|api/v1/admin/hero-slides/{id}',
        'PUT|api/v1/admin/hero-slides/{id}',
        'PATCH|api/v1/admin/hero-slides/{id}',
        'POST|api/v1/admin/hero-slides/{id}',
        'DELETE|api/v1/admin/hero-slides/{id}',

        'GET|api/v1/admin/popular-merchants',
        'POST|api/v1/admin/popular-merchants',
        'POST|api/v1/admin/popular-merchants/reorder',
        'GET|api/v1/admin/popular-merchants/{id}',
        'PUT|api/v1/admin/popular-merchants/{id}',
        'PATCH|api/v1/admin/popular-merchants/{id}',
        'DELETE|api/v1/admin/popular-merchants/{id}',

        'GET|api/v1/admin/newsletter/campaigns',
        'POST|api/v1/admin/newsletter/campaigns',
        'GET|api/v1/admin/newsletter/campaigns/{id}',
        'PUT|api/v1/admin/newsletter/campaigns/{id}',
        'DELETE|api/v1/admin/newsletter/campaigns/{id}',
        'POST|api/v1/admin/newsletter/campaigns/{id}/cancel',
        'GET|api/v1/admin/newsletter/campaigns/{id}/preview',
        'GET|api/v1/admin/newsletter/subscribers',
        'GET|api/v1/admin/newsletter/subscribers/{id}',
        'POST|api/v1/admin/newsletter/subscribers/{id}/resubscribe',
        'POST|api/v1/admin/newsletter/subscribers/{id}/unsubscribe',
        'GET|api/v1/admin/newsletter/summary',
    ];

    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $this->registerRoutes();
    }

    private function registerRoutes(): void
    {
        $router = $this->app['router'];

        foreach (self::ROUTES as $signature) {
            [$method, $uri] = explode('|', $signature, 2);

            foreach ($router->getRoutes()->getRoutes() as $route) {
                if (
                    in_array($method, $route->methods(), true) &&
                    trim($route->uri(), '/') === trim($uri, '/')
                ) {
                    Log::warning('WebAdminCommercialServiceProvider skipped colliding route', [
                        'method' => $method,
                        'uri' => $uri,
                        'existing_action' => $route->getActionName(),
                    ]);

                    return;
                }
            }
        }

        $router
            ->middleware('api')
            ->prefix('api')
            ->group(base_path('routes/web_admin_commercial.php'));

        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    }
}
