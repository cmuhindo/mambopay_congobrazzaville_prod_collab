<?php

/*
|--------------------------------------------------------------------------
| Stage 36.1 - Staging-native Web Admin eVoucher reporting
|--------------------------------------------------------------------------
|
| Read-only dashboard and activity endpoints over the Staging customer_vouchers,
| voucher_redemptions and voucher_refunds tables. Routes are registered only
| when `enabled` is true; if a path is already owned, registration is refused
| unless `allow_route_override` is also true.
|
*/

return [

    'enabled' => (bool) env('WEB_ADMIN_REPORTING_ENABLED', false),

    'allow_route_override' => (bool) env('WEB_ADMIN_REPORTING_ALLOW_ROUTE_OVERRIDE', false),

    // Null uses the default connection. Point at a read-only replica/user when available.
    'connection' => env('WEB_ADMIN_REPORTING_DB_CONNECTION'),

    // Day boundaries and trend buckets are expressed in this timezone.
    'timezone' => 'Africa/Brazzaville',

    // Timezone of the stored created_at strings. Null uses app.timezone.
    'storage_timezone' => env('WEB_ADMIN_REPORTING_STORAGE_TIMEZONE'),

    'default_window_days' => 30,

    'max_window_days' => 366,

    'per_page' => [
        'default' => 10,
        'max' => 100,
    ],

    'max_page' => 1000,

    'throttle_per_minute' => 60,

    // Every listed capability is required (see WebAdminCapabilityAdapter).
    'required_capabilities' => [
        'dashboard' => ['vouchers.view', 'reports.view'],
        'activity' => ['vouchers.view'],
    ],

];
