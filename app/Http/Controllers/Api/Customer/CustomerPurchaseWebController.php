<?php

namespace App\Http\Controllers\Api\Customer;

use App\Exceptions\CustomerPurchaseException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Customer\StoreCustomerPurchaseCancellationRequest;
use App\Http\Requests\Api\Customer\StoreCustomerPurchaseRequest;
use App\Http\Resources\CustomerPurchaseResource;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\BulkOrderItem;
use App\Models\Merchant;
use App\Models\VoucherCategory;
use App\Models\voucherValidity;
use App\Models\WebCustomerCredential;
use App\Services\CustomerCollectionIdempotencyService;
use App\Services\ProductionVoucherMethodUnavailableException;
use App\Services\StagingVoucherPurchaseGateway;
use App\Support\ApiPagination;
use App\Support\AuthenticatedCustomerResolver;
use App\Support\CongoMsisdn;
use App\Support\CongoVoucherRecipientMsisdn;
use App\Support\CustomerPurchaseAuthorizer;
use App\Support\MsisdnMask;
use App\Support\WebCustomerPurchaseEnvelope;
use App\Support\WebCustomerPurchaseFee;
use App\Support\XafAmount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Web purchase adapter.
 *
 * A WebCustomerCredential is translated into the createVoucherViaApp()
 * envelope and handed to the active CustomerVoucherController. An app
 * customer token keeps the existing purchase controllers.
 */
class CustomerPurchaseWebController extends Controller
{
    public function quote(StoreCustomerPurchaseRequest $request): JsonResponse
    {
        if (! $this->isWebCustomer($request)) {
            $this->bindCanonicalCustomer($request);

            return app(CustomerPurchaseController::class)->quote($request);
        }

        $customer = $this->requireCustomer($request);

        try {
            $quote = $this->webQuote($customer, $request->validated());
        } catch (CustomerPurchaseException $e) {
            return RestApi::error($e->getMessage(), $e->httpStatus, $e->errorCode, $e->errors);
        }

        return RestApi::success($quote, 'Purchase quote');
    }

    public function store(StoreCustomerPurchaseRequest $request): JsonResponse
    {
        if (! $this->isWebCustomer($request)) {
            $this->bindCanonicalCustomer($request);

            return app(CustomerPurchaseController::class)->store($request);
        }

        $customer = $this->requireCustomer($request);
        $validated = $request->validated();

        return app(CustomerCollectionIdempotencyService::class)->remember(
            $customer,
            $request->header(CustomerCollectionIdempotencyService::HEADER),
            $this->fingerprint($customer, $validated),
            function () use ($customer, $validated) {
                return $this->purchaseThroughProduction($customer, $validated);
            }
        );
    }

    public function index(Request $request): JsonResponse
    {
        $customer = $this->requireCustomer($request);

        $page = ApiPagination::paginate(
            CustomerPurchaseAuthorizer::constrainToPurchaser(
                CustomerVoucher::query(),
                $customer
            )->latest('id'),
            $request
        );

        $body = $this->isWebCustomer($request)
            ? $page->getCollection()
                ->map(fn (CustomerVoucher $voucher) => $this->webPurchaseBody($voucher, $request))
                ->values()
                ->all()
            : CustomerPurchaseResource::collection($page->getCollection())->resolve($request);

        return RestApi::success(
            $body,
            'Purchase history',
            200,
            ApiPagination::meta($page)
        );
    }

    public function show(Request $request, $id): JsonResponse
    {
        $customer = $this->requireCustomer($request);

        $purchase = CustomerPurchaseAuthorizer::constrainToPurchaser(
            CustomerVoucher::query(),
            $customer
        )->whereKey($id)->first();

        if (! $purchase) {
            return RestApi::error('Purchase not found', 404, 'NOT_FOUND');
        }

        $body = $this->isWebCustomer($request)
            ? $this->webPurchaseBody($purchase, $request)
            : (new CustomerPurchaseResource($purchase))->resolve($request);

        if ($this->isWebCustomer($request)) {
            $isOwnedBulkVoucher = BulkOrderItem::query()
                ->where('customer_voucher_id', $purchase->getKey())
                ->whereHas('bulkOrder', function ($query) use ($customer) {
                    $query->where('customer_id', $customer->getKey());
                })
                ->exists();

            if ($isOwnedBulkVoucher) {
                $voucherCode = $purchase->getAttribute('voucher_code');

                if ($voucherCode !== null && $voucherCode !== '') {
                    $body['voucher_code'] = (string) $voucherCode;
                }
            }
        }

        return RestApi::success($body, 'Purchase details');
    }

