<?php

namespace App\Providers;

use App\Services\WebCustomerAuth\Delivery\UnavailableWebOtpDelivery;
use App\Services\WebCustomerAuth\Delivery\WebOtpDelivery;
use App\Services\WebCustomerAuth\WebCustomerMsisdn;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Stage 34 Web customer authentication, registered additively.
 *
 * Must be listed after RouteServiceProvider so routes/api.php is already
 * loaded when the collision check runs.
 */
class WebCustomerAuthServiceProvider extends ServiceProvider
{
    /**
     * @var list<array{0: string, 1: string}>
     */
    public const ROUTES = [
        ['POST', 'api/v1/customer/auth/login'],
        ['GET', 'api/v1/customer/auth/me'],
        ['POST', 'api/v1/customer/auth/logout'],
        ['POST', 'api/v1/customer/auth/enroll/request'],
        ['POST', 'api/v1/customer/auth/enroll/verify'],
        ['POST', 'api/v1/customer/auth/enroll/complete'],
        ['POST', 'api/v1/customer/auth/pin/change'],
        ['POST', 'api/v1/customer/auth/pin/forgot/request'],
        ['POST', 'api/v1/customer/auth/pin/reset'],
    ];

    public function register(): void
    {
        // No Web OTP provider is approved yet, so delivery fails closed (503).
        $this->app->bind(WebOtpDelivery::class, UnavailableWebOtpDelivery::class);
    }

    public function boot(): void
    {
        $this->defineRateLimiters();

        if (! config('web_customer_auth.enabled') || $this->app->routesAreCached()) {
            return;
        }

        self::registerRoutes($this->app['router'], (bool) config('web_customer_auth.allow_route_override'));
    }

    /**
     * Register the Stage 34 routes unless an existing route already owns one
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
            Log::warning('Stage 34 web customer auth routes were not registered: paths already in use.', [
                'paths' => $collisions,
            ]);

            return false;
        }

        $router->middleware('api')->prefix('api')->group(base_path('routes/web_customer_auth.php'));
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();

        return true;
    }

    private function defineRateLimiters(): void
    {
        RateLimiter::for('web-customer-login', fn (Request $request) => [
            Limit::perMinute(10)->by('web-login-msisdn:'.WebCustomerMsisdn::throttleKey($request->input('msisdn'))),
            Limit::perMinute(20)->by('web-login-ip:'.$request->ip()),
        ]);

        RateLimiter::for('web-customer-otp', fn (Request $request) => [
            Limit::perMinute(3)->by('web-otp-msisdn:'.WebCustomerMsisdn::throttleKey($request->input('msisdn'))),
            Limit::perMinute(10)->by('web-otp-ip:'.$request->ip()),
        ]);

        RateLimiter::for('web-customer-otp-verify', fn (Request $request) => [
            Limit::perMinute(10)->by('web-otp-verify-msisdn:'.WebCustomerMsisdn::throttleKey($request->input('msisdn'))),
            Limit::perMinute(30)->by('web-otp-verify-ip:'.$request->ip()),
        ]);

        RateLimiter::for('web-customer-pin-change', fn (Request $request) => [
            Limit::perMinute(10)->by('web-pin-change:'.($request->user()?->getKey() ?? $request->ip())),
        ]);
    }
}
