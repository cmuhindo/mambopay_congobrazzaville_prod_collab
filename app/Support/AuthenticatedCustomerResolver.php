<?php

namespace App\Support;

use App\Http\Middleware\AuthenticateWebCustomerToken;
use App\Models\Customer;
use App\Models\WebCustomerCredential;
use Illuminate\Http\Request;

/**
 * Canonical Customer for purchase HTTP adapters.
 *
 * Web tokens authenticate a WebCustomerCredential. The customer row is the
 * attribute set by AuthenticateWebCustomerToken. Customer-guard tokens
 * already are the Customer. The browser never supplies customer_id.
 */
final class AuthenticatedCustomerResolver
{
    public static function resolve(Request $request): ?Customer
    {
        $user = $request->user();

        if ($user instanceof Customer) {
            return $user;
        }

        $bound = $request->attributes->get(AuthenticateWebCustomerToken::CUSTOMER_ATTRIBUTE);
        if ($bound instanceof Customer) {
            return $bound;
        }

        if ($user instanceof WebCustomerCredential) {
            $customer = $user->customer;

            return $customer instanceof Customer ? $customer : null;
        }

        return null;
    }
}
