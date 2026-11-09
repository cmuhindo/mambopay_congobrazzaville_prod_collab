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
| `enabled` registers the full Stage 34 surface. It stays false here.
| `public_routes` is narrower: during boot it adds only paths that are not
| already registered, which is enrollment and Forgot PIN. It never replaces
| customer login, session, PIN change, or PIN reset, and it ignores
| `allow_route_override`. Leave it false outside an explicit test.
|
*/

return [

    'enabled' => (bool) env('WEB_CUSTOMER_AUTH_ENABLED', false),

    'allow_route_override' => (bool) env('WEB_CUSTOMER_AUTH_ALLOW_ROUTE_OVERRIDE', false),

    /*
     * Boot-time registration of enrollment and Forgot PIN only.
     * Secure default is false. Setting this does not enable Web customer
     * login or allow an existing route to be replaced.
     */
    'public_routes' => (bool) env('WEB_CUSTOMER_PUBLIC_AUTH_ROUTES', false),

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
        /*
         * "unavailable" is the default and sends nothing. "mtn" resolves
         * MtnWebOtpDelivery. That adapter calls the confirmed SMS API and
         * does not read SMS_API_TOKEN or SMS_API_URL. Delivery stays
         * unavailable until WEB_CUSTOMER_OTP_MTN_TOKEN is set.
         */
        'driver' => env('WEB_CUSTOMER_OTP_DRIVER', 'unavailable'),
        'length' => 6,
        'ttl_minutes' => 10,
        'max_attempts' => 5,
        'verified_ttl_minutes' => 15,
        'resend_cooldown_seconds' => 60,

        'mtn' => [
            'url' => env(
                'WEB_CUSTOMER_OTP_MTN_URL',
                'https://sms.mtncongo.net/api/sms/'
            ),
            'token' => env('WEB_CUSTOMER_OTP_MTN_TOKEN'),
            'timeout' => (int) env('WEB_CUSTOMER_OTP_MTN_TIMEOUT', 10),
            'connect_timeout' => (int) env('WEB_CUSTOMER_OTP_MTN_CONNECT_TIMEOUT', 5),
        ],
    ],

    // e164 (+2420XXXXXXXX), digits (2420XXXXXXXX) or national (0XXXXXXXX for Congo).
    'msisdn_storage' => env('WEB_CUSTOMER_MSISDN_STORAGE', 'e164'),

];
