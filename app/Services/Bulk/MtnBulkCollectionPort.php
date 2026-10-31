<?php

namespace App\Services\Bulk;

use App\Http\Controllers\MobileMoneyController;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Bulk-only adapter for the existing staging MTN collection contract.
 *
 * Does not modify the existing controller. Request acceptance is not payment
 * confirmation; the caller must verify the provider status before fulfilment.
 */
final class MtnBulkCollectionPort implements BulkCollectionPort
{
    public function __construct(
        private MobileMoneyController $mobileMoney
    ) {
    }

    public function requestToPay(
        string $msisdn,
        string $amount,
        string $referenceId
    ): array {
        $request = Request::create(
            '/api/request-to-pay',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            json_encode([
                'customer_msisdn' => $msisdn,
                'amount' => $amount,
                'xReferenceId' => $referenceId,
            ], JSON_THROW_ON_ERROR)
        );

        $response = $this->mobileMoney->requestToPay($request);

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            return [
                'accepted' => false,
                'reference_id' => $referenceId,
            ];
        }

        return [
            'accepted' => true,
            'reference_id' => $referenceId,
        ];
    }

    public function requestToPayStatus(string $referenceId): array
    {
        $response = $this->mobileMoney->getRequestToPayStatus($referenceId);

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new RuntimeException(
                'MTN collection status lookup failed; payment remains unresolved.'
            );
        }

        $payload = json_decode($response->getContent(), true);

        if (! is_array($payload)) {
            throw new RuntimeException(
                'MTN collection status response was not a JSON object.'
            );
        }

        // Preserve trusted lookup context separately from MTN's response.
        // The endpoint URL was queried using this exact X-Reference-Id.
        $payload['_lookup_reference'] = $referenceId;

        return $payload;
    }
}
