<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerDashboardVoucherResource;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Support\ApiPagination;
use App\Support\AuthenticatedCustomerResolver;
use App\Support\CustomerVoucherWalletAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerWalletWebController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'status' => ['sometimes', 'string', 'in:active,used,cancelled,expired'],
        ]);

        $customer = AuthenticatedCustomerResolver::resolve($request);

        if (! $customer instanceof Customer) {
            return RestApi::error('Unauthenticated customer.', 401, 'UNAUTHENTICATED');
        }

        $query = CustomerVoucherWalletAuthorizer::constrainToOwner(
            CustomerVoucher::query(),
            $customer
        )->with('categories');

        $search = trim((string) ($validated['search'] ?? ''));

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('voucher_name', 'like', "%{$search}%")
                    ->orWhere('coupon_name', 'like', "%{$search}%")
                    ->orWhere('voucher_code', 'like', "%{$search}%")
                    ->orWhere('merchant_name', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%");
            });
        }

        // Apply lifecycle filtering before pagination.
        $status = $validated['status'] ?? null;

        if ($status === 'used') {
            $query->whereIn('status', ['fully_redeemed', 'partially_redeemed']);
        } elseif (in_array($status, ['active', 'cancelled', 'expired'], true)) {
            $query->where('status', $status);
        }

        $page = ApiPagination::paginate($query, $request, 'id', 'desc');

        $items = CustomerDashboardVoucherResource::collection(
            $page->getCollection()
        )->resolve($request);

        return RestApi::success(
            $items,
            'Customer wallet vouchers',
            200,
            ApiPagination::meta($page)
        );
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $customer = AuthenticatedCustomerResolver::resolve($request);

        if (! $customer instanceof Customer) {
            return RestApi::error('Unauthenticated customer.', 401, 'UNAUTHENTICATED');
        }

        $voucher = CustomerVoucherWalletAuthorizer::constrainToOwner(
            CustomerVoucher::query(),
            $customer
        )->with('categories')->whereKey($id)->first();

        if (! $voucher) {
            return RestApi::error('Voucher not found.', 404, 'NOT_FOUND');
        }

        $data = CustomerDashboardVoucherResource::make($voucher)->resolve($request);

        // The full code is returned only from the owner-authorized detail route.
        $data['voucher_code'] = $voucher->voucher_code;
        $data['updated_at'] = optional($voucher->updated_at)?->toIso8601String();

        return RestApi::success($data, 'Customer wallet voucher');
    }
}
