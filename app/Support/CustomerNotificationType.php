<?php

namespace App\Support;

/**
 * Customer-safe inbox types. Each value maps to an existing backend trigger.
 * Do not add a type here without an authoritative lifecycle event.
 */
final class CustomerNotificationType
{
    public const PURCHASE_SUCCESSFUL = 'PURCHASE_SUCCESSFUL';

    public const PURCHASE_FAILED = 'PURCHASE_FAILED';

    public const PURCHASE_MANUAL_REVIEW = 'PURCHASE_MANUAL_REVIEW';

    public const GIFT_RECEIVED = 'GIFT_RECEIVED';

    public const GIFT_CANCELLED = 'GIFT_CANCELLED';

    public const VOUCHER_REDEEMED_FULL = 'VOUCHER_REDEEMED_FULL';

    public const VOUCHER_REDEEMED_PARTIAL = 'VOUCHER_REDEEMED_PARTIAL';

    public const REDEMPTION_PAYOUT_FAILED = 'REDEMPTION_PAYOUT_FAILED';

    public const REDEMPTION_MANUAL_REVIEW = 'REDEMPTION_MANUAL_REVIEW';

    public const PURCHASE_CANCELLED = 'PURCHASE_CANCELLED';

    public const REFUND_SUCCESSFUL = 'REFUND_SUCCESSFUL';

    public const REFUND_PENDING = 'REFUND_PENDING';

    public const REFUND_FAILED = 'REFUND_FAILED';

    public const REFUND_MANUAL_REVIEW = 'REFUND_MANUAL_REVIEW';

    public const VOUCHER_EXPIRING = 'VOUCHER_EXPIRING';

    public const VOUCHER_EXPIRED = 'VOUCHER_EXPIRED';

    public const REF_PURCHASE = 'purchase';

    public const REF_VOUCHER = 'voucher';

    public const REF_REDEMPTION = 'redemption';

    public const REF_REFUND = 'refund';

    /**
     * @return array<string, string>
     */
    public static function titles(): array
    {
        return [
            self::PURCHASE_SUCCESSFUL => 'Achat confirmé',
            self::PURCHASE_FAILED => 'Échec de l\'achat',
            self::PURCHASE_MANUAL_REVIEW => 'Achat en revue',
            self::GIFT_RECEIVED => 'Coupon reçu',
            self::GIFT_CANCELLED => 'Bon cadeau annulé',
            self::VOUCHER_REDEEMED_FULL => 'Coupon utilisé',
            self::VOUCHER_REDEEMED_PARTIAL => 'Coupon partiellement utilisé',
            self::REDEMPTION_PAYOUT_FAILED => 'Échec du paiement de l\'utilisation',
            self::REDEMPTION_MANUAL_REVIEW => 'Utilisation en revue',
            self::PURCHASE_CANCELLED => 'Achat annulé',
            self::REFUND_SUCCESSFUL => 'Remboursement effectué',
            self::REFUND_PENDING => 'Remboursement en cours',
            self::REFUND_FAILED => 'Échec du remboursement',
            self::REFUND_MANUAL_REVIEW => 'Remboursement en revue',
            self::VOUCHER_EXPIRING => 'Coupon expire aujourd\'hui',
            self::VOUCHER_EXPIRED => 'Coupon expiré',
        ];
    }

    public static function title(string $type): string
    {
        return self::titles()[$type] ?? $type;
    }
}
