<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Services\PlatformSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customer-safe platform configuration.
 *
 * Only allowlisted public values. Admin settings, secrets and operational
 * keys are never returned here.
 */
class CustomerConfigController extends Controller
{
    public function __construct(private readonly PlatformSettingsService $settings)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $this->authenticatedCustomer($request);

        return RestApi::success($this->settings->customerSafe());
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
