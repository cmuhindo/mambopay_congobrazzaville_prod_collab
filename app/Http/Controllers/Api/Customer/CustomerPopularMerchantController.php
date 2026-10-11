<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerPopularMerchantResource;
use App\Http\Responses\RestApi;
use App\Models\PopularMerchant;
use Illuminate\Http\JsonResponse;

/**
 * Customer Home Popular with Congolese. GET only.
 */
class CustomerPopularMerchantController extends Controller
{
    use RespondsWithRestApi;

    public function index(): JsonResponse
    {
        $entries = PopularMerchant::query()
            ->visibleToCustomer()
            ->get()
            ->filter(fn (PopularMerchant $entry) => $entry->merchant !== null)
            ->values();

        return RestApi::success(
            CustomerPopularMerchantResource::collection($entries)->resolve(request()),
            'OK'
        );
    }
}
