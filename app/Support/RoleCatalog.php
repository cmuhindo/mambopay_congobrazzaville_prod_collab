<?php

namespace App\Support;

/**
 * The MamboPay role architecture and the default capabilities each role carries.
 *
 * Role slugs are additive: the legacy users.user_type values 'admin' and 'user'
 * keep working exactly as before. 'admin' is mapped to Administrator here, and
 * legacy staff ('user') has no default capabilities, so an existing staff row
 * cannot gain platform access simply because this catalog was introduced.
 *
 * Every role also declares the scope it operates in. Scope decides which rows a
 * role may see, and is enforced by PermissionScope plus the per-model policies —
 * never by the client.
 */
final class RoleCatalog
{
    public const SUPER_ADMIN = 'super_admin';
    public const ADMINISTRATOR = 'admin';
    public const OPERATIONS_STAFF = 'operations_staff';
    public const SUPPORT_STAFF = 'support_staff';
    public const FINANCE_STAFF = 'finance_staff';
    public const MERCHANT_MANAGER = 'merchant_manager';
    public const OUTLET_MANAGER = 'outlet_manager';
    public const AGENT = 'agent';
    public const CUSTOMER = 'customer';

    /** Legacy back-office staff type that predates this catalog. */
    public const LEGACY_STAFF = 'user';

    public const SCOPE_SYSTEM = 'system';
    public const SCOPE_MERCHANT = 'merchant';
    public const SCOPE_OUTLET = 'outlet';
    public const SCOPE_SELF = 'self';

