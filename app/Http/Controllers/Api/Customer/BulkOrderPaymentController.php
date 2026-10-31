<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Services\Bulk\BulkOrderPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BulkOrderPaymentController extends Controller
{
    public function show(Request $request, BulkOrderPaymentService $payments, int $id): JsonResponse
    {
        return $this->respond($payments->assess($this->customer($request), $id));
    }

    public function store(Request $request, BulkOrderPaymentService $payments, int $id): JsonResponse
    {
        return $this->respond($payments->initiate($this->customer($request), $id));
    }

    private function respond(array $result): JsonResponse
    {
        if ($result['status'] >= 200 && $result['status'] < 300) {
            return RestApi::success($result['data'], $result['message'], $result['status']);
        }

        return RestApi::error($result['message'], $result['status'], $result['code'], null, ['data' => $result['data']]);
    }

    private function customer(Request $request): Customer
    {
        $identity = $request->user();
        if (! $identity instanceof Customer) {
            abort(401);
        }

        return $identity;
    }
}
