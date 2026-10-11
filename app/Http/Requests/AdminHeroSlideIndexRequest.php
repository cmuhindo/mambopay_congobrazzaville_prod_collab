<?php

namespace App\Http\Requests;

use App\Http\Requests\Api\V1\AdminApiFormRequest;
use Illuminate\Validation\Rule;

class AdminHeroSlideIndexRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', Rule::in(['draft', 'active', 'inactive'])],
            'search' => ['nullable', 'string', 'max:191'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
