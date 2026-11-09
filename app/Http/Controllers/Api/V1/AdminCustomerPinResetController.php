<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\WebCustomerCredential;
use App\Services\WebCustomerAuth\WebCustomerMsisdn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AdminCustomerPinResetController extends Controller
{
    public function reset(Request $request, int $customer): JsonResponse
    {
        $result = DB::transaction(function () use ($customer): array {
            $customerRecord = Customer::query()
                ->whereKey($customer)
                ->lockForUpdate()
                ->first();

            if ($customerRecord === null) {
                return ['error' => 404];
            }

            $credential = WebCustomerCredential::query()
                ->where('customer_id', $customerRecord->getKey())
                ->lockForUpdate()
                ->first();

            $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);

            if ($credential === null) {
                $canonical = WebCustomerMsisdn::canonical((string) $customerRecord->msisdn);

                if ($canonical === null || WebCustomerCredential::query()
                    ->whereIn('web_identifier', WebCustomerMsisdn::variants($canonical))
                    ->exists()) {
                    return ['error' => 409, 'reason' => 'identifier_unavailable'];
                }

                $credential = new WebCustomerCredential();
                $credential->forceFill([
                    'customer_id' => $customerRecord->getKey(),
                    'web_identifier' => WebCustomerMsisdn::forStorage($canonical),
                    'web_pin_hash' => Hash::make($pin),
                    'status' => WebCustomerCredential::STATUS_ACTIVE,
                    'failed_login_attempts' => 0,
                    'locked_until' => null,
                    'enrolled_at' => now(),
                    'last_login_at' => null,
                ])->save();
            } else {
                $credential->forceFill([
                    'web_pin_hash' => Hash::make($pin),
                    'failed_login_attempts' => 0,
                    'locked_until' => null,
                ])->save();
            }

            $customerRecord->forceFill([
                'passcode' => $pin,
            ])->save();

            $credential->tokens()->delete();

            return ['pin' => $pin];
        });

        if (isset($result['error'])) {
            $status = $result['error'];

            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $status === 404
                    ? 'Customer not found.'
                    : (($result['reason'] ?? null) === 'identifier_unavailable'
                        ? 'Customer MSISDN is invalid or already assigned to a web credential; no changes were made.'
                        : 'Customer has no web credential; no changes were made.'),
            ], $status)->header('Cache-Control', 'no-store, private');
        }

        return response()->json([
            'success' => true,
            'data' => [
                'customer_id' => $customer,
                'pin' => $result['pin'],
            ],
            'message' => 'Customer PIN reset successfully. Share the PIN securely with the customer.',
        ])->header('Cache-Control', 'no-store, private');
    }
}
