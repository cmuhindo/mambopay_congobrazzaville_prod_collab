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
use App\Support\AdminApiAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminCorporateCustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (!AdminApiAuthorizer::canViewCustomerData($request->user())) {
            return RestApi::error('Forbidden', 403, 'FORBIDDEN');
        }

        $paginator = Customer::query()
            ->whereHas('entitlement', function ($query) {
                $query->where('account_type', 'corporate');
            })
            ->with(['corporateProfile', 'entitlement'])
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->query('per_page', 20), 1), 100));

        return RestApi::success([
            'customers' => CustomerResource::collection(
                $paginator->getCollection()
            )->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Corporate customers retrieved');
    }

    public function store(
        StoreCorporateCustomerRequest $request,
        CorporateCustomerService $corporate
    ): JsonResponse {
        $actor = $request->user();

        if (!AdminApiAuthorizer::canMutateCustomerData($actor)) {
            return RestApi::error('Forbidden', 403, 'FORBIDDEN');
        }

        $superAdminType = (string) config(
            'web_admin_auth.super_admin_user_type',
            'super_admin'
        );

        if (strtolower((string) $actor->user_type) !== strtolower($superAdminType)) {
            return RestApi::error(
                'Super Admin permission required to create corporate entitlements',
                403,
                'FORBIDDEN'
            );
        }

        $customer = $corporate->onboard($actor, $request->validated());

        return RestApi::success([
            'customer' => (new CustomerResource($customer))->resolve($request),
            'corporate_profile' => (new CorporateProfileResource(
                $customer->corporateProfile
            ))->resolve($request),
            'completed' => ['customer', 'corporate_profile', 'entitlement'],
        ], 'Corporate customer created', 201);
    }

    public function show(Request $request, int $customer): JsonResponse
    {
        if (!AdminApiAuthorizer::canViewCustomerData($request->user())) {
            return RestApi::error('Forbidden', 403, 'FORBIDDEN');
        }

        $model = Customer::query()
            ->whereHas('entitlement', function ($query) {
                $query->where('account_type', 'corporate');
            })
            ->with(['corporateProfile', 'entitlement'])
            ->find($customer);

        if ($model === null || $model->corporateProfile === null) {
            return RestApi::error('Corporate customer not found', 404, 'NOT_FOUND');
        }

        return RestApi::success([
            'customer' => (new CustomerResource($model))->resolve($request),
            'corporate_profile' => (new CorporateProfileResource(
                $model->corporateProfile
            ))->resolve($request),
        ], 'OK');
    }

    public function update(
        UpdateCorporateProfileRequest $request,
        int $customer,
        CorporateCustomerService $corporate
    ): JsonResponse {
        if (!AdminApiAuthorizer::canMutateCustomerData($request->user())) {
            return RestApi::error('Forbidden', 403, 'FORBIDDEN');
        }

        $model = Customer::query()
            ->whereHas('entitlement', function ($query) {
                $query->where('account_type', 'corporate');
            })
            ->with(['corporateProfile', 'entitlement'])
            ->find($customer);

        if ($model === null || $model->corporateProfile === null) {
            return RestApi::error('Corporate customer not found', 404, 'NOT_FOUND');
        }

        $profile = $corporate->updateProfile($model, $request->validated());

        return RestApi::success(
            (new CorporateProfileResource($profile))->resolve($request),
            'Corporate profile updated'
        );
    }
}
