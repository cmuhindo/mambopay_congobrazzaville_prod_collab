<?php

namespace App\Support;

final class CustomerOfferingKinds
{
    public const GOOD_DEAL = 'good_deal';

    public const PROMOTION = 'promotion';

    public const DONATION = 'donation';

    public const EVENT = 'event';

    public const ALL = [
        self::GOOD_DEAL,
        self::PROMOTION,
        self::DONATION,
        self::EVENT,
    ];

    public const PURCHASEABLE = [
        self::GOOD_DEAL,
        self::PROMOTION,
        self::DONATION,
    ];

    public static function isKnown(?string $kind): bool
    {
        return $kind !== null && in_array($kind, self::ALL, true);
    }

    public static function isPurchaseable(?string $kind): bool
    {
        return $kind !== null && in_array($kind, self::PURCHASEABLE, true);
    }

    public static function viewCapability(string $kind): string
    {
        return match ($kind) {
            self::GOOD_DEAL, self::PROMOTION => Capabilities::DEALS_VIEW,
            self::EVENT => Capabilities::EVENTS_VIEW,
            self::DONATION => Capabilities::DONATIONS_VIEW,
            default => Capabilities::DEALS_VIEW,
        };
    }

    public static function createCapability(string $kind): string
    {
        return match ($kind) {
            self::GOOD_DEAL, self::PROMOTION => Capabilities::DEALS_CREATE,
            self::EVENT => Capabilities::EVENTS_CREATE,
            self::DONATION => Capabilities::DONATIONS_CREATE,
            default => Capabilities::DEALS_CREATE,
        };
    }

    public static function updateCapability(string $kind): string
    {
        return match ($kind) {
            self::GOOD_DEAL, self::PROMOTION => Capabilities::DEALS_UPDATE,
            self::EVENT => Capabilities::EVENTS_UPDATE,
            self::DONATION => Capabilities::DONATIONS_UPDATE,
            default => Capabilities::DEALS_UPDATE,
        };
    }

    public static function deleteCapability(string $kind): string
    {
        return match ($kind) {
            self::GOOD_DEAL, self::PROMOTION => Capabilities::DEALS_DELETE,
            self::EVENT => Capabilities::EVENTS_DELETE,
            self::DONATION => Capabilities::DONATIONS_DELETE,
            default => Capabilities::DEALS_DELETE,
        };
    }
}
