<?php

namespace App\Providers;

use App\Services\WebCustomerAuth\Delivery\MtnWebOtpDelivery;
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
        ['POST', 'api/v1/customer/auth/enroll/request'],
        ['POST', 'api/v1/customer/auth/enroll/verify'],
        ['POST', 'api/v1/customer/auth/enroll/complete'],
        ['POST', 'api/v1/customer/auth/pin/forgot/request'],
        ['POST', 'api/v1/customer/auth/pin/forgot/reset'],
        ['POST', 'api/v1/customer/auth/pin/reset'],
        ['GET', 'api/v1/customer/auth/me'],
        ['POST', 'api/v1/customer/auth/logout'],
        ['POST', 'api/v1/customer/auth/pin/change'],
    ];

    public function register(): void
    {
        // The default remains unavailable. "mtn" uses the confirmed SMS API
        // and still fails closed until WEB_CUSTOMER_OTP_MTN_TOKEN is set.
        // SMS_API_TOKEN is not a credential for this endpoint.
        $driver = (string) config('web_customer_auth.otp.driver', 'unavailable');

        $this->app->bind(WebOtpDelivery::class, function ($app) use ($driver) {
            if ($driver === 'mtn') {
                return new MtnWebOtpDelivery();
            }

            return $app->make(UnavailableWebOtpDelivery::class);
        });
    }

    public function boot(): void
    {
        $this->defineRateLimiters();

        if ($this->app->routesAreCached()) {
            return;
        }

        if (config('web_customer_auth.enabled')) {
            self::registerRoutes($this->app['router'], (bool) config('web_customer_auth.allow_route_override'));

            return;
        }

        // Enrollment and Forgot PIN only. Override stays off, so an owned
        // customer login, session, PIN-change, or PIN-reset route is skipped.
        if (config('web_customer_auth.public_routes')) {
            self::registerRoutes($this->app['router'], false);
        }
    }

    /**
     * Register Stage 34 routes.
     *
     * A path that already has the same HTTP method is left untouched unless
     * overriding was explicitly requested. Non-conflicting paths in the route
     * file are still registered even when the inventory is not collision-free.
     *
     * The boolean return is true only when the inventory is collision-free.
     * False means at least one inventoried path already existed; it does not
     * mean that registration of every Stage 34 route was aborted.
     */
    public static function registerRoutes(Router $router, bool $allowOverride = false): bool
    {
        $existing = $router->getRoutes()->getRoutesByMethod();
        $collisions = [];

        foreach (self::ROUTES as [$method, $uri]) {
            if (isset($existing[strtoupper($method)][$uri])) {
                $collisions[] = strtoupper($method).' '.$uri;
            }
        }

        if ($collisions !== []) {
            Log::warning('Stage 34 web customer auth inventory collisions were preserved.', [
                'paths' => $collisions,
            ]);
        }

        $router->middleware('api')->prefix('api')->group(function () use ($allowOverride) {
            require base_path('routes/web_customer_auth.php');
        });

        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();

        return $collisions === [];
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
