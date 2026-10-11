<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerCatalogueCategoryResource;
use App\Http\Resources\CustomerCatalogueMerchantResource;
use App\Http\Resources\CustomerCatalogueValidityResource;
use App\Http\Responses\RestApi;
use App\Support\ApiPagination;
use App\Support\CustomerCatalogueQuery;
use App\Support\VoucherIssuanceTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authenticated customer browse of purchase-configuration choices.
 *
 * Read-only. Does not create CustomerVoucher rows or start MoMo.
 */
class CustomerCatalogueController extends Controller
{
    use RespondsWithRestApi;

    public function categories(Request $request): JsonResponse
    {
        return $this->restPage(
            CustomerCatalogueQuery::issuableCategories(),
            $request,
            CustomerCatalogueCategoryResource::class
        );
    }

    public function merchants(Request $request, $id): JsonResponse
    {
        $categoryId = (int) $id;
        $category = CustomerCatalogueQuery::issuableCategory($categoryId);

        if ($category === null) {
            return $this->restNotFound('Category not found');
        }

        $page = ApiPagination::paginate(
            CustomerCatalogueQuery::purchaseBrowseMerchants($category->id),
            $request
        );

        return $this->restSuccess(
            [
                'category_wide' => [
                    'scope' => 'category',
                    'name' => VoucherIssuanceTarget::CATEGORY_WIDE_MERCHANT_NAME,
                    'selectable' => true,
                ],
                'merchants' => CustomerCatalogueMerchantResource::collection(
                    $page->getCollection()
                )->resolve($request),
            ],
            ApiPagination::meta($page)
        );
    }

    public function validities(Request $request): JsonResponse
    {
        return $this->restPage(
            CustomerCatalogueQuery::activeValidities(),
            $request,
            CustomerCatalogueValidityResource::class
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, int|null>  $meta
     */
    private function restSuccess(array $data, array $meta): JsonResponse
    {
        return RestApi::success($data, 'OK', 200, $meta);
    }
}
