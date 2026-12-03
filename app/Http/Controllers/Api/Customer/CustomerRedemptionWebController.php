<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Customer\StoreCustomerVoucherRedemptionRequest;
use App\Http\Responses\RestApi;
use App\Models\Agent;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\VoucherRedemption;
use App\Models\WebCustomerCredential;
use App\Services\ProductionVoucherMethodUnavailableException;
use App\Services\StagingVoucherRedemptionGateway;
use App\Support\AuthenticatedCustomerResolver;
use App\Support\CustomerVoucherWalletAuthorizer;
use App\Support\WebCustomerPurchaseEnvelope;
use App\Support\XafAmount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Web customer redemption through staging redeemVoucherByCustomer().
 *
 * Only a WebCustomerCredential may enter. Any other caller is rejected
 * here. This file does not call the development redemption engine.
 */
class CustomerRedemptionWebController extends Controller
{
    /**
     * Staging VoucherRedemption statuses whose payout outcome is not final.
     * The cache lock below is only a short same-store guard. The row check
     * is what stops a second payout after the first row exists.
     */
    private const FINAL_PAYOUT_STATUSES = [
        'PAYOUT SUCCESSFUL',
        'PAYOUT FAILED',
        'FAILED - LOW BALANCE OR LIMIT',
    ];

    public function store(StoreCustomerVoucherRedemptionRequest $request, $id): JsonResponse
    {
        if (! $request->attributes->get('web_customer_credential')
            instanceof WebCustomerCredential) {
            return RestApi::error(
                'This redemption endpoint requires a web customer account.',
                403,
                'WEB_CUSTOMER_REQUIRED'
            );
        }

        return $this->storeThroughStaging($request, $id);
    }

