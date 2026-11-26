<?php

namespace App\Http\Controllers\Api\WebCustomer;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateWebCustomerToken;
use App\Jobs\CheckVoucherTopupStatus;
use App\Jobs\SendMoMoApiRequest;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\CustomerVoucherTopup;
use App\Services\VoucherTopupService;
use App\Services\WebCustomerAuth\WebCustomerMsisdn;
use App\Support\CustomerVoucherWalletAuthorizer;
use App\Support\CustomerPurchaseAuthorizer;
use App\Support\CongoMsisdn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerVoucherTopupController extends Controller
{
    private function customer(Request $request): Customer
    {
        $customer = $request->attributes->get(
            AuthenticateWebCustomerToken::CUSTOMER_ATTRIBUTE
        );

        abort_unless($customer instanceof Customer, 401, 'Unauthenticated.');

        return $customer;
    }

    private function ownedVoucher(
        Request $request,
        int $voucherId
    ): CustomerVoucher {
        $customer = $this->customer($request);

        $voucher = CustomerVoucher::query()->find($voucherId);

        abort_unless(
            $voucher !== null
                && (
                    CustomerVoucherWalletAuthorizer::owns($customer, $voucher)
                    || CustomerPurchaseAuthorizer::purchasedBy($customer, $voucher)
                ),
            404,
            'Voucher not found.'
        );

        return $voucher;
    }

    private function topupData(CustomerVoucherTopup $topup): array
    {
        return [
            'id' => $topup->id,
            'voucher_id' => $topup->customer_voucher_id,
            'topup_reference' => $topup->topup_reference,
            'amount' => $topup->amount,
            'currency' => $topup->currency,
            'status' => $topup->status,
            'payment_method' => $topup->payment_method,
            'payment_provider' => $topup->payment_provider,
            'previous_amount' => $topup->previous_amount,
            'new_amount' => $topup->new_amount,
            'failure_reason' => $topup->failure_reason,
            'created_at' => $topup->created_at,
            'completed_at' => $topup->completed_at,
        ];
    }

    public function index(Request $request, int $voucherId): JsonResponse
    {
        $voucher = $this->ownedVoucher($request, $voucherId);

        $topups = $voucher->topups()
            ->latest('id')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 100));

        return response()->json([
            'success' => true,
            'data' => array_map(
                fn (CustomerVoucherTopup $topup) => $this->topupData($topup),
                $topups->items()
            ),
            'meta' => [
                'current_page' => $topups->currentPage(),
                'per_page' => $topups->perPage(),
                'last_page' => $topups->lastPage(),
                'total' => $topups->total(),
            ],
        ]);
    }

    public function store(Request $request, int $voucherId): JsonResponse
    {
        $validated = $request->validate([
            'topup_amount' => ['required', 'integer', 'min:1'],
        ]);

        $voucher = $this->ownedVoucher($request, $voucherId);
        $customer = $this->customer($request);

        $payerMsisdn = WebCustomerMsisdn::canonical(
            (string) $customer->msisdn
        );

        if ($payerMsisdn === null) {
            throw ValidationException::withMessages([
                'payer' => 'The customer MSISDN is invalid.',
            ]);
        }

        if (! CongoMsisdn::isMtnMobile($payerMsisdn)) {
            throw ValidationException::withMessages([
                'payer' => 'Voucher top-up requires an MTN Congo number.',
            ]);
        }

        $amount = (int) $validated['topup_amount'];
        $reference = (string) Str::uuid();

        $topup = app(VoucherTopupService::class)->createPending(
            $voucher,
            $reference,
            $amount,
            $payerMsisdn,
            null,
            null
        );

        SendMoMoApiRequest::dispatch(
            $payerMsisdn,
            $amount,
            $reference
        );

        CheckVoucherTopupStatus::dispatch($reference)
            ->delay(now()->addSeconds(10));

        return response()->json([
            'success' => true,
            'message' => 'Top-up initiated. Payment confirmation is pending.',
            'data' => $this->topupData($topup),
        ], 202);
    }

    public function show(
        Request $request,
        int $voucherId,
        string $reference
    ): JsonResponse {
        $voucher = $this->ownedVoucher($request, $voucherId);

        $topup = $voucher->topups()
            ->where('topup_reference', $reference)
            ->first();

        abort_unless($topup !== null, 404, 'Top-up not found.');

        return response()->json([
            'success' => true,
            'data' => $this->topupData($topup),
        ]);
    }
}
