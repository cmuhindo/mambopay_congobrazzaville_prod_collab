<?php

namespace App\Support;

/**
 * Platform settings that a Super Admin may view or change through the API.
 *
 * The Blade settings screen writes every POST key into `settings`. That is
 * not safe to expose as JSON: SMTP, recaptcha, MoMo and other secrets live
 * in the same table. This allowlist is the only surface the Flutter Admin
 * console may read or write.
 */
final class PlatformSettings
{
    public const COMPANY_NAME = 'company_name';

    public const SITE_TITLE = 'site_title';

    public const PHONE = 'phone';

    public const EMAIL = 'email';

    public const TIMEZONE = 'timezone';

    public const LANGUAGE = 'language';

    public const ADDRESS = 'address';

    public const BACKEND_DIRECTION = 'backend_direction';

    public const CURRENCY_POSITION = 'currency_position';

    public const DATE_FORMAT = 'date_format';

    public const TIME_FORMAT = 'time_format';

    /**
     * Public website URL shown to customers on Discover and Profile.
     */
    public const CUSTOMER_WEBSITE_URL = 'customer_website_url';

    /**
     * Customer-safe API field for {@see self::CUSTOMER_WEBSITE_URL}.
     */
    public const CUSTOMER_WEBSITE_URL_FIELD = 'website_url';

    public const SOCIAL_FACEBOOK_URL = 'social_facebook_url';

    public const SOCIAL_X_URL = 'social_x_url';

    public const SOCIAL_INSTAGRAM_URL = 'social_instagram_url';

    public const SOCIAL_TIKTOK_URL = 'social_tiktok_url';

    public const SOCIAL_YOUTUBE_URL = 'social_youtube_url';

    public const SOCIAL_WHATSAPP_URL = 'social_whatsapp_url';

    public const CUSTOMER_SOCIAL_FIELD = 'social';

    /**
     * Admin setting name → customer-safe social field.
     *
     * @return array<string, string>
     */
    public static function socialUrlNames(): array
    {
        return [
            self::SOCIAL_FACEBOOK_URL => 'facebook',
            self::SOCIAL_X_URL => 'x',
            self::SOCIAL_INSTAGRAM_URL => 'instagram',
            self::SOCIAL_TIKTOK_URL => 'tiktok',
            self::SOCIAL_YOUTUBE_URL => 'youtube',
            self::SOCIAL_WHATSAPP_URL => 'whatsapp',
        ];
    }

    /**
     * @return list<string>
     */
    public static function allowedNames(): array
    {
        return [
            self::COMPANY_NAME,
            self::SITE_TITLE,
            self::PHONE,
            self::EMAIL,
            self::TIMEZONE,
            self::LANGUAGE,
            self::ADDRESS,
            self::BACKEND_DIRECTION,
            self::CURRENCY_POSITION,
            self::DATE_FORMAT,
            self::TIME_FORMAT,
            self::CUSTOMER_WEBSITE_URL,
            ...array_keys(self::socialUrlNames()),
        ];
    }

    /**
     * Settings that may appear on the customer configuration endpoint.
     *
     * @return list<string>
     */
    public static function customerSafeNames(): array
    {
        return [
            self::CUSTOMER_WEBSITE_URL,
            ...array_keys(self::socialUrlNames()),
        ];
    }

    public static function isAllowed(?string $name): bool
    {
        return $name !== null && in_array($name, self::allowedNames(), true);
    }

    /**
     * Names that must never appear on the API, even if present in `settings`.
     *
     * @return list<string>
     */
    public static function secretNames(): array
    {
        return [
            'smtp_host',
            'smtp_port',
            'smtp_username',
            'smtp_password',
            'smtp_encryption',
            'mail_type',
            'from_email',
            'from_name',
            'mail_password',
            'recaptcha_site_key',
            'recaptcha_secret_key',
            'recaptcha_sitekey',
            'recaptcha_secret',
            'momo_primary_key',
            'momo_secondary_key',
            'momo_api_user',
            'momo_api_key',
            'momo_subscription_key',
            'sms_api_key',
            'sms_api_secret',
            'nexmo_api_key',
            'nexmo_api_secret',
            'twilio_sid',
            'twilio_token',
            'app_key',
            'app_secret',
            'api_secret',
            'private_key',
            'db_password',
        ];
    }
}
