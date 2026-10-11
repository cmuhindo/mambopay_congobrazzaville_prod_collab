<?php

namespace App\Http\Requests\Api\V1;

use App\Models\PopularMerchant;
use Illuminate\Validation\Rule;

class UpdatePopularMerchantRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'status' => [
                'required',
                'string',
                Rule::in([PopularMerchant::STATUS_ACTIVE, PopularMerchant::STATUS_INACTIVE]),
            ],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
            'merchant_id' => 'prohibited',
            'display_order' => 'prohibited',
            'id' => 'prohibited',
            'logo_url' => 'prohibited',
            'popular_logo_url' => 'prohibited',
        ];
    }
}
