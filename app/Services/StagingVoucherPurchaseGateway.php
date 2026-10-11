<?php

namespace App\Services;

use App\Http\Controllers\Api\V1\CustomerVoucherController;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Calls createVoucherViaApp() and cancelVoucher() on the active controller.
 *
 * Staging deploys that method on CustomerVoucherController. This gateway does
 * not load any reference copy and does not issue, refund, or message vouchers.
 */
class StagingVoucherPurchaseGateway
{
    public function createVoucher(Request $request): Response
    {
        return $this->stagingController()->createVoucherViaApp($request);
    }

    public function cancelVoucher(Request $request): Response
    {
        return $this->stagingController()->cancelVoucher($request);
    }

    private function stagingController(): CustomerVoucherController
    {
        $controller = app(CustomerVoucherController::class);

        // Local CustomerVoucherController has cancelVoucher() but not
        // createVoucherViaApp(). Require the app-purchase method so a local
        // cancelVoucher() is not used in place of the staging implementation.
        if (! method_exists($controller, 'createVoucherViaApp')) {
            throw new ProductionVoucherMethodUnavailableException(
                'createVoucherViaApp() is not available on the active CustomerVoucherController.'
            );
        }

        return $controller;
    }
}
