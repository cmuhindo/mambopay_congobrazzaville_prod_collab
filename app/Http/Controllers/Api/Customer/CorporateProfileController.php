<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Customer\UpdateOwnCorporateProfileRequest;
use App\Http\Resources\BulkOrderResource;
use App\Http\Resources\CorporateProfileResource;
use App\Http\Responses\RestApi;
use App\Models\BulkOrder;
use App\Models\CorporateProfile;
use App\Models\Customer;
use App\Http\Resources\CustomerCatalogueMerchantResource;
use App\Services\BulkTemplateService;
use App\Services\CorporateCustomerService;
use App\Support\ApiPagination;
use App\Support\BulkPurchaseAuthorizer;
use App\Support\CorporateCustomerAccess;
use App\Support\CustomerCatalogueQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in corporate customer's own business workspace.
 *
 * The customer id always comes from the token. Profile and dashboard stay
 * available when bulk purchase is suspended. Template download does not.
 */
class CorporateProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $customer = $this->corporateCustomer($request);
        if ($customer instanceof JsonResponse) {
            return $customer;
        }
        if ($customer->corporateProfile === null) {
            return RestApi::error(
                'This company does not have a business profile yet.',
                404,
                'PROFILE_MISSING'
            );
        }

        return RestApi::success(
            (new CorporateProfileResource($customer->corporateProfile))->resolve($request),
            'OK'
        );
    }

    public function update(UpdateOwnCorporateProfileRequest $request, CorporateCustomerService $corporate): JsonResponse
    {
        $customer = $this->corporateCustomer($request);
        if ($customer instanceof JsonResponse) {
            return $customer;
        }

        $profile = $corporate->updateProfile($customer, $request->validated(), createIfMissing: true);

        return RestApi::success(
            (new CorporateProfileResource($profile))->resolve($request),
            'Corporate profile updated'
        );
    }

    public function dashboard(Request $request): JsonResponse
    {
        $customer = $this->corporateCustomer($request);
        if ($customer instanceof JsonResponse) {
            return $customer;
        }

        $orders = BulkOrder::query()->where('customer_id', $customer->id);
        $counts = [];
        foreach (BulkOrder::STATES as $state) {
            $counts[$state] = (clone $orders)->where('orchestration_state', $state)->count();
        }
        $orderTotal = (clone $orders)->count();
        $recipientOrders = (clone $orders)->where('orchestration_state', '!=', BulkOrder::STATE_CANCELLED);
        $recentQuery = BulkOrder::query()
            ->where('customer_id', $customer->id)
            ->with('items');
        if (\Illuminate\Support\Facades\Schema::hasColumn('bulk_orders', 'merchant_id')) {
            $recentQuery->with('merchant');
        }
        $recent = $recentQuery
            ->orderByDesc('id')
            ->limit(8)
            ->get();
        $profile = $customer->corporateProfile;
        $completion = $profile?->requiredDetailCompletion() ?? [
            'filled' => 0,
            'total' => count(CorporateProfile::REQUIRED_DETAIL_FIELDS),
        ];

        return RestApi::success([
            'has_profile' => $profile !== null,
            'company_name' => $profile?->company_name,
            'primary_contact_name' => $profile?->primary_contact_name,
            'account_status' => $customer->status,
            'bulk_purchase' => [
                'account_type' => $customer->entitlement?->account_type,
                'enabled' => (bool) $customer->entitlement?->bulk_purchase_enabled,
                'status' => $customer->entitlement?->bulk_purchase_status,
                'eligible' => BulkPurchaseAuthorizer::decide($customer)["allowed"],
            ],
            'profile_completion' => $completion,
            'orders' => $counts,
            'order_total' => $orderTotal,
            'recipients' => (int) \App\Models\BulkOrderItem::query()
                ->whereIn('bulk_order_id', $recipientOrders->select('id'))
                ->whereNotIn('orchestration_state', [
                    \App\Models\BulkOrderItem::STATE_REJECTED,
                    \App\Models\BulkOrderItem::STATE_FAILED,
                ])
                ->count(),
            'recent_orders' => BulkOrderResource::collection($recent)->resolve($request),
        ], 'OK');
    }

    public function template(Request $request, BulkTemplateService $templates): JsonResponse
    {
        $customer = $request->user();
        if (! $customer instanceof Customer) {
            return RestApi::error('Unauthenticated.', 401, 'UNAUTHENTICATED');
        }
        $decision = BulkPurchaseAuthorizer::decide($customer);
        if (! $decision['allowed']) {
            return RestApi::error('Bulk purchase is not available.', 403, (string) $decision['reason']);
        }

        $version = $templates->active();
        [$categories, $validities] = $templates->catalogue();

        return RestApi::success([
            'version' => $version->version,
            'filename' => 'mambopay-bulk-voucher-template.xlsx',
            'csv' => $templates->csv(),
            'xlsx_base64' => base64_encode($templates->xlsx($this->merchantScopeNote($request))),
            'categories' => $categories,
            'validities' => $validities,
            'merchants' => $templates->merchantCatalogue($categories),
            'fields' => \App\Http\Resources\BulkTemplateFieldResource::collection(
                $version->fields->where('is_active', true)->values()
            )->resolve($request),
        ], 'OK');
    }

    public function merchants(Request $request): JsonResponse
    {
        $customer = $request->user();
        if (! $customer instanceof Customer) {
            return RestApi::error('Unauthenticated.', 401, 'UNAUTHENTICATED');
        }
        $decision = BulkPurchaseAuthorizer::decide($customer);
        if (! $decision['allowed']) {
            return RestApi::error('Bulk purchase is not available.', 403, (string) $decision['reason']);
        }

        $search = $request->query('search');
        $categoryId = $request->query('category_id');
        if (! is_numeric($categoryId) || (int) $categoryId < 1) {
            return RestApi::error(
                'category_id is required to list eligible merchants.',
                422,
                'VALIDATION_ERROR',
                ['category_id' => ['A voucher category is required.']]
            );
        }
        $merchants = CustomerCatalogueQuery::purchaseBrowseMerchants((int) $categoryId);
        $page = ApiPagination::paginate(
            $merchants->matchingSearch(is_string($search) ? $search : null),
            $request,
            'merchant_name'
        );

        return RestApi::success(
            CustomerCatalogueMerchantResource::collection($page->getCollection())->resolve($request),
            'OK',
            200,
            ApiPagination::meta($page)
        );
    }

    private function merchantScopeNote(Request $request): ?string
    {
        $parts = [];
        $categoryId = $request->query('category_id');
        if (is_numeric($categoryId)) {
            $category = \App\Support\CustomerCatalogueQuery::issuableCategory((int) $categoryId);
            if ($category !== null) {
                $parts[] = 'Category: '.$category->category_name;
            }
        }

        $scope = $request->query('merchant_scope');
        if ($scope === \App\Models\BulkOrder::SCOPE_ALL) {
            $parts[] = $parts === []
                ? 'Merchant scope: All eligible merchants in this category'
                : 'Merchant coverage: All eligible merchants in this category';
        } elseif ($scope === \App\Models\BulkOrder::SCOPE_SPECIFIC) {
            $merchantQuery = is_numeric($categoryId)
                ? CustomerCatalogueQuery::purchaseBrowseMerchants((int) $categoryId)
                : CustomerCatalogueQuery::selectableMerchants();
            $merchant = $merchantQuery
                ->whereKey((int) $request->query('merchant_id'))
                ->first();
            if ($merchant !== null) {
                $parts[] = 'Merchant coverage: '.$merchant->merchant_name;
            }
        }

        if ($parts === []) {
            return null;
        }

        $parts[] = 'Each recipient row still chooses its own category, validity, and merchant. This note does not replace those choices.';

        return implode('. ', $parts);
    }

    private function corporateCustomer(Request $request): Customer|JsonResponse
    {
        $customer = $request->user();
        if (! $customer instanceof Customer) {
            return RestApi::error('Unauthenticated.', 401, 'UNAUTHENTICATED');
        }
        $customer->load(['entitlement', 'corporateProfile']);
        if ((string) $customer->status !== Customer::STATUS_ACTIVE) {
            return RestApi::error('Account inactive', 403, 'ACCOUNT_INACTIVE');
        }
        if (! CorporateCustomerAccess::isCorporate($customer)) {
            return RestApi::error(
                'You are not authorized to open the company workspace.',
                403,
                'not_corporate'
            );
        }

        return $customer;
    }
}