    /**
     * @return array<string, array{label: string, scope: string, group: string}>
     */
    public static function definitions(): array
    {
        return [
            self::SUPER_ADMIN => [
                'label' => 'Super Admin',
                'scope' => self::SCOPE_SYSTEM,
                'group' => 'System Administration',
            ],
            self::ADMINISTRATOR => [
                'label' => 'Administrator',
                'scope' => self::SCOPE_SYSTEM,
                'group' => 'System Administration',
            ],
            self::OPERATIONS_STAFF => [
                'label' => 'Operations Staff',
                'scope' => self::SCOPE_SYSTEM,
                'group' => 'Operations',
            ],
            self::SUPPORT_STAFF => [
                'label' => 'Support Staff',
                'scope' => self::SCOPE_SYSTEM,
                'group' => 'Operations',
            ],
            self::FINANCE_STAFF => [
                'label' => 'Finance/Settlement Staff',
                'scope' => self::SCOPE_SYSTEM,
                'group' => 'Operations',
            ],
            self::MERCHANT_MANAGER => [
                'label' => 'Merchant Manager',
                'scope' => self::SCOPE_MERCHANT,
                'group' => 'Merchant',
            ],
            self::OUTLET_MANAGER => [
                'label' => 'Outlet Manager',
                'scope' => self::SCOPE_OUTLET,
                'group' => 'Outlet',
            ],
            self::AGENT => [
                'label' => 'Agent',
                'scope' => self::SCOPE_OUTLET,
                'group' => 'Field Operations',
            ],
            self::CUSTOMER => [
                'label' => 'Customer',
                'scope' => self::SCOPE_SELF,
                'group' => 'Customer',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return array_keys(self::definitions());
    }

    public static function isKnown(?string $slug): bool
    {
        return $slug !== null && array_key_exists($slug, self::definitions());
    }

    public static function label(?string $slug): ?string
    {
        return self::definitions()[$slug]['label'] ?? null;
    }

    public static function scopeOf(?string $slug): string
    {
        return self::definitions()[$slug]['scope'] ?? self::SCOPE_SELF;
    }

    /**
     * Default capabilities for a role slug.
     *
     * An unknown slug — including the legacy 'user' staff type — yields no
     * capabilities. Roles may be granted additional capabilities individually
     * through the `permissions` table.
     *
     * @return list<string>
     */
    public static function defaultCapabilities(?string $slug): array
    {
        return match ($slug) {
            self::SUPER_ADMIN => Capabilities::all(),

            self::ADMINISTRATOR => Capabilities::allExceptSuperAdminOnly(),

            self::OPERATIONS_STAFF => [
                Capabilities::CUSTOMERS_VIEW,
                Capabilities::CUSTOMERS_CREATE,
                Capabilities::CUSTOMERS_UPDATE,
                Capabilities::MERCHANTS_VIEW,
                Capabilities::MERCHANTS_CREATE,
                Capabilities::MERCHANTS_UPDATE,
                Capabilities::OUTLETS_VIEW,
                Capabilities::OUTLETS_CREATE,
                Capabilities::OUTLETS_UPDATE,
                Capabilities::AGENTS_VIEW,
                Capabilities::AGENTS_CREATE,
                Capabilities::AGENTS_UPDATE,
                Capabilities::AGENTS_DISABLE,
                Capabilities::VOUCHERS_VIEW,
                Capabilities::VOUCHERS_CREATE,
                Capabilities::VOUCHERS_UPDATE,
                Capabilities::PURCHASES_VIEW,
                Capabilities::REDEMPTIONS_VIEW,
                Capabilities::DEALS_VIEW,
                Capabilities::DEALS_CREATE,
                Capabilities::DEALS_UPDATE,
                Capabilities::DONATIONS_VIEW,
                Capabilities::DONATIONS_CREATE,
                Capabilities::DONATIONS_UPDATE,
                Capabilities::EVENTS_VIEW,
                Capabilities::EVENTS_CREATE,
                Capabilities::EVENTS_UPDATE,
                Capabilities::HERO_SLIDES_VIEW,
                Capabilities::HERO_SLIDES_CREATE,
                Capabilities::HERO_SLIDES_UPDATE,
                Capabilities::POPULAR_MERCHANTS_VIEW,
                Capabilities::POPULAR_MERCHANTS_CREATE,
                Capabilities::POPULAR_MERCHANTS_UPDATE,
                Capabilities::LOGOS_VIEW,
                Capabilities::LOGOS_CREATE,
                Capabilities::LOGOS_UPDATE,
                Capabilities::NEWSLETTER_VIEW,
                Capabilities::NEWSLETTER_SUBSCRIBERS_VIEW,
                Capabilities::NEWSLETTER_SUBSCRIBERS_MANAGE,
                Capabilities::NEWSLETTER_CAMPAIGNS_VIEW,
                Capabilities::NEWSLETTER_CAMPAIGNS_CREATE,
                Capabilities::NEWSLETTER_CAMPAIGNS_UPDATE,
                Capabilities::NEWSLETTER_CAMPAIGNS_SEND,
                Capabilities::REPORTS_VIEW,
                Capabilities::SETTINGS_VIEW,
            ],

            self::SUPPORT_STAFF => [
                Capabilities::CUSTOMERS_VIEW,
                Capabilities::MERCHANTS_VIEW,
                Capabilities::OUTLETS_VIEW,
                Capabilities::AGENTS_VIEW,
                Capabilities::VOUCHERS_VIEW,
                Capabilities::PURCHASES_VIEW,
                Capabilities::REDEMPTIONS_VIEW,
                Capabilities::DEALS_VIEW,
                Capabilities::DONATIONS_VIEW,
                Capabilities::EVENTS_VIEW,
                Capabilities::HERO_SLIDES_VIEW,
                Capabilities::POPULAR_MERCHANTS_VIEW,
                Capabilities::LOGOS_VIEW,
                Capabilities::NEWSLETTER_VIEW,
                Capabilities::NEWSLETTER_SUBSCRIBERS_VIEW,
                Capabilities::NEWSLETTER_CAMPAIGNS_VIEW,
            ],

            self::FINANCE_STAFF => [
                Capabilities::CUSTOMERS_VIEW,
                Capabilities::MERCHANTS_VIEW,
                Capabilities::OUTLETS_VIEW,
                Capabilities::AGENTS_VIEW,
                Capabilities::VOUCHERS_VIEW,
                Capabilities::PURCHASES_VIEW,
                Capabilities::REDEMPTIONS_VIEW,
                Capabilities::REPORTS_VIEW,
                Capabilities::SETTINGS_VIEW,
            ],

            self::MERCHANT_MANAGER => [
                Capabilities::MERCHANTS_VIEW,
                Capabilities::MERCHANTS_UPDATE,
                Capabilities::OUTLETS_VIEW,
                Capabilities::OUTLETS_CREATE,
                Capabilities::OUTLETS_UPDATE,
                Capabilities::AGENTS_VIEW,
                Capabilities::AGENTS_CREATE,
                Capabilities::AGENTS_UPDATE,
                Capabilities::AGENTS_DISABLE,
                Capabilities::VOUCHERS_VIEW,
                Capabilities::REDEMPTIONS_VIEW,
                Capabilities::DEALS_VIEW,
                Capabilities::DONATIONS_VIEW,
                Capabilities::EVENTS_VIEW,
                Capabilities::LOGOS_VIEW,
                Capabilities::LOGOS_UPDATE,
                Capabilities::REPORTS_VIEW,
            ],

            self::OUTLET_MANAGER => [
                Capabilities::OUTLETS_VIEW,
                Capabilities::OUTLETS_UPDATE,
                Capabilities::AGENTS_VIEW,
                Capabilities::AGENTS_CREATE,
                Capabilities::AGENTS_UPDATE,
                Capabilities::AGENTS_DISABLE,
                Capabilities::VOUCHERS_VIEW,
                Capabilities::REDEMPTIONS_VIEW,
                Capabilities::REPORTS_VIEW,
            ],

            self::AGENT => [
                Capabilities::OUTLETS_VIEW,
                Capabilities::VOUCHERS_VIEW,
                Capabilities::REDEMPTIONS_VIEW,
            ],

            default => [],
        };
    }
}
