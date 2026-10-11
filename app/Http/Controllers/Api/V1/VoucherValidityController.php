<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreVoucherValidityRequest;
use App\Http\Requests\Api\V1\UpdateVoucherValidityRequest;
use App\Http\Resources\VoucherValidityResource;
use App\Models\voucherValidity;
use App\Support\CatalogueSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VoucherValidityController extends Controller
{
    use RespondsWithRestApi;

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', voucherValidity::class);

        $query = voucherValidity::query();
        $term = CatalogueSearch::term($request);
        if ($term !== null) {
            $query->matchingSearch($term);
        }

        return $this->restPage($query, $request, VoucherValidityResource::class);
    }

    public function show($id): JsonResponse
    {
        $validity = voucherValidity::find($id);
        if (! $validity) {
            return $this->restNotFound('Validity not found');
        }

        $this->authorize('view', $validity);

        return $this->restItem($validity, VoucherValidityResource::class);
    }

    public function store(StoreVoucherValidityRequest $request): JsonResponse
    {
        $this->authorize('create', voucherValidity::class);

        $payload = $request->validated();
        $validity = voucherValidity::create([
            'validity_name' => $payload['validity_name'],
            'no_of_days' => (string) $payload['no_of_days'],
            'status' => voucherValidity::STATUS_ACTIVE,
        ]);

        return $this->restItem($validity, VoucherValidityResource::class, 'Validity created', 201);
    }

    public function update(UpdateVoucherValidityRequest $request, $id): JsonResponse
    {
        $validity = voucherValidity::find($id);
        if (! $validity) {
            return $this->restNotFound('Validity not found');
        }

        $this->authorize('update', $validity);

        $payload = $request->validated();
        $validity->update([
            'validity_name' => $payload['validity_name'],
            'no_of_days' => (string) $payload['no_of_days'],
            'status' => $payload['status'],
        ]);

        return $this->restItem($validity->fresh(), VoucherValidityResource::class, 'Validity updated');
    }

    /**
     * Deactivate instead of destroying the row.
     *
     * Issued vouchers store a snapshot expiry date and do not keep a live
     * foreign key to this record. Hard-deleting would still erase operational
     * history that administrators may need to inspect.
     */
    public function destroy($id): JsonResponse
    {
        $validity = voucherValidity::find($id);
        if (! $validity) {
            return $this->restNotFound('Validity not found');
        }

        $this->authorize('delete', $validity);

        $validity->update(['status' => voucherValidity::STATUS_INACTIVE]);

        return $this->restItem(
            $validity->fresh(),
            VoucherValidityResource::class,
            'Validity deactivated'
        );
    }
}
