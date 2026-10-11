<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerDashboardVoucherResource;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Services\CustomerDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receiver-owned dashboard summary.
 *
 * Identity comes from the customer guard. Query parameters never select
 * the owner. Empty wallets are 200 with zero counts.
 */
class CustomerDashboardController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $summary = app(CustomerDashboardService::class)->summarize($customer);

        return RestApi::success([
            'counts' => $summary['counts'],
            'latest_vouchers' => CustomerDashboardVoucherResource::collection(
                $summary['latest']
            )->resolve($request),
        ]);
    }

    private function authenticatedCustomer(Request $request): Customer
    {
        $identity = $request->user();

        if (! $identity instanceof Customer) {
            abort(401);
        }

        return $identity;
    }
}
