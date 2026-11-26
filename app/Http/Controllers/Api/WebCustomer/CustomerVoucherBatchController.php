<?php

namespace App\Http\Controllers\Api\WebCustomer;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateWebCustomerToken;
use App\Models\Customer;
use App\Services\CustomerVoucherBatchService;
use Illuminate\Http\Request;

class CustomerVoucherBatchController extends Controller
{
    public function __construct(
        private readonly CustomerVoucherBatchService $service
    ) {
    }

    private function customer(Request $request): Customer
    {
        $customer = $request->attributes->get(
            AuthenticateWebCustomerToken::CUSTOMER_ATTRIBUTE
        );

        abort_unless($customer instanceof Customer, 401, 'Unauthenticated.');

        return $customer;
    }

    public function quote(Request $request)
    {
        $data = $this->service->quote(
            $this->customer($request),
            $request->all()
        );

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function submit(Request $request)
    {
        $data = $this->service->submit(
            $this->customer($request),
            $request->all()
        );

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function show(Request $request, int $id)
    {
        $data = $this->service->status(
            $this->customer($request),
            $id
        );

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }
}
