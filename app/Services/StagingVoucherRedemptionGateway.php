<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\CustomerVoucherController;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StagingVoucherRedemptionGateway
{
    public function redeemByCustomer(Request $request): Response
    {
        $controller = app(CustomerVoucherController::class);

        if (
            ! method_exists($controller, 'redeemVoucherViaApp')
            || ! method_exists($controller, 'redeemVoucherByCustomer')
        ) {
            throw new ProductionVoucherMethodUnavailableException(
                'The staging customer redemption contract is unavailable.'
            );
        }

        return $controller->redeemVoucherByCustomer($request);
    }
}