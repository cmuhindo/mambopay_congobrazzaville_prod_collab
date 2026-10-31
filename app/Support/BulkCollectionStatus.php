<?php

namespace App\Support;


/**
 * Maps an MTN collection status payload onto a bulk payment state.
 *
 * SUCCESSFUL is the only confirmation. This class does not write vouchers,
 * send SMS, or call settlement.
 */
final class BulkCollectionStatus
{
    public const UNPAID = 'unpaid';

    public const PENDING = 'pending';

    public const CONFIRMED = 'confirmed';

    public const FAILED = 'failed';

    public const RECONCILIATION_REQUIRED = 'reconciliation_required';

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromProvider(
        array $payload,
        int $expectedAmount,
        string $expectedCurrency,
        string $expectedReference
    ): string {
        $status = strtoupper(trim((string) ($payload['status'] ?? '')));
        // reference_id, when actually returned by the provider, must match.
        // externalId is a separate MTN field, not the X-Reference-Id.
        $reference = trim((string) ($payload['reference_id'] ?? ''));

        // MTN's status endpoint is queried by X-Reference-Id, which may not
        // be echoed in its JSON response. Use only the adapter's trusted
        // lookup context when the provider omitted reference_id.
        if ($reference === '') {
            $reference = trim((string) ($payload['_lookup_reference'] ?? ''));
        }

        if (in_array($status, [
            '',
            'PENDING',
            'ACCEPTED',
            'IN_PROGRESS',
            'WAITING_FOR_PAYMENT',
            'REQUEST_RECORDED',
            'REQUEST_ACCEPTED',
        ], true)) {
            return self::PENDING;
        }

        if ($status === 'FAILED') {
            return self::FAILED;
        }

        if ($status !== 'SUCCESSFUL') {
            return self::RECONCILIATION_REQUIRED;
        }

        if ($reference === '' || ($reference !== $expectedReference && $reference !== str_replace('-', '', $expectedReference))) {
            return self::RECONCILIATION_REQUIRED;
        }

        $amount = \App\Support\XafAmount::wholeUnits($payload['amount'] ?? null);
        $currency = isset($payload['currency']) ? (string) $payload['currency'] : '';

        if ($amount === null || $amount !== $expectedAmount || $currency !== $expectedCurrency) {
            return self::RECONCILIATION_REQUIRED;
        }

        return self::CONFIRMED;
    }
}
