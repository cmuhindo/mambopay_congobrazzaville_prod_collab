<?php

namespace App\Http\Requests\Api\V1;

class ReorderPopularMerchantsRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'min:1', 'distinct'],
        ];
    }
}
