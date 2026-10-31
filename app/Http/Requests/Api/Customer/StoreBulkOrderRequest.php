<?php

namespace App\Http\Requests\Api\Customer;

use App\Models\BulkOrder;
use App\Models\Customer;
use App\Support\BulkWorkbookRowNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Structural bulk submission. Catalogue and MSISDN acceptance are decided
 * per item so one bad line does not reject the whole order.
 *
 * Amount is a positive whole number up to 1000000. That is a development
 * structural bound. It is not a claim about Staging's live minimum.
 */
class StoreBulkOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof Customer;
    }

    protected function prepareForValidation(): void
    {
        $normalizedPayload = app(BulkWorkbookRowNormalizer::class)->normalizePayload($this->all());
        $this->merge($normalizedPayload);

        $reference = $this->input('client_reference');
        if (is_string($reference)) {
            $reference = trim($reference);
            $this->merge([
                'client_reference' => $reference === '' ? null : $reference,
            ]);
        }

        $items = $this->input('items');
        if (! is_array($items)) {
            return;
        }

        $normalized = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                $normalized[] = $item;

                continue;
            }

            if (array_key_exists('employee_name', $item) && is_string($item['employee_name'])) {
                $item['employee_name'] = trim($item['employee_name']);
            }

            if (array_key_exists('employee_msisdn', $item) && is_string($item['employee_msisdn'])) {
                $item['employee_msisdn'] = trim($item['employee_msisdn']);
            }

            if (array_key_exists('personal_message', $item) && is_string($item['personal_message'])) {
                $message = trim(strip_tags($item['personal_message']));
                $item['personal_message'] = $message === '' ? null : $message;
            }

            $normalized[] = $item;
        }

        $this->merge(['items' => $normalized]);

        $scope = $this->input('merchant_scope');
        $merchantId = $this->input('merchant_id');
        $hasMerchant = $merchantId !== null && $merchantId !== '';
        if (($scope === null || $scope === '') && ! $hasMerchant) {
            $this->merge([
                'merchant_scope' => BulkOrder::SCOPE_ALL,
                'merchant_id' => null,
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'client_reference' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'merchant_scope' => ['required', Rule::in(BulkOrder::SCOPES)],
            'merchant_id' => ['nullable', 'integer', 'min:1'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.employee_name' => ['required', 'string', 'max:120'],
            'items.*.employee_msisdn' => ['required', 'string', 'max:32'],
            'items.*.category_id' => ['nullable', 'integer', 'min:1'],
            'items.*.validity_id' => ['required', 'integer', 'min:1'],
            'items.*.amount' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.personal_message' => ['nullable', 'string', 'max:500'],
            'items.*.custom_fields' => ['nullable', 'array'],
            'items.*.custom_fields.*' => ['nullable'],
            'items.*.custom_fields.employee_name' => 'prohibited',
            'items.*.custom_fields.employee_msisdn' => 'prohibited',
            'items.*.custom_fields.category_id' => 'prohibited',
            'items.*.custom_fields.validity_id' => 'prohibited',
            'items.*.custom_fields.amount' => 'prohibited',
            'items.*.custom_fields.personal_message' => 'prohibited',
            'items.*.custom_fields.merchant_scope' => 'prohibited',
            'items.*.custom_fields.merchant_code' => 'prohibited',
            'items.*.custom_fields.merchant_id' => 'prohibited',
            'items.*.merchant_scope' => ['nullable', Rule::in(BulkOrder::SCOPES)],
            'items.*.merchant_id' => ['nullable', 'integer', 'min:1'],
            'items.*.merchant_code' => ['nullable', 'string', 'max:120'],

            'customer_id' => 'prohibited',
            'sender_msisdn' => 'prohibited',
            'outlet_id' => 'prohibited',
            'voucher_code' => 'prohibited',
            'external_txn_id' => 'prohibited',
            'payment_status' => 'prohibited',
            'transaction_status' => 'prohibited',
            'payment_method' => 'prohibited',
            'payment_provider' => 'prohibited',
            'fee' => 'prohibited',
            'purchase_fee' => 'prohibited',
            'collection_amount' => 'prohibited',
            'items.*.customer_id' => 'prohibited',
            'items.*.sender_msisdn' => 'prohibited',
            'items.*.outlet_id' => 'prohibited',
            'items.*.voucher_code' => 'prohibited',
            'items.*.external_txn_id' => 'prohibited',
            'items.*.payment_status' => 'prohibited',
            'items.*.transaction_status' => 'prohibited',
            'items.*.payment_method' => 'prohibited',
            'items.*.payment_provider' => 'prohibited',
            'items.*.fee' => 'prohibited',
            'items.*.purchase_fee' => 'prohibited',
            'items.*.collection_amount' => 'prohibited',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $scope = $this->input('merchant_scope');
            $merchantId = $this->input('merchant_id');
            $hasMerchant = $merchantId !== null && $merchantId !== '';
            if ($scope === BulkOrder::SCOPE_ALL && $hasMerchant) {
                $validator->errors()->add(
                    'merchant_id',
                    'merchant_id must be empty when merchant scope is All Merchants.'
                );
            }
            if ($scope === BulkOrder::SCOPE_SPECIFIC && ! $hasMerchant) {
                $validator->errors()->add(
                    'merchant_id',
                    'A merchant is required when merchant scope is Specific Merchant.'
                );
            }

            $this->assertRowChoices($validator);
        });
    }

    private function assertRowChoices(Validator $validator): void
    {
        $items = $this->input('items');
        if (! is_array($items) || $items === []) {
            return;
        }

        $orderCategory = $this->input('category_id');
        $orderCategory = is_numeric($orderCategory) ? (int) $orderCategory : null;

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }
            $missingCategory = ! array_key_exists('category_id', $item)
                || $item['category_id'] === null
                || $item['category_id'] === '';
            if ($missingCategory && $orderCategory === null) {
                $validator->errors()->add(
                    'items.'.$index.'.category_id',
                    'Each employee needs a category, or provide one category_id for the order.'
                );
            }

            $scope = $item['merchant_scope'] ?? null;
            $scope = is_string($scope) ? trim($scope) : null;
            $hasId = array_key_exists('merchant_id', $item)
                && $item['merchant_id'] !== null
                && $item['merchant_id'] !== '';
            $code = array_key_exists('merchant_code', $item) ? trim((string) $item['merchant_code']) : '';
            $hasCode = $code !== '';
            if (($scope === null || $scope === '') && ! $hasId && ! $hasCode) {
                continue;
            }
            if ($scope === null || $scope === '') {
                $scope = BulkOrder::SCOPE_SPECIFIC;
            }
            if ($scope === BulkOrder::SCOPE_ALL && ($hasId || $hasCode)) {
                $validator->errors()->add(
                    'items.'.$index.'.merchant_id',
                    'merchant_id and merchant_code must be empty when the row merchant scope is All Merchants.'
                );
            }
            if ($scope === BulkOrder::SCOPE_SPECIFIC && ! $hasId && ! $hasCode) {
                $validator->errors()->add(
                    'items.'.$index.'.merchant_id',
                    'A merchant id or merchant code is required when the row merchant scope is Specific Merchant.'
                );
            }
        }
    }
}
