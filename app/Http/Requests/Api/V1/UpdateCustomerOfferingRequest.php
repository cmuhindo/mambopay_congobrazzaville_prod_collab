<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Merchant;
use App\Models\MerchantOutlet;
use App\Support\CustomerCatalogueQuery;
use App\Support\CustomerOfferingKinds;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class UpdateCustomerOfferingRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(CustomerOfferingKinds::ALL)],
            'title' => ['required', 'string', 'max:191'],
            'short_description' => ['nullable', 'string', 'max:255'],
            'detailed_description' => ['nullable', 'string', 'max:5000'],
            'terms' => ['nullable', 'string', 'max:5000'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'merchant_id' => ['nullable', 'integer', 'min:1'],
            'outlet_id' => ['nullable', 'integer', 'min:1'],
            'validity_id' => ['nullable', 'integer', 'min:1'],
            'voucher_id' => ['nullable', 'integer', 'min:1'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'featured' => ['nullable', 'boolean'],
            'status' => ['required', 'string', Rule::in(['draft', 'active', 'inactive'])],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
            'remove_image' => ['nullable', 'boolean'],
            'image_path' => 'prohibited',
            'id' => 'prohibited',
            'amount' => 'prohibited',
            'purchase_fee' => 'prohibited',
            'collection_amount' => 'prohibited',
            'payout' => 'prohibited',
            'payout_amount' => 'prohibited',
            'parent_id' => 'prohibited',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $kind = (string) $this->input('kind');
            if (CustomerOfferingKinds::isPurchaseable($kind)) {
                $categoryId = (int) $this->input('category_id');
                if ($categoryId < 1 || CustomerCatalogueQuery::issuableCategory($categoryId) === null) {
                    $validator->errors()->add('category_id', 'A purchaseable offering must point at an issuable category.');

                    return;
                }

                $merchantId = $this->input('merchant_id');
                if ($merchantId !== null && $merchantId !== '') {
                    $merchant = Merchant::query()
                        ->whereKey((int) $merchantId)
                        ->where('category_id', $categoryId)
                        ->first();
                    if ($merchant === null) {
                        $validator->errors()->add('merchant_id', 'The merchant does not belong to the selected category.');
                    }
                }
            }

            $outletId = $this->input('outlet_id');
            $merchantId = $this->input('merchant_id');
            if ($outletId !== null && $outletId !== '') {
                if ($merchantId === null || $merchantId === '') {
                    $validator->errors()->add(
                        'outlet_id',
                        'An outlet-scoped offering must also specify its merchant.'
                    );

                    return;
                }

                $outlet = MerchantOutlet::query()
                    ->whereKey((int) $outletId)
                    ->where('merchant_id', (int) $merchantId)
                    ->first();
                if ($outlet === null) {
                    $validator->errors()->add('outlet_id', 'The outlet does not belong to the selected merchant.');
                }
            }
        });
    }
}
