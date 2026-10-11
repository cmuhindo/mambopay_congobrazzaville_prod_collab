<?php

namespace App\Http\Middleware;

use App\Http\Responses\WebCustomerAuthResponse;
use App\Models\Customer;
use App\Models\WebCustomerCredential;
use App\Services\WebCustomerAuth\WebCustomerAuthService;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token authentication for Stage 34 Web customer routes.
 *
 * Resolves the Sanctum personal access token directly instead of through a
 * configured guard, so config/auth.php is untouched. Only tokens owned by a
 * WebCustomerCredential with the customer ability are accepted; staff (User)
 * and every other tokenable are rejected.
 */
class AuthenticateWebCustomerToken
{
    public const CUSTOMER_ATTRIBUTE = 'web_customer';

    public function __construct(private readonly WebCustomerAuthService $auth)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $plain = (string) $request->bearerToken();
        if ($plain === '') {
            return $this->unauthenticated();
        }

        $model = Sanctum::$personalAccessTokenModel;
        $token = $model::findToken($plain);

        if ($token === null
            || $token->tokenable_type !== (new WebCustomerCredential())->getMorphClass()
            || ! $token->can((string) config('web_customer_auth.token.ability', 'customer'))
            || $this->isExpired($token)) {
            return $this->unauthenticated();
        }

        $credential = $token->tokenable;
        if (! $credential instanceof WebCustomerCredential) {
            return $this->unauthenticated();
        }

        $customer = Customer::query()->whereKey($credential->customer_id)->first();
        if ($customer === null) {
            return $this->unauthenticated();
        }

        if (! $credential->isActive() || ! $this->auth->isEligible($customer)) {
            return WebCustomerAuthResponse::error('This account is not active.', 403, 'ACCOUNT_INACTIVE');
        }

        $token->forceFill(['last_used_at' => now()])->save();
        $credential->withAccessToken($token);
        $credential->setRelation('customer', $customer);

        $request->setUserResolver(fn () => $customer);
        $request->attributes->set(self::CUSTOMER_ATTRIBUTE, $customer);
        $request->attributes->set('web_customer_credential', $credential);

        return $next($request);
    }

    private function isExpired(object $token): bool
    {
        if ($token->expires_at !== null && $token->expires_at->isPast()) {
            return true;
        }

        $globalMinutes = config('sanctum.expiration');

        return $globalMinutes && $token->created_at !== null
            && $token->created_at->lte(now()->subMinutes((int) $globalMinutes));
    }

    private function unauthenticated(): Response
    {
        return WebCustomerAuthResponse::error('Unauthenticated.', 401, 'UNAUTHENTICATED');
    }
}
