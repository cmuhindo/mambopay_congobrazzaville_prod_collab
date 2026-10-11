<?php

namespace App\Services;

use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Models\CustomerApiIdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Purchase idempotency scoped to authenticated Customer rows.
 *
 * Do not reuse CollectionIdempotencyService: that table and service are
 * keyed to users.id (admin).
 */
class CustomerCollectionIdempotencyService
{
    public const HEADER = 'Idempotency-Key';

    public function remember(?Customer $customer, ?string $key, array $payload, Closure $callback): JsonResponse
    {
        if ($customer === null) {
            return RestApi::error('Unauthorised API User.', 401, 'UNAUTHENTICATED');
        }

        $this->assertValidKey($key);
        $hash = $this->fingerprint($payload);

        try {
            $row = CustomerApiIdempotencyKey::create([
                'customer_id' => $customer->id,
                'key' => $key,
                'request_hash' => $hash,
                'status' => 'processing',
            ]);
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }

            return $this->replayOrConflict($customer, (string) $key, $hash);
        }

        try {
            /** @var JsonResponse $response */
            $response = $callback();

            return $this->completeOrRelease($row, $response);
        } catch (\Throwable $e) {
            $row->delete();
            throw $e;
        }
    }

    /**
     * Persist only successful HTTP results. A 422/409 business rejection must
     * not consume the key, or a later legitimate attempt with a corrected body
     * is blocked as IDEMPOTENCY_KEY_REUSED.
     */
    private function completeOrRelease(CustomerApiIdempotencyKey $row, JsonResponse $response): JsonResponse
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $row->delete();

            return $response;
        }

        $row->update([
            'status' => 'completed',
            'http_status' => $status,
            'response_body' => $response->getContent(),
        ]);

        return $response;
    }

    private function replayOrConflict(Customer $customer, string $key, string $hash): JsonResponse
    {
        $row = CustomerApiIdempotencyKey::query()
            ->where('customer_id', $customer->id)
            ->where('key', $key)
            ->first();

        if ($row === null) {
            return RestApi::error('Idempotency key conflict.', 409, 'IDEMPOTENCY_CONFLICT');
        }

        if ($row->request_hash !== $hash) {
            return RestApi::error(
                'Idempotency-Key was reused with a different request.',
                409,
                'IDEMPOTENCY_KEY_REUSED'
            );
        }

        if ($row->status !== 'completed' || $row->response_body === null) {
            return RestApi::error(
                'A request with this Idempotency-Key is already in progress.',
                409,
                'IDEMPOTENCY_IN_PROGRESS'
            );
        }

        $decoded = json_decode((string) $row->response_body, true);

        return response()->json(is_array($decoded) ? $decoded : ['success' => true, 'data' => $decoded], (int) $row->http_status);
    }

    private function assertValidKey(?string $key): void
    {
        if (! is_string($key) || ! preg_match('/^[A-Za-z0-9._-]{16,128}$/', $key)) {
            throw ValidationException::withMessages([
                self::HEADER => ['A valid Idempotency-Key header (16-128 characters) is required.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fingerprint(array $payload): string
    {
        $normalized = $payload;
        ksort($normalized);

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (string) ($e->errorInfo[1] ?? '');

        return $sqlState === '23000' && in_array($driverCode, ['1062', '19'], true);
    }
}
