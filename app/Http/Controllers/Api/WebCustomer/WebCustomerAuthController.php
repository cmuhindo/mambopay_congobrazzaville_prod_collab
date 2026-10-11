<?php

namespace App\Http\Controllers\Api\WebCustomer;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateWebCustomerToken;
use App\Http\Responses\WebCustomerAuthResponse;
use App\Models\Customer;
use App\Models\WebCustomerCredential;
use App\Services\WebCustomerAuth\WebCustomerAuthException;
use App\Services\WebCustomerAuth\WebCustomerAuthService;
use App\Services\WebCustomerAuth\WebCustomerMsisdn;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Stage 34 Web customer authentication endpoints.
 *
 * Validation and failures are rendered here so the envelope does not depend on
 * the host application's exception handler.
 */
class WebCustomerAuthController extends Controller
{
    public function __construct(private readonly WebCustomerAuthService $auth)
    {
    }

    public function login(Request $request): JsonResponse
    {
        return $this->handle($request, [
            'msisdn' => $this->msisdnRules(),
            'pin' => $this->loginPinRules(),
        ], fn (array $input) => WebCustomerAuthResponse::success(
            $this->auth->login($input['msisdn'], $input['pin']),
            'Signed in successfully.',
        ));
    }

    public function me(Request $request): JsonResponse
    {
        /** @var WebCustomerCredential $credential */
        $credential = $request->attributes->get('web_customer_credential');
        if (! $credential instanceof WebCustomerCredential) {
            abort(401);
        }
        $customer = $request->attributes->get(AuthenticateWebCustomerToken::CUSTOMER_ATTRIBUTE);

        return WebCustomerAuthResponse::success([
            'customer' => $this->auth->presentCustomer($customer),
            'web' => [
                'last_login_at' => $credential->last_login_at?->toIso8601String(),
                'enrolled_at' => $credential->enrolled_at?->toIso8601String(),
            ],
        ], 'OK');
    }

    public function updateProfile(Request $request): JsonResponse
    {
        return $this->handle($request, [
            'gender' => [
                'sometimes',
                'nullable',
                'string',
                'in:male,female,other',
            ],
            'date_of_birth' => [
                'sometimes',
                'nullable',
                'date_format:Y-m-d',
                'before:today',
            ],
        ], function (array $input) use ($request) {
            $customer = $request->attributes->get(
                AuthenticateWebCustomerToken::CUSTOMER_ATTRIBUTE
            );

            if (! $customer instanceof Customer) {
                abort(401);
            }

            // Only validated gender/date_of_birth fields may be updated.
            // Customer ownership comes from the authenticated token.
            $customer->forceFill($input)->save();

            return WebCustomerAuthResponse::success(
                [
                    'customer' => $this->auth->presentCustomer(
                        $customer->refresh()
                    ),
                ],
                'Profile updated successfully.'
            );
        });
    }

    public function logout(Request $request): JsonResponse
    {
        $credential = $request->attributes->get('web_customer_credential');
        if (! $credential instanceof WebCustomerCredential) {
            abort(401);
        }

        $this->auth->logout($credential);

        return WebCustomerAuthResponse::success(null, 'Signed out successfully.');
    }

    public function requestEnrollment(Request $request): JsonResponse
    {
        return $this->handle($request, [
            'msisdn' => $this->msisdnRules(),
        ], function (array $input) {
            $this->auth->requestEnrollment($this->canonical($input['msisdn']));

            return WebCustomerAuthResponse::success(
                null,
                'If this number can be registered, a verification code has been sent.',
            );
        });
    }

    public function verifyEnrollment(Request $request): JsonResponse
    {
        return $this->handle($request, [
            'msisdn' => $this->msisdnRules(),
            'otp' => $this->otpRules(),
        ], fn (array $input) => WebCustomerAuthResponse::success(
            $this->auth->verifyEnrollment($this->canonical($input['msisdn']), $input['otp']),
            'Phone number verified.',
        ));
    }

    public function completeEnrollment(Request $request): JsonResponse
    {
        return $this->handle($request, [
            'msisdn' => $this->msisdnRules(),
            'verification_token' => ['required', 'string', 'size:64'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'gender' => ['nullable', 'string', 'in:male,female,other'],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'pin' => [...$this->newPinRules(), 'confirmed'],
        ], fn (array $input) => WebCustomerAuthResponse::success(
            $this->auth->completeEnrollment($this->canonical($input['msisdn']), $input),
            'Account created successfully.',
            201,
        ));
    }

    public function changePin(Request $request): JsonResponse
    {
        return $this->handle($request, [
            'current_pin' => $this->loginPinRules(),
            'new_pin' => [...$this->newPinRules(), 'confirmed'],
        ], function (array $input) use ($request) {
            $credential = $request->attributes->get('web_customer_credential');
            if (! $credential instanceof WebCustomerCredential) {
                abort(401);
            }

            $this->auth->changePin($credential, $input['current_pin'], $input['new_pin']);

            return WebCustomerAuthResponse::success(null, 'PIN changed. Please sign in again.');
        });
    }

    public function requestPinReset(Request $request): JsonResponse
    {
        return $this->handle($request, [
            'msisdn' => $this->msisdnRules(),
        ], function (array $input) {
            $this->auth->requestPinReset($this->canonical($input['msisdn']));

            return WebCustomerAuthResponse::success(
                null,
                'If this number is registered, a verification code has been sent.',
            );
        });
    }

    public function resetPin(Request $request): JsonResponse
    {
        return $this->handle($request, [
            'msisdn' => $this->msisdnRules(),
            'otp' => $this->otpRules(),
            'new_pin' => [...$this->newPinRules(), 'confirmed'],
        ], function (array $input) {
            $this->auth->resetPin($this->canonical($input['msisdn']), $input['otp'], $input['new_pin']);

            return WebCustomerAuthResponse::success(null, 'PIN reset. Please sign in with your new PIN.');
        });
    }

    private function handle(Request $request, array $rules, Closure $action): JsonResponse
    {
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return WebCustomerAuthResponse::error(
                'The given data was invalid.',
                422,
                'VALIDATION_ERROR',
                [],
                $validator->errors()->toArray(),
            );
        }

        try {
            return $action($validator->validated());
        } catch (WebCustomerAuthException $exception) {
            return WebCustomerAuthResponse::error(
                $exception->getMessage(),
                $exception->status,
                $exception->errorCode,
                $exception->meta,
            );
        }
    }

    private function canonical(string $msisdn): string
    {
        return (string) WebCustomerMsisdn::canonical($msisdn);
    }

    private function msisdnRules(): array
    {
        return ['required', 'string', 'max:32', function (string $attribute, mixed $value, Closure $fail) {
            if (! is_string($value) || WebCustomerMsisdn::canonical($value) === null) {
                $fail('Enter a valid mobile number.');
            }
        }];
    }

    private function loginPinRules(): array
    {
        $min = (int) config('web_customer_auth.pin.login_min_length', 4);
        $max = (int) config('web_customer_auth.pin.login_max_length', 8);

        return ['required', 'string', "regex:/^\\d{{$min},{$max}}$/"];
    }

    private function newPinRules(): array
    {
        $min = (int) config('web_customer_auth.pin.min_length', 4);
        $max = (int) config('web_customer_auth.pin.max_length', 5);

        return ['required', 'string', "regex:/^\\d{{$min},{$max}}$/"];
    }

    private function otpRules(): array
    {
        $length = (int) config('web_customer_auth.otp.length', 6);

        return ['required', 'string', "regex:/^\\d{{$length}}$/"];
    }
}
