<?php

namespace App\Services\Bulk;

/**
 * Independent MTN collection. Request acceptance is not payment confirmation.
 */
interface BulkCollectionPort
{
    /**
     * @return array{accepted: bool, reference_id: string}
     */
    public function requestToPay(string $msisdn, string $amount, string $referenceId): array;

    /**
     * @return array<string, mixed>
     */
    public function requestToPayStatus(string $referenceId): array;
}
