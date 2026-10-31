<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Customer\StoreBulkOrderRequest;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Services\BulkOrderService;
use App\Support\BulkPurchaseAuthorizer;
use App\Support\CorporateCustomerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Development bulk order create, read, and pre-processing cancel.
 *
 * This controller does not create vouchers or contact Mobile Money.
 */
class BulkOrderController extends Controller
{
    public function index(Request $request, BulkOrderService $orders): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $denied = $this->denyUnlessCorporate($customer);
        if ($denied !== null) {
            return $denied;
        }

        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(1, (int) $request->query('per_page', 15)));
        $state = $request->query('state');
        $state = is_string($state) && $state !== '' ? $state : null;

        return $orders->index(
            $customer,
            $page,
            $perPage,
            $state,
            $request->query('view') === 'recipients'
        );
    }

    public function store(StoreBulkOrderRequest $request, BulkOrderService $orders): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $denied = $this->denyUnlessAllowed($customer);
        if ($denied !== null) {
            return $denied;
        }

        return $orders->place(
            $customer,
            $request->header(BulkOrderService::HEADER),
            $request->validated()
        );
    }

    public function validateOrder(StoreBulkOrderRequest $request, BulkOrderService $orders): JsonResponse
    {
        return $this->validateUpload($request, $orders);
    }

    public function validateUpload(StoreBulkOrderRequest $request, BulkOrderService $orders): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $denied = $this->denyUnlessAllowed($customer);
        if ($denied !== null) {
            return $denied;
        }

        return $orders->validateLines($customer, $request->validated());
    }

    public function show(Request $request, BulkOrderService $orders, int $id): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $denied = $this->denyUnlessCorporate($customer);
        if ($denied !== null) {
            return $denied;
        }

        return $orders->show($customer, $id);
    }

    public function items(Request $request, BulkOrderService $orders, int $id): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $denied = $this->denyUnlessCorporate($customer);
        if ($denied !== null) {
            return $denied;
        }

        return $orders->items($customer, $id);
    }

    public function cancel(Request $request, BulkOrderService $orders, int $id): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $denied = $this->denyUnlessAllowed($customer);
        if ($denied !== null) {
            return $denied;
        }

        return $orders->cancel($customer, $id);
    }

    private function authenticatedCustomer(Request $request): Customer
    {
        $identity = $request->user();
        if (! $identity instanceof Customer) {
            abort(401);
        }

        return $identity;
    }

    private function denyUnlessCorporate(Customer $customer): ?JsonResponse
    {
        if (CorporateCustomerAccess::isCorporate($customer)) {
            return null;
        }

        return RestApi::error('Bulk purchase is not available.', 403, BulkPurchaseAuthorizer::REASON_NOT_CORPORATE);
    }

    private function denyUnlessAllowed(Customer $customer): ?JsonResponse
    {
        $decision = BulkPurchaseAuthorizer::decide($customer);
        if ($decision['allowed'] === true) {
            return null;
        }

        $reason = (string) $decision['reason'];
        $status = $reason === BulkPurchaseAuthorizer::REASON_UNAUTHENTICATED ? 401 : 403;

        return RestApi::error('Bulk purchase is not available.', $status, $reason);
    }
}
