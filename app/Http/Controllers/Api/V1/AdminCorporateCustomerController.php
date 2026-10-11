<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreCorporateCustomerRequest;
use App\Http\Requests\Api\V1\UpdateCorporateProfileRequest;
use App\Http\Resources\CorporateProfileResource;
use App\Http\Resources\CustomerResource;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Services\CorporateCustomerService;
use Illuminate\Http\JsonResponse;

/**
 * Admin corporate onboarding and business-profile maintenance.
 *
 * Entitlement and account status stay on their existing endpoints.
 */
class AdminCorporateCustomerController extends Controller
{
    public function store(StoreCorporateCustomerRequest $request, CorporateCustomerService $corporate): JsonResponse
    {
        $this->authorize('create', Customer::class);
        $this->authorize('manageEntitlement', Customer::make());

        $customer = $corporate->onboard($request->user(), $request->validated());

        return RestApi::success([
            'customer' => (new CustomerResource($customer))->resolve($request),
            'corporate_profile' => (new CorporateProfileResource($customer->corporateProfile))->resolve($request),
            'completed' => ['customer', 'corporate_profile', 'entitlement'],
        ], 'Corporate customer created', 201);
    }

    public function show(int $customer): JsonResponse
    {
        $model = Customer::query()->with('corporateProfile')->find($customer);
        if ($model === null) {
            return RestApi::error('Customer not found', 404, 'NOT_FOUND');
        }
        $this->authorize('view', $model);
        if ($model->corporateProfile === null) {
            return RestApi::error('Corporate profile not found', 404, 'NOT_FOUND');
        }

        return RestApi::success(
            (new CorporateProfileResource($model->corporateProfile))->resolve(request()),
            'OK'
        );
    }

    public function update(
        UpdateCorporateProfileRequest $request,
        int $customer,
        CorporateCustomerService $corporate
    ): JsonResponse {
        $model = Customer::query()->with('corporateProfile')->find($customer);
        if ($model === null) {
            return RestApi::error('Customer not found', 404, 'NOT_FOUND');
        }
        $this->authorize('update', $model);

        $profile = $corporate->updateProfile($model, $request->validated());

        return RestApi::success(
            (new CorporateProfileResource($profile))->resolve($request),
            'Corporate profile updated'
        );
    }
}
