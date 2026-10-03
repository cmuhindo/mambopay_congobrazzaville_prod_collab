<?php

/*
|--------------------------------------------------------------------------
| Stage 36 - Web Admin API authentication
|--------------------------------------------------------------------------
|
| Additive Sanctum login, logout and capability endpoints for the Flutter Web
| Admin client. Identity is App\Models\User; authorization stays with the
| legacy users.role_id -> roles -> permissions.permission model.
|
| Routes are registered only when `enabled` is true. If any Stage 36 path is
| already owned by another route, registration is refused unless
| `allow_route_override` is also true. GET /api/user is never registered here;
| the existing auth:sanctum route is reused.
|
| Capabilities only drive menu/UI visibility in the client. Every backend
| endpoint remains authoritative for what a user may actually do.
|
*/

return [

    'enabled' => (bool) env('WEB_ADMIN_AUTH_ENABLED', false),

    'allow_route_override' => (bool) env('WEB_ADMIN_AUTH_ALLOW_ROUTE_OVERRIDE', false),

    'token' => [
        'name' => 'flutter-web',
        'ttl_minutes' => (int) env('WEB_ADMIN_TOKEN_TTL_MINUTES', 10080),
        'remember_ttl_minutes' => (int) env('WEB_ADMIN_TOKEN_REMEMBER_TTL_MINUTES', 43200),
    ],

    'active_status' => 1,

    'super_admin_user_type' => 'super_admin',

    // user_type values that act as system administrators.
    'administrator_user_types' => ['super_admin', 'admin'],

    'abilities' => [
        'administrator' => ['admin', 'evoucher', 'momo', 'profile:read'],
        'default' => ['profile:read'],
    ],

    /*
     * Capability vocabulary understood by the Flutter Web Admin client, in the
     * order the client groups them.
     */
    'capabilities' => [
        'customers.view', 'customers.create', 'customers.update', 'customers.disable',
        'customers.entitlements.manage',
        'merchants.view', 'merchants.create', 'merchants.update', 'merchants.delete',
        'outlets.view', 'outlets.create', 'outlets.update', 'outlets.delete',
        'agents.view', 'agents.create', 'agents.update', 'agents.disable',
        'vouchers.view', 'vouchers.create', 'vouchers.update',
        'purchases.view', 'purchases.initiate',
        'redemptions.view',
        'deals.view', 'deals.create', 'deals.update', 'deals.delete',
        'donations.view', 'donations.create', 'donations.update', 'donations.delete',
        'events.view', 'events.create', 'events.update', 'events.delete',
        'hero_slides.view', 'hero_slides.create', 'hero_slides.update', 'hero_slides.delete',
        'popular_merchants.view', 'popular_merchants.create', 'popular_merchants.update', 'popular_merchants.delete',
        'logos.view', 'logos.create', 'logos.update', 'logos.delete',
        'users.view', 'users.create', 'users.update', 'users.disable',
        'roles.view', 'roles.create', 'roles.update', 'roles.delete',
        'permissions.view',
        'reports.view',
        'settings.view', 'settings.update',
        'newsletter.view', 'newsletter.subscribers.view', 'newsletter.subscribers.manage',
        'newsletter.campaigns.view', 'newsletter.campaigns.create', 'newsletter.campaigns.update',
        'newsletter.campaigns.send',
    ],

    // Withheld from user_type "admin"; only super_admin holds these.
    'super_admin_only' => [
        'users.create', 'users.update', 'users.disable',
        'roles.create', 'roles.update', 'roles.delete',
        'settings.update',
        'customers.entitlements.manage',
    ],

    /*
     * Legacy permissions.permission value => capability (or list of
     * capabilities) for non-administrator roles. A stored value that already
     * equals a capability above is honoured without an entry here; any other
     * legacy value (for example SACCO route names such as "members.index")
     * grants nothing unless it is mapped explicitly.
     */
    'legacy_permission_map' => [],

];
