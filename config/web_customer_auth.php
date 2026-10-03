<?php

/*
|--------------------------------------------------------------------------
| Stage 34 — Web customer authentication
|--------------------------------------------------------------------------
|
| Web sign-in for the canonical `customers` identity. customers.passcode stays
| the credential of record because the App/USSD channels compare it directly;
| web_customer_credentials only holds a derived Hash::make() copy and the Web
| lockout state.
|
| The routes are registered only when `enabled` is true. If any Stage 34 path
| is already owned by another route, registration is refused unless
| `allow_route_override` is also true, so an existing channel can never be
| replaced silently.
|
*/

return [

    'enabled' => (bool) env('WEB_CUSTOMER_AUTH_ENABLED', false),

    'allow_route_override' => (bool) env('WEB_CUSTOMER_AUTH_ALLOW_ROUTE_OVERRIDE', false),

    'token' => [
        'name' => 'web-customer',
        'ability' => 'customer',
        'ttl_minutes' => (int) env('WEB_CUSTOMER_TOKEN_TTL_MINUTES', 10080),
    ],

    /*
     * Legacy passcodes are numeric and observed at 4 and 5 digits, so login
     * accepts a range rather than a fixed length. New PINs use the same range
     * by default so a Web-chosen PIN remains usable on App/USSD.
     */
    'pin' => [
        'min_length' => (int) env('WEB_CUSTOMER_PIN_MIN_LENGTH', 4),
        'max_length' => (int) env('WEB_CUSTOMER_PIN_MAX_LENGTH', 5),
        'login_min_length' => 4,
        'login_max_length' => 8,
    ],

    'lockout' => [
        'max_attempts' => 5,
        'minutes' => 15,
    ],

    'otp' => [
        // Only "unavailable" is built in; it fails closed with HTTP 503.
        'driver' => env('WEB_CUSTOMER_OTP_DRIVER', 'unavailable'),
        'length' => 6,
        'ttl_minutes' => 10,
        'max_attempts' => 5,
        'verified_ttl_minutes' => 15,
        'resend_cooldown_seconds' => 60,
    ],

    // e164 (+2420XXXXXXXX), digits (2420XXXXXXXX) or national (0XXXXXXXX for Congo).
    'msisdn_storage' => env('WEB_CUSTOMER_MSISDN_STORAGE', 'e164'),

];
