<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\CustomerVoucher;
use App\Support\AuthenticatedCustomerResolver;
use App\Support\CustomerVoucherWalletAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class CustomerAgentCodeController extends Controller
{
    public function showByCode(Request $request, string $agent_code): JsonResponse
    {
        $customer = AuthenticatedCustomerResolver::resolve($request);

        if ($customer === null) {
            return response()->json([
                'message' => 'Unauthenticated.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        }

        $voucherId = $request->query('voucher_id');

        if (! is_scalar($voucherId) || ! ctype_digit((string) $voucherId)
            || (int) $voucherId < 1) {
            return response()->json([
                'message' => 'A valid voucher_id is required.',
                'code' => 'INVALID_VOUCHER_ID',
            ], 422);
        }

        $voucher = CustomerVoucherWalletAuthorizer::constrainToOwner(
            CustomerVoucher::query(),
            $customer
        )->whereKey((int) $voucherId)->first();

        if ($voucher === null) {
            return response()->json([
                'message' => 'Voucher not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ($voucher->status !== 'active') {
            return $this->ineligible('VOUCHER_NOT_REDEEMABLE');
        }

        $agent = Agent::query()
            ->where('agent_code', trim($agent_code))
            ->where('status', 'active')
            ->first();

        if ($agent === null) {
            return $this->ineligible('INVALID_AGENT');
        }

        try {
            $category = $agent->category;

            if ($category === null) {
                return $this->ineligible('AGENT_CATEGORY_UNAVAILABLE');
            }

            $categoryId = (int) $category->id;
            $categoryLink = null;

            if (strtoupper((string) $voucher->voucher_type) === 'MULTIPLE') {
                $categoryLink = $voucher->categories()
                    ->where('category_id', $categoryId)
                    ->first();

                if ($categoryLink === null) {
                    return $this->ineligible('AGENT_NOT_ALLOWED');
                }
            } elseif ((int) $voucher->voucher_id !== $categoryId) {
                return $this->ineligible('AGENT_NOT_ALLOWED');
            }

            $linkedMerchantId = $categoryLink?->merchant_id;

            $lockedMerchantId = $linkedMerchantId
                ?: ($voucher->locked_merchant_id
                    ?: (is_numeric($voucher->merchant_id)
                        ? (int) $voucher->merchant_id
                        : null));

            $merchantIsLocked = $linkedMerchantId !== null
                ? true
                : filter_var(
                    $voucher->merchant_locked,
                    FILTER_VALIDATE_BOOLEAN
                );

            if (
                $merchantIsLocked
                && (
                    ! $lockedMerchantId
                    || (int) $lockedMerchantId !== (int) $agent->merchant_id
                )
            ) {
                return $this->ineligible('MERCHANT_NOT_ALLOWED');
            }
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Eligibility could not be checked.',
                'code' => 'ELIGIBILITY_CHECK_FAILED',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'eligible' => true,
                'voucher_id' => (int) $voucher->id,
                'agent_code' => (string) $agent->agent_code,
                'reason' => null,
            ],
        ]);
    }

    private function ineligible(string $reason): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'eligible' => false,
                'reason' => $reason,
            ],
        ]);
    }
}
