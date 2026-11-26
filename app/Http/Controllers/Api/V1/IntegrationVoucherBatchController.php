<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerPaymentAttempt;
use App\Models\CustomerVoucherBatch;
use App\Services\CustomerVoucherBatchService;
use App\Support\Msisdn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class IntegrationVoucherBatchController extends Controller
{
    public function store(Request $request, CustomerVoucherBatchService $service): JsonResponse
    {
        if (!$this->hasValidBearerToken($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'idempotency_key' => ['required', 'uuid'],
            'payer_provider' => ['required', 'in:MTN,AIRTEL'],
            'payer_msisdn' => ['required', 'string', 'max:30'],
            'voucher_amount' => ['required', 'integer', 'min:1', 'max:10000000'],
            'voucher_validity_id' => ['required', 'integer', 'min:1'],
            'recipient_msisdns' => ['required', 'array', 'min:2', 'max:10'],
            'recipient_msisdns.*' => ['required', 'string', 'max:30'],
            'voucher_type' => ['required', 'in:SINGLE,MULTIPLE'],
            'categories' => ['required', 'array', 'min:1', 'max:5'],
            'categories.*.category_id' => ['required', 'integer', 'min:1'],
            'categories.*.merchant_id' => ['nullable', 'string', 'max:64'],
            'merchant_id' => ['nullable', 'string', 'max:64'],
            'custom_message' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Invalid request',
                'details' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();

        try {
            $payer = Msisdn::normalize($data['payer_msisdn']);
            $localPrefix = substr($payer, 3, 2);
            $expectedProvider = match ($localPrefix) {
                '04', '05' => 'AIRTEL',
                '06' => 'MTN',
                default => null,
            };
            if ($expectedProvider === null || $expectedProvider !== $data['payer_provider']) {
                return response()->json([
                    'error' => 'payer_provider does not match the supported payer_msisdn prefix',
                ], 422);
            }

            $owner = $this->resolveOwner($payer, $data['payer_provider']);
            if (!$owner) {
                return response()->json([
                    'error' => 'No customer account is linked to this payer number and provider',
                ], 404);
            }

            $data['payer_msisdn'] = $payer;
            $quote = $service->quote($owner, $data);
            $quoteToken = $quote['quote_token'] ?? null;

            // An existing pending/unknown batch is returned without resubmitting a charge.
            if (!$quoteToken) {
                $batchId = (int) data_get($quote, 'batch.id', 0);
                if ($batchId < 1) {
                    return response()->json([
                        'error' => 'An existing batch prevents a new payment request',
                        'status' => data_get($quote, 'batch.status'),
                    ], 409);
                }

                $batch = CustomerVoucherBatch::find($batchId);
                if (!$batch) {
                    return response()->json(['error' => 'Batch not found'], 404);
                }

                return response()->json($this->batchPayload($batch), 202);
            }

            $service->submit($owner, [
                'quote_token' => $quoteToken,
                'idempotency_key' => $data['idempotency_key'],
            ]);

            $batch = CustomerVoucherBatch::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();
            if (!$batch) {
                return response()->json([
                    'error' => 'Batch request was accepted but its status is not available yet',
                    'reference' => $data['idempotency_key'],
                ], 202);
            }

            return response()->json($this->batchPayload($batch), 202);
        } catch (ValidationException $exception) {
            return response()->json([
                'error' => 'Group voucher could not be initiated',
                'details' => $exception->errors(),
            ], 422);
        } catch (HttpExceptionInterface $exception) {
            return response()->json([
                'error' => $exception->getMessage() ?: 'Group voucher request was rejected',
            ], $exception->getStatusCode());
        } catch (\Throwable $exception) {
            // Do not log the bearer token or raw payment request.
            report($exception);

            return response()->json([
                'error' => 'Group voucher request could not be processed',
                'reference' => $data['idempotency_key'],
            ], 500);
        }
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        if (!$this->hasValidBearerToken($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $batch = CustomerVoucherBatch::query()
            ->where('idempotency_key', $reference)
            ->first();

        if (!$batch) {
            return response()->json(['error' => 'Group voucher request not found'], 404);
        }

        // Read-only: scheduled payment jobs/pollers own provider checks. Repeated API
        // status requests must not enqueue another collection prompt.
        return response()->json($this->batchPayload($batch), 200);
    }

    private function hasValidBearerToken(Request $request): bool
    {
        $expected = (string) config('services.voucher_topups.api_token');
        $provided = (string) $request->bearerToken();

        return $expected !== ''
            && $provided !== ''
            && hash_equals($expected, $provided);
    }

    private function resolveOwner(string $payerMsisdn, string $provider): ?Customer
    {
        $customerIds = DB::table('customers')
            ->where('msisdn', $payerMsisdn)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $linkedIds = DB::table('linked_mobilemoney_numbers')
            ->where('msisdn', $payerMsisdn)
            ->where('provider', $provider)
            ->pluck('customer_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $ids = array_values(array_unique(array_merge($customerIds, $linkedIds)));
        if (count($ids) !== 1) {
            return null;
        }

        return Customer::find($ids[0]);
    }

    private function batchPayload(CustomerVoucherBatch $batch): array
    {
        $batch->refresh();
        $attempt = $batch->payment_attempt_id
            ? CustomerPaymentAttempt::find($batch->payment_attempt_id)
            : null;
        $state = strtolower((string) $batch->state);
        $paymentStatus = match ($state) {
            'issued' => 'SUCCESSFUL',
            'failed' => 'FAILED',
            'pending' => 'PENDING',
            'unknown' => 'UNKNOWN',
            default => strtoupper($state),
        };

        return [
            'reference' => (string) $batch->idempotency_key,
            'batch_id' => (int) $batch->id,
            'state' => $state,
            'payment_status' => $paymentStatus,
            'transaction_status' => $attempt
                ? strtoupper((string) $attempt->status)
                : 'NOT_STARTED',
            'payer_provider' => (string) $batch->payer_provider,
            'amount' => (string) $batch->aggregate_amount,
            'currency' => 'XAF',
            'recipient_count' => (int) $batch->recipient_count,
            'issued_vouchers_count' => $batch->items()->where('state', 'issued')->count(),
            'provider_transaction_id' => $attempt?->provider_transaction_id,
            'failure_reason' => $attempt?->failure_reason,
            'created_at' => optional($batch->created_at)->toIso8601String(),
            'transaction_requested_at' => optional($attempt?->requested_at)->toIso8601String(),
            'transaction_completed_at' => optional($attempt?->completed_at)->toIso8601String(),
        ];
    }
}
