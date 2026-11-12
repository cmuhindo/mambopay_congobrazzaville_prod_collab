<?php

namespace App\Http\Requests\Api\Customer;

use App\Http\Requests\Concerns\NormalizesCongoMsisdns;
use App\Models\Merchant;
use App\Models\Customer;
use App\Models\WebCustomerCredential;
use App\Support\CongoMsisdn;
use App\Support\CongoVoucherRecipientMsisdn;
use App\Support\AuthenticatedCustomerResolver;
use App\Support\CustomerCatalogueQuery;
use App\Support\XafAmount;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerPurchaseRequest extends FormRequest
{
    use NormalizesCongoMsisdns;

    public function authorize(): bool
    {
        return AuthenticatedCustomerResolver::resolve($this) !== null;
    }

    protected function prepareForValidation(): void
    {
        $raw = $this->exists('personal_message')
            ? $this->input('personal_message')
            : $this->input('message');

        if (! is_string($raw)) {
            return;
        }

        $normalized = trim(strip_tags($raw));
        $this->merge([
            'personal_message' => $normalized === '' ? null : $normalized,
        ]);
    }

    public function rules(): array
    {
        return [
            'category_id' => ['required', 'integer', 'min:1'],
            'merchant_id' => ['nullable', 'integer', 'min:1'],
            'offering_id' => ['nullable', 'integer', 'min:1'],
            'amount' => ['required', $this->jsonIntegerAmountRule()],
            'validity_id' => ['required', 'integer', 'min:1', 'exists:voucher_validities,id'],
            'receiver_msisdn' => $this->webGiftRecipientRules(),
            // Optional eVoucher note. Empty values are stored as NULL.
            'personal_message' => ['nullable', 'string', 'max:180'],

            'sender_msisdn' => 'prohibited',
            'customer_id' => 'prohibited',
            'voucher_id' => 'prohibited',
            'merchant_token' => 'prohibited',
            'issuance_token' => 'prohibited',
            'outlet_id' => 'prohibited',
            'status' => 'prohibited',
            'transaction_status' => 'prohibited',
            'voucher_code' => 'prohibited',
            'external_txn_id' => 'prohibited',
            'currency' => 'prohibited',
            'payment_method' => 'prohibited',
            'payment_provider' => 'prohibited',
            'session_identifier' => 'prohibited',
            'journey_identifier' => 'prohibited',
            'fee' => 'prohibited',
            'purchase_fee' => 'prohibited',
            'total' => 'prohibited',
            'total_charged' => 'prohibited',
            'collection_amount' => 'prohibited',
            'provider_amount' => 'prohibited',
            'beneficiary_id' => 'prohibited',
            'donation_beneficiary_id' => 'prohibited',
            'payout_msisdn' => 'prohibited',
            'payout' => 'prohibited',
            'payout_amount' => 'prohibited',
            'settlement_msisdn' => 'prohibited',
        ];
    }

    /**
     * Airtel is allowed only as a different recipient on the web Gift path.
     * Self-purchase and non-web requests retain the existing phone rules.
     */
    private function webGiftRecipientRules(): array
    {
        $rules = $this->congoMobileRules(required: true);
        $credential = $this->attributes->get('web_customer_credential');
        $customer = AuthenticatedCustomerResolver::resolve($this);

        if (! $credential instanceof WebCustomerCredential
            || ! $customer instanceof Customer) {
            return $rules;
        }

        $recipient = CongoVoucherRecipientMsisdn::canonical(
            (string) $this->input('receiver_msisdn')
        );
        $account = CongoVoucherRecipientMsisdn::canonical(
            (string) $customer->msisdn
        );

        if ($account === null || ! CongoMsisdn::isMtnMobile($account)) {
            return [
                'required',
                'string',
                'max:32',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $fail('Payments must be made from an MTN Congo number starting with 06.');
                },
            ];
        }

        if ($recipient === null) {
            return $rules;
        }

        if ($recipient === $account) {
            return [
                'required',
                'string',
                'max:32',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value) || ! CongoMsisdn::isMtnMobile($value)) {
                        $fail('Self-purchases require a valid MTN Congo number starting with 06.');
                    }
                },
            ];
        }

        return [
            'required',
            'string',
            'max:32',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value)
                    || ! CongoVoucherRecipientMsisdn::isValid($value)) {
                    $fail('Enter a valid mobile number for the selected country.');
                }
            },
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $categoryId = (int) $this->input('category_id');
            if (CustomerCatalogueQuery::issuableCategory($categoryId) === null) {
                $validator->errors()->add('category_id', 'The selected category is not available for purchase.');

                return;
            }

            $validity = \App\Models\voucherValidity::query()
                ->whereKey((int) $this->input('validity_id'))
                ->where('status', 'active')
                ->first();

            if ($validity === null) {
                $validator->errors()->add('validity_id', 'The selected validity is not available.');
            }

            $merchantId = $this->input('merchant_id');
            if ($merchantId === null || $merchantId === '') {
                return;
            }

            $merchant = Merchant::query()
                ->whereKey((int) $merchantId)
                ->where('status', 'active')
                ->where('category_id', $categoryId)
                ->first();

            if ($merchant === null) {
                $validator->errors()->add('merchant_id', 'The selected merchant is not available for this category.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'amount.required' => 'Amount must be a whole XAF integer.',
            'fee.prohibited' => 'Purchase fee is determined by the server.',
            'purchase_fee.prohibited' => 'Purchase fee is determined by the server.',
            'total.prohibited' => 'Collection total is determined by the server.',
            'total_charged.prohibited' => 'Collection total is determined by the server.',
            'collection_amount.prohibited' => 'Collection total is determined by the server.',
            'provider_amount.prohibited' => 'Provider amount cannot be supplied.',
            'outlet_id.prohibited' => 'Outlet selection is not available.',
            'offering_id.integer' => 'The selected offering is not available.',
            'sender_msisdn.prohibited' => 'Sender is determined from your account.',
            'customer_id.prohibited' => 'Customer identity is determined from your account.',
        ];
    }

    private function jsonIntegerAmountRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_int($value)) {
                $fail('Amount must be a whole XAF integer.');

                return;
            }

            $units = XafAmount::positiveWholeUnits($value);
            if ($units === null || $units > 1000000) {
                $fail('Amount must be a whole XAF value between 1 and 1000000.');
            }
        };
    }
}
