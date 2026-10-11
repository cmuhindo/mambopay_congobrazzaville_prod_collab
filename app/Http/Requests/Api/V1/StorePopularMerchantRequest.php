<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Merchant;
use App\Models\PopularMerchant;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class StorePopularMerchantRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'merchant_id' => ['required_without:merchant_ids', 'integer', 'min:1'],
            'merchant_ids' => ['required_without:merchant_id', 'array', 'min:1', 'max:'.PopularMerchant::MAX_ENTRIES],
            'merchant_ids.*' => ['integer', 'min:1', 'distinct'],
            'status' => [
                'nullable',
                'string',
                Rule::in([PopularMerchant::STATUS_ACTIVE, PopularMerchant::STATUS_INACTIVE]),
            ],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'display_order' => 'prohibited',
            'id' => 'prohibited',
            'logo_url' => 'prohibited',
            'popular_logo_url' => 'prohibited',
        ];
    }

    /**
     * @return list<int>
     */
    public function merchantIds(): array
    {
        $ids = $this->input('merchant_ids');
        if (is_array($ids) && $ids !== []) {
            $unique = [];
            foreach ($ids as $id) {
                $unique[(int) $id] = true;
            }

            return array_keys($unique);
        }

        $single = (int) $this->input('merchant_id');

        return $single > 0 ? [$single] : [];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $ids = $this->merchantIds();
            if ($ids === []) {
                $validator->errors()->add('merchant_ids', 'Select at least one merchant.');

                return;
            }

            $existingMerchants = Merchant::query()
                ->whereIn('id', $ids)
                ->pluck('id')
                ->all();
            $missing = array_values(array_diff($ids, array_map('intval', $existingMerchants)));
            if ($missing !== []) {
                $validator->errors()->add(
                    'merchant_ids',
                    'Each Popular with Congolese entry must reference an existing merchant.'
                );

                return;
            }

            $already = PopularMerchant::query()
                ->whereIn('merchant_id', $ids)
                ->pluck('merchant_id')
                ->all();
            if ($already !== []) {
                $validator->errors()->add(
                    'merchant_ids',
                    'That merchant is already in Popular with Congolese.'
                );

                return;
            }

            $current = PopularMerchant::query()->count();
            if (($current + count($ids)) > PopularMerchant::MAX_ENTRIES) {
                $validator->errors()->add(
                    'merchant_ids',
                    'Popular with Congolese can include at most '.PopularMerchant::MAX_ENTRIES.' merchants.'
                );
            }
        });
    }
}
