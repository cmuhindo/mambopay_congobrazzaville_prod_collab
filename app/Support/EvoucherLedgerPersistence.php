<?php

namespace App\Support;

use App\Models\CustomerVoucher;
use Illuminate\Support\Facades\Schema;

/**
 * Additive eVoucher ledger columns that older isolated SQLite fixtures
 * may not yet declare. Never emit SQL against a missing column.
 */
final class EvoucherLedgerPersistence
{
    /**
     * Known collection/provider lifecycle values. Redemption stamps such as
     * "redeemed 300" are not collection states.
     *
     * @var list<string>
     */
    public const COLLECTION_STATES = [
        'PENDING',
        'REQUEST_ACCEPTED',
        'SUCCESSFUL',
        'FAILED',
        'INITIATION_FAILED',
        'MANUAL_REVIEW',
    ];

    /**
     * Dual-write collection lifecycle onto transaction_status (API alias)
     * and collection_status (durable collection column).
     *
     * @return array<string, string>
     */
    public static function collectionLifecycle(string $status): array
    {
        $attributes = ['transaction_status' => $status];

        if (self::has('customer_vouchers', 'collection_status')) {
            $attributes['collection_status'] = $status;
        }

        return $attributes;
    }

    /**
     * Persist MTN collection GET fields that the provider actually returned.
     * Does not invent currency when the GET payload omits it.
     *
     * @param  array<string, mixed>  $providerData
     * @return array<string, mixed>
     */
    public static function collectionProviderIdentity(array $providerData): array
    {
        return self::providerIdentity('customer_vouchers', 'collection_', $providerData);
    }

    /**
     * @param  array<string, mixed>  $providerData
     * @return array<string, mixed>
     */
    public static function payoutProviderIdentity(array $providerData): array
    {
        return self::providerIdentity('voucher_redemptions', 'payout_', $providerData);
    }

    /**
     * @param  array<string, mixed>  $providerData
     * @return array<string, mixed>
     */
    public static function refundProviderIdentity(array $providerData): array
    {
        return self::providerIdentity('voucher_refunds', 'refund_', $providerData);
    }

    /**
     * @param  array<string, mixed>  $providerData
     * @return array<string, mixed>
     */
    public static function agentPayoutProviderIdentity(array $providerData): array
    {
        return self::providerIdentity('agent_payouts', 'payout_', $providerData);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function onlyExisting(string $table, array $attributes): array
    {
        $kept = [];

        foreach ($attributes as $column => $value) {
            if (self::has($table, $column)) {
                $kept[$column] = $value;
            }
        }

        return $kept;
    }

    public static function has(string $table, string $column): bool
    {
        return Schema::hasColumn($table, $column);
    }

    /**
     * @param  array<string, mixed>  $providerData
     * @return array<string, mixed>
     */
    private static function providerIdentity(string $table, string $prefix, array $providerData): array
    {
        $attributes = [];

        $idColumn = $prefix.'financial_transaction_id';
        if (self::has($table, $idColumn)) {
            $raw = $providerData['financialTransactionId'] ?? null;
            if ($raw !== null && $raw !== '') {
                $attributes[$idColumn] = (string) $raw;
            }
        }

        $amountColumn = $prefix.'provider_amount';
        if (self::has($table, $amountColumn)) {
            $amount = XafAmount::wholeUnits($providerData['amount'] ?? null);
            if ($amount !== null) {
                $attributes[$amountColumn] = $amount;
            }
        }

        $currencyColumn = $prefix.'provider_currency';
        if (self::has($table, $currencyColumn)) {
            $currency = $providerData['currency'] ?? null;
            if (is_string($currency) && $currency !== '') {
                $attributes[$currencyColumn] = $currency;
            }
        }

        return $attributes;
    }

    /**
     * Purchase/collection state for API `transaction_status`.
     *
     * Prefers a real collection lifecycle value from transaction_status or
     * collection_status. Does not read voucher status. Does not invent
     * SUCCESSFUL. Redemption stamps such as "redeemed 300" are used only
     * when no collection lifecycle value exists.
     */
    public static function purchaseTransactionStatus(?string $transactionStatus, mixed $collectionStatus): ?string
    {
        $inherited = self::inheritedCollectionTransactionStatus($transactionStatus, $collectionStatus);
        if ($inherited !== null) {
            return $inherited;
        }

        if (is_string($transactionStatus)) {
            $trimmed = trim($transactionStatus);

            return $trimmed === '' ? null : $trimmed;
        }

        return null;
    }

    /**
     * Collection lifecycle to copy onto a remainder/recovery row.
     *
     * This is the original purchase outcome, not a new collection.
     */
    public static function inheritedCollectionTransactionStatus(?string $transactionStatus, mixed $collectionStatus): ?string
    {
        return self::collectionStateOrNull($transactionStatus)
            ?? self::collectionStateOrNull(is_string($collectionStatus) ? $collectionStatus : null);
    }

    public static function collectionStateOrNull(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }

        $trimmed = trim($status);
        if ($trimmed === '' || ! in_array($trimmed, self::COLLECTION_STATES, true)) {
            return null;
        }

        return $trimmed;
    }

    public static function purchaseTransactionStatusFrom(object $voucher): ?string
    {
        return self::firstAlongPurchaseLineage(
            $voucher,
            static fn (object $row): ?string => self::purchaseTransactionStatus(
                self::stringAttribute($row, 'transaction_status'),
                self::collectionStatusAttribute($row),
            ),
        );
    }

    public static function inheritedCollectionTransactionStatusFrom(object $voucher): ?string
    {
        return self::firstAlongPurchaseLineage(
            $voucher,
            static fn (object $row): ?string => self::inheritedCollectionTransactionStatus(
                self::stringAttribute($row, 'transaction_status'),
                self::collectionStatusAttribute($row),
            ),
        );
    }

    private static function collectionStatusAttribute(object $voucher): ?string
    {
        return self::has('customer_vouchers', 'collection_status')
            ? self::stringAttribute($voucher, 'collection_status')
            : null;
    }

    /**
     * Remainder and recovery rows are not a new collection. When this row has
     * no purchase/collection state, read the original purchase via
     * parent_voucher_id. Never reads voucher status.
     *
     * @param  callable(object): ?string  $resolve
     */
    private static function firstAlongPurchaseLineage(object $voucher, callable $resolve): ?string
    {
        $seen = [];
        $current = $voucher;

        while ($current !== null) {
            $id = isset($current->id) ? (int) $current->id : 0;
            if ($id > 0) {
                if (isset($seen[$id])) {
                    break;
                }
                $seen[$id] = true;
            }

            $value = $resolve($current);
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }

            if (! self::has('customer_vouchers', 'parent_voucher_id')) {
                break;
            }

            $parentId = $current->parent_voucher_id ?? null;
            if (! is_numeric($parentId) || (int) $parentId <= 0) {
                break;
            }

            if ($current instanceof CustomerVoucher && $current->relationLoaded('parentVoucher')) {
                $current = $current->parentVoucher;
                continue;
            }

            $current = CustomerVoucher::query()->find((int) $parentId);
        }

        return null;
    }

    private static function stringAttribute(object $voucher, string $attribute): ?string
    {
        $value = $voucher->{$attribute} ?? null;

        return is_string($value) ? $value : null;
    }
}
