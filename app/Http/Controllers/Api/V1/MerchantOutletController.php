<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MerchantOutlet;
use App\Support\ApiPagination;
use App\Support\PermissionRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class MerchantOutletController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        if (! PermissionRegistry::has($user, 'outlets.view')) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Forbidden',
                'meta' => null,
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'merchant_id' => ['sometimes', 'integer', 'min:1'],
            'status' => [
                'sometimes',
                'string',
                Rule::in([
                    MerchantOutlet::STATUS_ACTIVE,
                    MerchantOutlet::STATUS_INACTIVE,
                ]),
            ],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
                'meta' => null,
            ], 422);
        }

        $scope = PermissionRegistry::scopeFor($user);

        $query = MerchantOutlet::query()
            ->with(['merchant:id,merchant_name,logo_url']);

        // Enforce server-side scope. The outlet primary key is "id".
        $scope->applyTo($query, 'merchant_id', 'id');

        // Client filters can narrow access, never expand it.
        if ($request->filled('merchant_id')) {
            $query->where(
                'merchant_id',
                (int) $request->input('merchant_id')
            );
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $search = trim((string) $request->input('search', ''));

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('branch_name', 'like', "%{$search}%")
                    ->orWhere('branch_address', 'like', "%{$search}%")
                    ->orWhere('collection_msisdn', 'like', "%{$search}%")
                    ->orWhereHas('merchant', function ($merchantQuery) use ($search) {
                        $merchantQuery->where(
                            'merchant_name',
                            'like',
                            "%{$search}%"
                        );
                    });
            });
        }

        $paginator = ApiPagination::paginate(
            $query,
            $request,
            'id',
            'asc'
        );

        $data = $paginator->getCollection()
            ->map(function (MerchantOutlet $outlet) {
                $merchant = $outlet->merchant;

                return [
                    'id' => (int) $outlet->id,
                    'merchant_id' => (int) $outlet->merchant_id,
                    'merchant_name' => $merchant?->merchant_name,
                    'logo_url' => $merchant?->logoUrl(),
                    'name' => $outlet->name,
                    'outlet_code' => $outlet->outlet_code,
                    'msisdn' => $outlet->msisdn,
                    'payout_msisdn' => $outlet->payout_msisdn,
                    'payout_msisdn_active_for_settlement' => false,
                    'address' => $outlet->address,
                    'contact_email' => null,
                    'status' => (string) $outlet->status,
                    'manager_user_id' => null,
                    'manager_name' => null,
                    'latitude' => null,
                    'longitude' => null,
                    'opening_hours' => null,
                    'closing_hours' => null,
                    'created_at' => $outlet->created_at?->toISOString(),
                    'updated_at' => $outlet->updated_at?->toISOString(),
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'data' => $data,
            'message' => 'Merchant outlets retrieved successfully',
            'meta' => ApiPagination::meta($paginator),
        ]);
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();

        if (! PermissionRegistry::has($user, 'outlets.view')) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Forbidden',
                'meta' => null,
            ], 403);
        }

        $query = MerchantOutlet::query()
            ->with(['merchant:id,merchant_name,logo_url']);

        // Apply precisely the same merchant/outlet boundary as index().
        PermissionRegistry::scopeFor($user)
            ->applyTo($query, 'merchant_id', 'id');

        $outlet = $query->whereKey($id)->first();

        if (! $outlet) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Merchant outlet not found',
                'meta' => null,
            ], 404);
        }

        $merchant = $outlet->merchant;

        return response()->json([
            'success' => true,
            'data' => [
                'id' => (int) $outlet->id,
                'merchant_id' => (int) $outlet->merchant_id,
                'merchant_name' => $merchant?->merchant_name,
                'logo_url' => $merchant?->logoUrl(),
                'name' => $outlet->name,
                'outlet_code' => $outlet->outlet_code,
                'msisdn' => $outlet->msisdn,
                'payout_msisdn' => $outlet->payout_msisdn,
                'payout_msisdn_active_for_settlement' => false,
                'address' => $outlet->address,
                'contact_email' => null,
                'status' => (string) $outlet->status,
                'manager_user_id' => null,
                'manager_name' => null,
                'latitude' => null,
                'longitude' => null,
                'opening_hours' => null,
                'closing_hours' => null,
                'created_at' => $outlet->created_at?->toISOString(),
                'updated_at' => $outlet->updated_at?->toISOString(),
            ],
            'message' => 'Merchant outlet retrieved successfully',
            'meta' => null,
        ]);
    }

}
