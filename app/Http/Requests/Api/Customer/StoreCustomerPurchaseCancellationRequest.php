<?php

namespace App\Http\Requests\Api\Customer;

use App\Support\AuthenticatedCustomerResolver;
use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerPurchaseCancellationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return AuthenticatedCustomerResolver::resolve($this) !== null;
    }

    public function rules(): array
    {
        return [
            'amount' => 'prohibited',
            'fee' => 'prohibited',
            'cancellation_fee' => 'prohibited',
            'refund_amount' => 'prohibited',
            'remaining_value' => 'prohibited',
            'total' => 'prohibited',
            'collection_amount' => 'prohibited',
            'provider_amount' => 'prohibited',
            'voucher_code' => 'prohibited',
            'sender_msisdn' => 'prohibited',
            'receiver_msisdn' => 'prohibited',
            'customer_id' => 'prohibited',
            'refund_recipient' => 'prohibited',
            'payout_msisdn' => 'prohibited',
            'account_number' => 'prohibited',
            'status' => 'prohibited',
            'transaction_status' => 'prohibited',
            'currency' => 'prohibited',
            'payment_method' => 'prohibited',
            'payment_provider' => 'prohibited',
            'ext_id' => 'prohibited',
            'external_txn_id' => 'prohibited',
            'session_identifier' => 'prohibited',
            'journey_identifier' => 'prohibited',
        ];
    }

    public function messages(): array
    {
        return [
            'amount.prohibited' => 'Refund amount is determined by the voucher.',
            'fee.prohibited' => 'Cancellation fee is determined by the server.',
            'cancellation_fee.prohibited' => 'Cancellation fee is determined by the server.',
            'refund_amount.prohibited' => 'Refund amount is determined by the voucher.',
            'sender_msisdn.prohibited' => 'Refund recipient is determined from your account.',
            'receiver_msisdn.prohibited' => 'Receiver cannot be supplied.',
            'customer_id.prohibited' => 'Customer identity is determined from your account.',
            'voucher_code.prohibited' => 'Voucher identity is determined from the purchase.',
        ];
    }
}