    /**
     * Staging does not check ownership and keeps the voucher active until
     * CheckMobileMoneyDepositStatus confirms the payout, so ownership and the
     * unresolved-payout guard are enforced here before delegating.
     */
    private function storeThroughStaging(StoreCustomerVoucherRedemptionRequest $request, $id): JsonResponse
    {
        $customer = AuthenticatedCustomerResolver::resolve($request);
        if ($customer === null) {
            return RestApi::error('Unauthenticated', 401, 'UNAUTHENTICATED');
        }

        $validated = $request->validated();

        $voucher = CustomerVoucherWalletAuthorizer::constrainToOwner(CustomerVoucher::query(), $customer)
            ->whereKey((int) $id)
            ->first();
        if ($voucher === null) {
            return RestApi::error('Voucher not found', 404, 'NOT_FOUND');
        }

        if ($voucher->status !== 'active') {
            return RestApi::error('This voucher cannot be redeemed.', 409, 'VOUCHER_NOT_REDEEMABLE');
        }

        $agentCode = (string) $validated['agent_code'];
        $agent = Agent::query()
            ->where('agent_code', $agentCode)
            ->where('status', 'active')
            ->first();
        if ($agent === null) {
            return RestApi::error('Agent code is not valid.', 422, 'INVALID_AGENT');
        }

        $lock = Cache::lock('web-customer-redemption:'.$voucher->id, 30);
        if (! $lock->get()) {
            return RestApi::error('A redemption for this voucher is already in progress.', 409, 'REDEMPTION_IN_PROGRESS');
        }

        try {
            $unresolved = VoucherRedemption::query()
                ->where('voucher_code', $voucher->voucher_code)
                ->whereNotIn('status', self::FINAL_PAYOUT_STATUSES)
                ->exists();
            if ($unresolved) {
                return RestApi::error('A redemption for this voucher is awaiting payout confirmation.', 409, 'REDEMPTION_PENDING');
            }

            $legacy = Request::create('/', 'POST', $this->stagingRedemptionEnvelope(
                $customer,
                $voucher,
                $agentCode,
                (int) $validated['amount']
            ));

            try {
                $response = app(StagingVoucherRedemptionGateway::class)->redeemByCustomer($legacy);
            } catch (ProductionVoucherMethodUnavailableException) {
                return RestApi::error('Redemption is not available.', 503, 'SERVICE_UNAVAILABLE');
            } catch (Throwable $e) {
                Log::error('Web customer redemption failed downstream', [
                    'customer_id' => $customer->id,
                    'voucher_id' => $voucher->id,
                    'exception' => $e::class,
                ]);

                return RestApi::error(
                    'The redemption outcome is uncertain. Check redemption history before retrying.',
                    503,
                    'REDEMPTION_OUTCOME_UNKNOWN'
                );
            }

            $payload = json_decode((string) $response->getContent(), true);
            $result = is_array($payload)
                ? WebCustomerPurchaseEnvelope::argument($payload, 'redeem_voucher_by_customer_result')
                : null;

            $redemptionId = is_array($payload)
                ? WebCustomerPurchaseEnvelope::argument($payload, 'redemption_id')
                : null;

            if ($result === 'REDEEMED' || $result === 'PARTIALLY_REDEEMED') {
                if (!is_numeric($redemptionId) || (int) $redemptionId < 1) {
                    Log::error('Customer redemption accepted by legacy flow but redemption ID was missing.', [
                        'voucher_id' => $voucher->id,
                        'result' => $result,
                    ]);

                    return RestApi::error(
                        'The redemption was submitted but its reference could not be confirmed. Check redemption history before retrying.',
                        503,
                        'REDEMPTION_OUTCOME_UNKNOWN'
                    );
                }

                return $this->acceptedRedemption(
                    $voucher,
                    (int) $validated['amount'],
                    $result,
                    (int) $redemptionId
                );
            }

            if ($result === 'FAILED') {
                $reason = WebCustomerPurchaseEnvelope::argument($payload, 'failure_reason');

                return RestApi::error(
                    $reason !== null && $reason !== '' ? $reason : 'This voucher cannot be redeemed.',
                    422,
                    'REDEMPTION_REJECTED'
                );
            }

            if ($result !== null && str_starts_with($result, 'code invalide')) {
                return RestApi::error('Agent code is not valid.', 422, 'INVALID_AGENT');
            }

            if ($result !== null && str_starts_with($result, 'Bon incompatible')) {
                return RestApi::error('This agent cannot redeem the voucher.', 422, 'AGENT_NOT_ALLOWED');
            }

            if (is_array($payload) && WebCustomerPurchaseEnvelope::argument($payload, 'error') !== null) {
                return RestApi::error('Redemption request was not accepted.', 422, 'VALIDATION_ERROR');
            }

            return RestApi::error('Redemption could not be completed.', 500, 'SERVER_ERROR');
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function stagingRedemptionEnvelope(Customer $customer, CustomerVoucher $voucher, string $agentCode, int $amount): array
    {
        return [
            'arguments' => [
                $this->stagingArgument('redeem_amount', (string) $amount),
                $this->stagingArgument('agent_code', $agentCode),
                $this->stagingArgument('voucher_code', (string) $voucher->voucher_code),
                $this->stagingArgument('ACCOUNT_HOLDER_MSISDN', WebCustomerPurchaseEnvelope::productionMsisdn((string) $customer->msisdn)),
            ],
            'languageCode' => 'fr',
            'sessionIdentifier' => 'web-customer-redeem-'.Str::uuid()->toString(),
            'journeyIdentifier' => 'web-customer-redeem-'.Str::uuid()->toString(),
        ];
    }

    /**
     * @return array{key: array{value: string}, value: array{value: string}}
     */
    private function stagingArgument(string $key, string $value): array
    {
        return [
            'key' => ['value' => $key],
            'value' => ['value' => $value],
        ];
    }

    /**
     * Reports the redemption row staging created. The payout outcome is read
     * from that row only; a REDEEMED result is not payout confirmation.
     */
    private function acceptedRedemption(CustomerVoucher $voucher, int $amount, string $result, int $redemptionId): JsonResponse
    {
        return RestApi::success([
            'voucher_id' => $voucher->id,
            'redemption_id' => $redemptionId,
            'amount' => $amount,
            'redemption_type' => match ($result) {
                'REDEEMED' => 'full',
                'PARTIALLY_REDEEMED' => 'partial',
                default => 'unknown',
            },
            'status' => 'PENDING_CONFIRMATION',
            'payout_status' => 'PENDING',
        ], 'Redemption submitted', 202);
    }
}
