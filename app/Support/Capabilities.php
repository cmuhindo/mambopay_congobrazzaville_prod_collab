<?php

namespace App\Support;

/**
 * Canonical capability vocabulary for MamboPay authorization.
 *
 * A capability is a stable "domain.action" string. Capabilities are the only
 * currency the authorization layer understands; they are never derived from
 * users.user_type at the call site.
 *
 * Anything not listed here is not a capability. The legacy `permissions` table
 * still holds SACCO route names (e.g. "members.index"); PermissionRegistry
 * intersects stored strings against all() so those rows stay inert and cannot
 * grant access to the eVoucher platform.
 *
 * Financial mutation authority is deliberately absent: settling a collection,
 * a redemption, a refund or a payout is decided by the certified services, not
 * by a capability an operator can be granted.
 */
final class Capabilities
{
    public const CUSTOMERS_VIEW = 'customers.view';
    public const CUSTOMERS_CREATE = 'customers.create';
    public const CUSTOMERS_UPDATE = 'customers.update';
    public const CUSTOMERS_DISABLE = 'customers.disable';

    public const CUSTOMERS_ENTITLEMENTS_MANAGE = 'customers.entitlements.manage';

    public const MERCHANTS_VIEW = 'merchants.view';
    public const MERCHANTS_CREATE = 'merchants.create';
    public const MERCHANTS_UPDATE = 'merchants.update';
    public const MERCHANTS_DELETE = 'merchants.delete';

    public const OUTLETS_VIEW = 'outlets.view';
    public const OUTLETS_CREATE = 'outlets.create';
    public const OUTLETS_UPDATE = 'outlets.update';
    public const OUTLETS_DELETE = 'outlets.delete';

    public const AGENTS_VIEW = 'agents.view';
    public const AGENTS_CREATE = 'agents.create';
    public const AGENTS_UPDATE = 'agents.update';
    public const AGENTS_DISABLE = 'agents.disable';

    public const VOUCHERS_VIEW = 'vouchers.view';
    public const VOUCHERS_CREATE = 'vouchers.create';
    public const VOUCHERS_UPDATE = 'vouchers.update';

    public const PURCHASES_VIEW = 'purchases.view';
    public const PURCHASES_INITIATE = 'purchases.initiate';

    public const REDEMPTIONS_VIEW = 'redemptions.view';

    public const DEALS_VIEW = 'deals.view';
    public const DEALS_CREATE = 'deals.create';
    public const DEALS_UPDATE = 'deals.update';
    public const DEALS_DELETE = 'deals.delete';

    public const DONATIONS_VIEW = 'donations.view';
    public const DONATIONS_CREATE = 'donations.create';
    public const DONATIONS_UPDATE = 'donations.update';
    public const DONATIONS_DELETE = 'donations.delete';

    public const EVENTS_VIEW = 'events.view';
    public const EVENTS_CREATE = 'events.create';
    public const EVENTS_UPDATE = 'events.update';
    public const EVENTS_DELETE = 'events.delete';

    public const HERO_SLIDES_VIEW = 'hero_slides.view';
    public const HERO_SLIDES_CREATE = 'hero_slides.create';
    public const HERO_SLIDES_UPDATE = 'hero_slides.update';
    public const HERO_SLIDES_DELETE = 'hero_slides.delete';

    public const POPULAR_MERCHANTS_VIEW = 'popular_merchants.view';
    public const POPULAR_MERCHANTS_CREATE = 'popular_merchants.create';
    public const POPULAR_MERCHANTS_UPDATE = 'popular_merchants.update';
    public const POPULAR_MERCHANTS_DELETE = 'popular_merchants.delete';

    public const LOGOS_VIEW = 'logos.view';
    public const LOGOS_CREATE = 'logos.create';
    public const LOGOS_UPDATE = 'logos.update';
    public const LOGOS_DELETE = 'logos.delete';

    public const USERS_VIEW = 'users.view';
    public const USERS_CREATE = 'users.create';
    public const USERS_UPDATE = 'users.update';
    public const USERS_DISABLE = 'users.disable';

    public const ROLES_VIEW = 'roles.view';
    public const ROLES_CREATE = 'roles.create';
    public const ROLES_UPDATE = 'roles.update';
    public const ROLES_DELETE = 'roles.delete';

    public const PERMISSIONS_VIEW = 'permissions.view';

    public const REPORTS_VIEW = 'reports.view';

    public const SETTINGS_VIEW = 'settings.view';
    public const SETTINGS_UPDATE = 'settings.update';

    public const NEWSLETTER_VIEW = 'newsletter.view';
    public const NEWSLETTER_SUBSCRIBERS_VIEW = 'newsletter.subscribers.view';
    public const NEWSLETTER_SUBSCRIBERS_MANAGE = 'newsletter.subscribers.manage';
    public const NEWSLETTER_CAMPAIGNS_VIEW = 'newsletter.campaigns.view';
    public const NEWSLETTER_CAMPAIGNS_CREATE = 'newsletter.campaigns.create';
    public const NEWSLETTER_CAMPAIGNS_UPDATE = 'newsletter.campaigns.update';
    public const NEWSLETTER_CAMPAIGNS_SEND = 'newsletter.campaigns.send';