    public function cancel(StoreCustomerPurchaseCancellationRequest $request, $id): JsonResponse
    {
        if (! $this->isWebCustomer($request)) {
            $this->bindCanonicalCustomer($request);

            return app(CustomerPurchaseCancellationController::class)->store($request, $id);
        }

        $customer = $this->requireCustomer($request);
        $purchase = CustomerPurchaseAuthorizer::constrainToPurchaser(
            CustomerVoucher::query(),
            $customer
        )->whereKey($id)->first();

        if (! $purchase) {
            return RestApi::error('Purchase not found', 404, 'NOT_FOUND');
        }

        return app(CustomerCollectionIdempotencyService::class)->remember(
            $customer,
            $request->header(CustomerCollectionIdempotencyService::HEADER),
            [
                'operation' => 'web.customer.purchase.cancel',
                'purchase_id' => (int) $purchase->id,
            ],
            function () use ($customer, $purchase) {
                return $this->cancelThroughProduction($customer, $purchase);
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function webQuote(Customer $customer, array $input): array
    {
        $amount = (int) $input['amount'];
        if ($amount < 10 || $amount > 1000000) {
            throw ValidationException::withMessages([
                'amount' => ['Amount must be a whole XAF value between 10 and 1000000.'],
            ]);
        }

        $receiver = CongoVoucherRecipientMsisdn::canonical(
            (string) $input['receiver_msisdn']
        );

        $account = CongoVoucherRecipientMsisdn::canonical(
            (string) $customer->msisdn
        );

        if ($receiver === null
            || $account === null
            || ! CongoMsisdn::isMtnMobile($account)
            || ($receiver === $account && ! CongoMsisdn::isMtnMobile($receiver))) {
            throw ValidationException::withMessages([
                'receiver_msisdn' => ['Enter a valid mobile number for the selected country.'],
            ]);
        }

        $offeringId = $input['offering_id'] ?? null;
        if ($offeringId !== null && $offeringId !== '') {
            $offering = \App\Support\CustomerOfferingVisibility::purchaseableForCustomer((int) $offeringId);
            if ($offering === null) {
                throw ValidationException::withMessages([
                    'offering_id' => ['The selected offering is not available.'],
                ]);
            }
        }

        $category = VoucherCategory::query()->find((int) $input['category_id']);
        $validity = voucherValidity::query()->find((int) $input['validity_id']);
        $merchant = null;
        $merchantId = $input['merchant_id'] ?? null;
        if ($merchantId !== null && $merchantId !== '') {
            $merchant = Merchant::query()->find((int) $merchantId);
        }

        $fees = WebCustomerPurchaseFee::totalFees($amount);
        $sender = WebCustomerPurchaseEnvelope::productionMsisdn((string) $customer->msisdn);

        return [
            'amount' => $amount,
            'purchase_fee' => $fees,
            'collection_amount' => $amount + $fees,
            'currency' => (string) config('momo.currency', 'XAF'),
            'is_self' => CongoMsisdn::matches($sender, $receiver),
            'receiver_display' => '••••'.MsisdnMask::suffix($receiver),
            'category_id' => $category?->id,
            'category_name' => $category?->category_name,
            'merchant_id' => $merchant?->id,
            'merchant_name' => $merchant?->merchant_name,
            'outlet_id' => null,
            'outlet_name' => null,
            'offering_id' => $input['offering_id'] ?? null,
            'target_scope' => $merchant === null ? 'category' : 'merchant',
            'redeemable_at' => $merchant?->merchant_name ?? $category?->category_name,
            'validity_id' => (int) $input['validity_id'],
            'validity_name' => $validity?->validity_name,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function purchaseThroughProduction(Customer $customer, array $validated): JsonResponse
    {
        $legacy = Request::create('/', 'POST', WebCustomerPurchaseEnvelope::make($customer, $validated));

        // Internal marker for gifts constructed by the authenticated web purchase flow.
        $recipient = CongoVoucherRecipientMsisdn::canonical((string) $validated['receiver_msisdn']);
        $account = CongoVoucherRecipientMsisdn::canonical((string) $customer->msisdn);

        if ($recipient !== null && $account !== null && $recipient !== $account) {
            $legacy->attributes->set('mambopay_trusted_web_gift', true);
        }

        try {
            $response = app(StagingVoucherPurchaseGateway::class)->createVoucher($legacy);
        } catch (ProductionVoucherMethodUnavailableException) {
            return RestApi::error('Purchase is not available.', 503, 'SERVICE_UNAVAILABLE');
        }
        $payload = json_decode($response->getContent(), true);
        if (! is_array($payload)) {
            return RestApi::error('Purchase could not be completed.', 500, 'SERVER_ERROR');
        }

        $result = WebCustomerPurchaseEnvelope::argument($payload, 'create_voucher_result');
        if ($result !== 'SUCCEEDED') {
            $reason = WebCustomerPurchaseEnvelope::argument($payload, 'failure_reason')
                ?? WebCustomerPurchaseEnvelope::argument($payload, 'create_voucher_failure_reason')
                ?? 'Purchase was not accepted.';

            return RestApi::error($reason, 422, 'VALIDATION_ERROR');
        }

        $voucher = CustomerVoucher::query()->find(
            WebCustomerPurchaseEnvelope::argument($payload, 'voucher_id')
        );
        if (! $voucher) {
            return RestApi::error('Purchase could not be completed.', 500, 'SERVER_ERROR');
        }

        $body = $this->webPurchaseBody($voucher, request());

        return RestApi::success($body, 'Collection initiated', 201);
    }

    private function cancelThroughProduction(Customer $customer, CustomerVoucher $purchase): JsonResponse
    {
        if ($purchase->voucher_code === null || $purchase->voucher_code === '') {
            return RestApi::error('This purchase cannot be cancelled yet.', 422, 'VALIDATION_ERROR');
        }

        $legacy = Request::create('/', 'POST', WebCustomerPurchaseEnvelope::cancellation(
            $customer,
            (string) $purchase->voucher_code
        ));
        try {
            $response = app(StagingVoucherPurchaseGateway::class)->cancelVoucher($legacy);
        } catch (ProductionVoucherMethodUnavailableException) {
            return RestApi::error('Cancellation is not available.', 503, 'SERVICE_UNAVAILABLE');
        }
        $payload = json_decode($response->getContent(), true);
        if (! is_array($payload)) {
            return RestApi::error('Cancellation could not be completed.', 500, 'SERVER_ERROR');
        }

        $result = WebCustomerPurchaseEnvelope::argument($payload, 'redeem_voucher_result');
        if ($result !== 'CANCELLED') {
            $reason = WebCustomerPurchaseEnvelope::argument($payload, 'failure_reason')
                ?? 'This purchase cannot be cancelled.';

            return RestApi::error($reason, 422, 'VALIDATION_ERROR');
        }

        $cancelled = $purchase->fresh() ?? $purchase;
        $body = $this->webPurchaseBody($cancelled, request());

        return RestApi::success($body, 'Voucher cancelled', 201);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function fingerprint(Customer $customer, array $validated): array
    {
        return [
            'category_id' => $validated['category_id'],
            'merchant_id' => $validated['merchant_id'] ?? null,
            'offering_id' => $validated['offering_id'] ?? null,
            'amount' => $validated['amount'],
            'validity_id' => $validated['validity_id'],
            'receiver_msisdn' => $validated['receiver_msisdn'],
            'personal_message' => $validated['personal_message'] ?? null,
            'sender_msisdn' => CongoMsisdn::canonical((string) $customer->msisdn),
        ];
    }

    /**
     * Web presentation only. The stored voucher, including wallet_collection_fees
     * and total_fees, is not written. Non-web callers keep CustomerPurchaseResource.
     *
     * @return array<string, mixed>
     */
    private function webPurchaseBody(CustomerVoucher $voucher, Request $request): array
    {
        $body = (new CustomerPurchaseResource($voucher))->resolve($request);
        $face = XafAmount::wholeUnits($voucher->amount);
        if ($face === null) {
            return $body;
        }

        $body['purchase_fee'] = WebCustomerPurchaseFee::totalFees($face);
        $body['collection_amount'] = WebCustomerPurchaseFee::collectionAmount($face);

        return $body;
    }

    private function isWebCustomer(Request $request): bool
    {
        return $request->attributes->get('web_customer_credential')
            instanceof WebCustomerCredential;
    }

    private function requireCustomer(Request $request): Customer
    {
        $customer = AuthenticatedCustomerResolver::resolve($request);
        if (! $customer instanceof Customer) {
            abort(401);
        }

        return $customer;
    }

    private function bindCanonicalCustomer(Request $request): void
    {
        $customer = $this->requireCustomer($request);
        $request->setUserResolver(static fn () => $customer);
    }
}
