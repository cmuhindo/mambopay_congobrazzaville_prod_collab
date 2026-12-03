<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\VoucherRedemption;
use App\Support\ApiPagination;
use App\Support\AuthenticatedCustomerResolver;
use App\Support\CustomerVoucherWalletAuthorizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerRedemptionHistoryController extends Controller
{
    /**
     * Match historical redemption codes to the original wallet voucher code.
     * Settlement appends these suffixes when a voucher is redeemed.
     */
    private const NORMALIZE_SQL =
        "REGEXP_REPLACE(%s, '_(fully|partially)_redeemed_[0-9]+$', '')";

    private function customer(Request $request): ?Customer
    {
        $customer = AuthenticatedCustomerResolver::resolve($request);

        return $customer instanceof Customer ? $customer : null;
    }

    /**
     * Return only redemption rows whose normalised voucher code belongs
     * to a voucher owned by the authenticated recipient.
     */
    private function ownedRedemptions(Customer $customer): Builder
    {
        $ownedVoucherCodes = CustomerVoucherWalletAuthorizer::constrainToOwner(
            CustomerVoucher::query(),
            $customer
        )
            ->whereNotNull('voucher_code')
            ->where('voucher_code', '!=', '')
            ->selectRaw(sprintf(
                self::NORMALIZE_SQL,
                'customer_vouchers.voucher_code'
            ));

        return VoucherRedemption::query()->whereIn(
            DB::raw(sprintf(
                self::NORMALIZE_SQL,
                'voucher_redemptions.voucher_code'
            )),
            $ownedVoucherCodes
        );
    }

    private function redemptionData(VoucherRedemption $redemption): array
    {
        return [
            'id' => $redemption->id,
            'voucher_name' => $redemption->voucher_name,
            'amount' => $redemption->amount,
            'merchant_name' => $redemption->merchant_name,
            'outlet_name' => null,
            'created_at' => $redemption->created_at?->toIso8601String(),
            'status' => $redemption->status,
            'agent_name' => $redemption->agent_name,
            'txn_id' => $redemption->txn_id,

            // The existing redemption table stores a remainder code,
            // not a customer_voucher_id.
            'remainder_voucher_id' => null,
            'new_voucher_code' => $redemption->remainder_voucher_code,
            'new_voucher_amount' => null,

            'voucher' => [
                'name' => $redemption->voucher_name,
            ],
            'remainder' => $redemption->remainder_voucher_code
                ? [
                    'voucher_code' => $redemption->remainder_voucher_code,
                ]
                : null,
        ];
    }

    /**
     * GET /v1/customer/redemptions
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $customer = $this->customer($request);

        if (! $customer) {
            return RestApi::error(
                'Unauthenticated customer.',
                401,
                'UNAUTHENTICATED'
            );
        }

        $query = $this->ownedRedemptions($customer);

        $page = ApiPagination::paginate(
            $query,
            $request,
            'created_at',
            'desc'
        );

        $items = $page->getCollection()
            ->map(fn (VoucherRedemption $redemption) => $this->redemptionData($redemption))
            ->values()
            ->all();

        return RestApi::success(
            $items,
            'Customer redemption history',
            200,
            ApiPagination::meta($page)
        );
    }

    /**
     * GET /v1/customer/redemptions/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $customer = $this->customer($request);

        if (! $customer) {
            return RestApi::error(
                'Unauthenticated customer.',
                401,
                'UNAUTHENTICATED'
            );
        }

        $redemption = $this->ownedRedemptions($customer)->whereKey($id)->first();

        if (! $redemption) {
            return RestApi::error(
                'Redemption not found.',
                404,
                'NOT_FOUND'
            );
        }

        return RestApi::success(
            $this->redemptionData($redemption),
            'Customer redemption details'
        );
    }

    /**
     * GET /v1/customer/vouchers/{voucherId}/redemptions
     */
    public function indexForVoucher(
        Request $request,
        int $voucherId
    ): JsonResponse {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $customer = $this->customer($request);

        if (! $customer) {
            return RestApi::error(
                'Unauthenticated customer.',
                401,
                'UNAUTHENTICATED'
            );
        }

        $voucher = CustomerVoucherWalletAuthorizer::constrainToOwner(
            CustomerVoucher::query(),
            $customer
        )->whereKey($voucherId)->first();

        if (! $voucher) {
            return RestApi::error(
                'Voucher not found.',
                404,
                'NOT_FOUND'
            );
        }

        $normalisedCodeSql = sprintf(
            self::NORMALIZE_SQL,
            'voucher_redemptions.voucher_code'
        );

        $query = VoucherRedemption::query()
            ->whereRaw(
                "{$normalisedCodeSql} = " . sprintf(
                    self::NORMALIZE_SQL,
                    '?'
                ),
                [$voucher->voucher_code]
            );

        $page = ApiPagination::paginate(
            $query,
            $request,
            'created_at',
            'desc'
        );

        $items = $page->getCollection()
            ->map(fn (VoucherRedemption $redemption) => $this->redemptionData($redemption))
            ->values()
            ->all();

        return RestApi::success(
            $items,
            'Voucher redemption history',
            200,
            ApiPagination::meta($page)
        );
    }
}