    /**
     * Capabilities reserved for Super Admin.
     *
     * Section 7 of the platform specification states that Super Admin creates
     * all other users, so user and role administration is not delegated to
     * Administrator on the API surface.
     *
     * This does not change the legacy Blade /admin/users screens, which remain
     * governed by the existing `admin` middleware.
     */
    public const SUPER_ADMIN_ONLY = [
        self::USERS_CREATE,
        self::USERS_UPDATE,
        self::USERS_DISABLE,
        self::ROLES_CREATE,
        self::ROLES_UPDATE,
        self::ROLES_DELETE,
        self::SETTINGS_UPDATE,
        self::CUSTOMERS_ENTITLEMENTS_MANAGE,
    ];

    /**
     * Capabilities grouped by domain, for admin UI rendering and role editors.
     *
     * @return array<string, list<string>>
     */
    public static function groups(): array
    {
        return [
            'customers' => [
                self::CUSTOMERS_VIEW,
                self::CUSTOMERS_CREATE,
                self::CUSTOMERS_UPDATE,
                self::CUSTOMERS_DISABLE,
                self::CUSTOMERS_ENTITLEMENTS_MANAGE,
            ],
            'merchants' => [
                self::MERCHANTS_VIEW,
                self::MERCHANTS_CREATE,
                self::MERCHANTS_UPDATE,
                self::MERCHANTS_DELETE,
            ],
            'outlets' => [
                self::OUTLETS_VIEW,
                self::OUTLETS_CREATE,
                self::OUTLETS_UPDATE,
                self::OUTLETS_DELETE,
            ],
            'agents' => [
                self::AGENTS_VIEW,
                self::AGENTS_CREATE,
                self::AGENTS_UPDATE,
                self::AGENTS_DISABLE,
            ],
            'vouchers' => [
                self::VOUCHERS_VIEW,
                self::VOUCHERS_CREATE,
                self::VOUCHERS_UPDATE,
            ],
            'purchases' => [
                self::PURCHASES_VIEW,
                self::PURCHASES_INITIATE,
            ],
            'redemptions' => [
                self::REDEMPTIONS_VIEW,
            ],
            'deals' => [
                self::DEALS_VIEW,
                self::DEALS_CREATE,
                self::DEALS_UPDATE,
                self::DEALS_DELETE,
            ],
            'donations' => [
                self::DONATIONS_VIEW,
                self::DONATIONS_CREATE,
                self::DONATIONS_UPDATE,
                self::DONATIONS_DELETE,
            ],
            'events' => [
                self::EVENTS_VIEW,
                self::EVENTS_CREATE,
                self::EVENTS_UPDATE,
                self::EVENTS_DELETE,
            ],
            'hero_slides' => [
                self::HERO_SLIDES_VIEW,
                self::HERO_SLIDES_CREATE,
                self::HERO_SLIDES_UPDATE,
                self::HERO_SLIDES_DELETE,
            ],
            'popular_merchants' => [
                self::POPULAR_MERCHANTS_VIEW,
                self::POPULAR_MERCHANTS_CREATE,
                self::POPULAR_MERCHANTS_UPDATE,
                self::POPULAR_MERCHANTS_DELETE,
            ],
            'logos' => [
                self::LOGOS_VIEW,
                self::LOGOS_CREATE,
                self::LOGOS_UPDATE,
                self::LOGOS_DELETE,
            ],
            'users' => [
                self::USERS_VIEW,
                self::USERS_CREATE,
                self::USERS_UPDATE,
                self::USERS_DISABLE,
            ],
            'roles' => [
                self::ROLES_VIEW,
                self::ROLES_CREATE,
                self::ROLES_UPDATE,
                self::ROLES_DELETE,
            ],
            'permissions' => [
                self::PERMISSIONS_VIEW,
            ],
            'reports' => [
                self::REPORTS_VIEW,
            ],
            'settings' => [
                self::SETTINGS_VIEW,
                self::SETTINGS_UPDATE,
            ],
            'newsletter' => [
                self::NEWSLETTER_VIEW,
                self::NEWSLETTER_SUBSCRIBERS_VIEW,
                self::NEWSLETTER_SUBSCRIBERS_MANAGE,
                self::NEWSLETTER_CAMPAIGNS_VIEW,
                self::NEWSLETTER_CAMPAIGNS_CREATE,
                self::NEWSLETTER_CAMPAIGNS_UPDATE,
                self::NEWSLETTER_CAMPAIGNS_SEND,
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $all = [];

        foreach (self::groups() as $capabilities) {
            foreach ($capabilities as $capability) {
                $all[] = $capability;
            }
        }

        return $all;
    }

    public static function isKnown(?string $capability): bool
    {
        return $capability !== null && in_array($capability, self::all(), true);
    }

    /**
     * Keep only recognised capabilities, de-duplicated and stably ordered.
     *
     * @param  iterable<mixed>  $capabilities
     * @return list<string>
     */
    public static function filterKnown(iterable $capabilities): array
    {
        $granted = [];

        foreach ($capabilities as $capability) {
            if (is_string($capability) && self::isKnown($capability)) {
                $granted[$capability] = true;
            }
        }

        return array_values(array_intersect(self::all(), array_keys($granted)));
    }

    /**
     * Everything except the Super Admin reservations.
     *
     * @return list<string>
     */
    public static function allExceptSuperAdminOnly(): array
    {
        return array_values(array_diff(self::all(), self::SUPER_ADMIN_ONLY));
    }
}
