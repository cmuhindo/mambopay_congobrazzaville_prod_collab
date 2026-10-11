<?php

namespace App\Support;

/**
 * CTA destinations the Customer Home hero is allowed to invoke.
 *
 * Each value maps to an existing MamboPay customer capability. Arbitrary
 * URLs and internal paths are not accepted.
 */
final class HeroSlideCtaTypes
{
    public const OFFERING = 'offering';

    public const BUY_VOUCHER = 'buy_voucher';

    public const GIFT = 'gift';

    public const REDEEM = 'redeem';

    public const DISCOVER = 'discover';

    public const ALL = [
        self::OFFERING,
        self::BUY_VOUCHER,
        self::GIFT,
        self::REDEEM,
        self::DISCOVER,
    ];

    public static function isKnown(?string $type): bool
    {
        return $type !== null && in_array($type, self::ALL, true);
    }

    public static function requiresOffering(?string $type): bool
    {
        return $type === self::OFFERING;
    }
}
