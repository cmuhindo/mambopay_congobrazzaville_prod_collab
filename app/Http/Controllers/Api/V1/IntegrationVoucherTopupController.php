<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\CheckVoucherTopupStatus;
use App\Jobs\SendMoMoApiRequest;
use App\Models\CustomerVoucher;
use App\Models\CustomerVoucherTopup;
use App\Services\VoucherTopupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class IntegrationVoucherTopupController extends Controller
{
    /**
     * Start a mobile-money collection for a voucher top-up.
     *
     * Request:
     * {
     *   "voucher_id": 4275,
     *   "amount": "100",
     *   "phone_number": "242067077777",
     *   "reference": "partner-order-unique-123"
     * }
     */
    public function store(
        Request $request,
        VoucherTopupService $topupService
    ): JsonResponse {
        if (! $this->hasValidBearerToken($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'voucher_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'phone_number' => ['required', 'string', 'max:30'],
            // Caller must reuse this reference if retrying the same request.
            'reference' => ['required', 'string', 'min:8', 'max:100', 'regex:/^[A-Za-z0-9._:-]+$/'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Invalid request',
                'details' => $validator->errors(),
            ], 422);
        }

        $phoneNumber = preg_replace('/\D+/', '', $request->input('phone_number'));
        $reference = $request->input('reference');
        $amount = (float) $request->input('amount');

        // This API is for Congo-Brazzaville numbers in international format.
        if (! preg_match('/^242\d{9}$/', $phoneNumber)) {
            return response()->json([
                'error' => 'phone_number must be in 242XXXXXXXXX format',
            ], 422);
        }

        /*
         * Match the existing top-up flow's account rule: the supplied number
         * must be the voucher sender or receiver. Do not accept a voucher ID
         * alone as authorization to top it up.
         */
        $voucher = CustomerVoucher::query()
            ->whereKey((int) $request->input('voucher_id'))
            ->where(function ($query) use ($phoneNumber) {
                $query->where('sender_msisdn', $phoneNumber)
                    ->orWhere('receiver_msisdn', $phoneNumber);
            })
            ->first();

        if (! $voucher) {
            return response()->json([
                'error' => 'Voucher not found for this phone number',
            ], 404);
        }

        /*
         * Idempotency: an already recorded reference must never trigger a
         * second collection request. It may only be reused for the exact
         * same voucher, amount and payer.
         */
        $existing = CustomerVoucherTopup::query()
            ->where('topup_reference', $reference)
            ->first();

        if ($existing) {
            $sameRequest =
                (int) $existing->customer_voucher_id === (int) $voucher->id
                && (float) $existing->amount === $amount
                && (string) $existing->payer_msisdn === $phoneNumber;

            if (! $sameRequest) {
                return response()->json([
                    'error' => 'reference has already been used for a different top-up',
                ], 409);
            }

            return response()->json(
                $this->topupResponse($existing, $voucher),
                200
            );
        }

        try {
            $topup = $topupService->createPending(
                voucher: $voucher,
                reference: $reference,
                amount: $amount,
                payerMsisdn: $phoneNumber,
            );

            // Reuse the existing payment initiation and status polling jobs.
            SendMoMoApiRequest::dispatch($phoneNumber, $amount, $reference);
            CheckVoucherTopupStatus::dispatch($reference)
                ->delay(now()->addSeconds(10));

            return response()->json(
                $this->topupResponse($topup, $voucher),
                202
            );
        } catch (ValidationException $exception) {
            return response()->json([
                'error' => 'Top-up could not be started',
                'details' => $exception->errors(),
            ], 422);
        } catch (\Throwable $exception) {
            // Avoid logging the bearer token, phone number or payment payload.
            report($exception);

            return response()->json([
                'error' => 'Top-up request could not be processed',
                'reference' => $reference,
            ], 500);
        }
    }

    /**
     * Get status for a previously submitted top-up.
     */
    public function show(Request $request, string $reference): JsonResponse
    {
        if (! $this->hasValidBearerToken($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if (
            strlen($reference) > 100
            || ! preg_match('/^[A-Za-z0-9._:-]+$/', $reference)
        ) {
            return response()->json(['error' => 'Invalid reference'], 422);
        }

        $topup = CustomerVoucherTopup::query()
            ->where('topup_reference', $reference)
            ->first();

        if (! $topup) {
            return response()->json(['error' => 'Top-up not found'], 404);
        }

        $voucher = CustomerVoucher::query()
            ->whereKey($topup->customer_voucher_id)
            ->first();

        return response()->json(
            $this->topupResponse($topup, $voucher),
            200
        );
    }

    private function hasValidBearerToken(Request $request): bool
    {
        $expected = (string) config('services.voucher_topups.api_token');
        $provided = (string) $request->bearerToken();

        return $expected !== ''
            && $provided !== ''
            && hash_equals($expected, $provided);
    }

    private function topupResponse(
        CustomerVoucherTopup $topup,
        ?CustomerVoucher $voucher
    ): array {
        return [
            'reference' => (string) $topup->topup_reference,
            'topup_id' => (int) $topup->id,
            'voucher_id' => (int) $topup->customer_voucher_id,
            'topup_amount' => (string) $topup->amount,
            'currency' => (string) $topup->currency,
            'status' => strtoupper((string) $topup->status),
            'previous_amount' => $topup->previous_amount === null
                ? null
                : (string) $topup->previous_amount,
            'new_amount' => $topup->new_amount === null
                ? null
                : (string) $topup->new_amount,
            'current_voucher_amount' => $voucher
                ? (string) $voucher->amount
                : null,
            'failure_reason' => $topup->failure_reason,
            'created_at' => optional($topup->created_at)->toIso8601String(),
            'completed_at' => optional($topup->completed_at)->toIso8601String(),
        ];
    }
}
