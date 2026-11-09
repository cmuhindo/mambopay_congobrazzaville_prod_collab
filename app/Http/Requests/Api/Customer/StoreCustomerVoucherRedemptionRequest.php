<?php

namespace App\Http\Requests\Api\Customer;

use App\Support\AuthenticatedCustomerResolver;
use App\Support\XafAmount;
use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerVoucherRedemptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return AuthenticatedCustomerResolver::resolve($this) !== null;
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('agent_code') && is_string($this->input('agent_code'))) {
            $this->merge([
                'agent_code' => trim((string) $this->input('agent_code')),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'amount' => ['required', $this->jsonIntegerAmountRule()],
            'agent_code' => ['required', 'string', 'min:1'],

            'customer_id' => 'prohibited',
            'sender_msisdn' => 'prohibited',
            'receiver_msisdn' => 'prohibited',
            'voucher_code' => 'prohibited',
            'voucher_id' => 'prohibited',
            'payout_msisdn' => 'prohibited',
            'agent_msisdn' => 'prohibited',
            'merchant_id' => 'prohibited',
            'outlet_id' => 'prohibited',
            'account_number' => 'prohibited',
            'status' => 'prohibited',
            'transaction_status' => 'prohibited',
            'ext_id' => 'prohibited',
            'external_txn_id' => 'prohibited',
            'currency' => 'prohibited',
            'payment_method' => 'prohibited',
            'payment_provider' => 'prohibited',
            'session_identifier' => 'prohibited',
            'journey_identifier' => 'prohibited',
        ];
    }

    public function messages(): array
    {
        return [
            'amount.required' => 'Amount must be a whole XAF integer.',
            'agent_code.required' => 'An agent code is required.',
            'sender_msisdn.prohibited' => 'Sender is determined from your account.',
            'receiver_msisdn.prohibited' => 'Receiver is determined from your account.',
            'customer_id.prohibited' => 'Customer identity is determined from your account.',
            'voucher_code.prohibited' => 'Voucher identity is determined from the URL.',
        ];
    }

    private function jsonIntegerAmountRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_int($value)) {
                $fail('Amount must be a whole XAF integer.');

                return;
            }

            if (XafAmount::positiveWholeUnits($value) === null) {
                $fail('Amount must be a whole XAF value of at least 1.');
            }
        };
    }
}
