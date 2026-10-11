<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerOfferingIndexRequest;
use App\Http\Resources\CustomerOfferingResource;
use App\Support\CustomerOfferingVisibility;
use Illuminate\Http\JsonResponse;

/**
 * Customer discovery content. GET only. Does not initiate collection.
 */
class CustomerOfferingController extends Controller
{
    use RespondsWithRestApi;

    public function index(CustomerOfferingIndexRequest $request): JsonResponse
    {
        $kind = $request->validated('kind');
        $query = CustomerOfferingVisibility::customerQuery(
            is_string($kind) && $kind !== '' ? $kind : null
        );

        if ($request->has('featured') && $request->validated('featured') !== null) {
            $query->where('featured', $request->boolean('featured'));
        }

        return $this->restPage(
            $query,
            $request,
            CustomerOfferingResource::class,
            'OK',
            'display_order',
            'asc'
        );
    }

    public function show(int $id): JsonResponse
    {
        $offering = CustomerOfferingVisibility::customerQuery()
            ->whereKey($id)
            ->first();

        if ($offering === null || ! CustomerOfferingVisibility::isVisibleToCustomer($offering)) {
            return $this->restNotFound('Offering not found');
        }

        return $this->restItem($offering, CustomerOfferingResource::class);
    }
}
