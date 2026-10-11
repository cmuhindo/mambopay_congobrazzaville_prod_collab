<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateCustomerEntitlementRequest;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use App\Services\CustomerEntitlementService;
use Illuminate\Http\JsonResponse;

class CustomerEntitlementController extends Controller
{
    use RespondsWithRestApi;

    public function __construct(private readonly CustomerEntitlementService $entitlements)
    {
    }

    public function update(UpdateCustomerEntitlementRequest $request, $id): JsonResponse
    {
        $customer = Customer::find($id);
        if (! $customer) {
            return $this->restNotFound('Customer not found');
        }

        $this->authorize('manageEntitlement', $customer);

        $entitlement = $this->entitlements->update($customer, $request->user(), $request->validated());
        $customer->setRelation('entitlement', $entitlement);

        return $this->restItem($customer, CustomerResource::class, 'Customer entitlement updated');
    }
}
