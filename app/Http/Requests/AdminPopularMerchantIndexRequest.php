<?php

namespace App\Http\Requests;

use App\Http\Requests\Api\V1\AdminApiFormRequest;
use App\Models\PopularMerchant;
use Illuminate\Validation\Rule;

class AdminPopularMerchantIndexRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'status' => [
                'nullable',
                'string',
                Rule::in([PopularMerchant::STATUS_ACTIVE, PopularMerchant::STATUS_INACTIVE]),
            ],
            'search' => ['nullable', 'string', 'max:191'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
