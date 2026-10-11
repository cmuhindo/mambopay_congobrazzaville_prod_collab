<?php

namespace App\Http\Requests\Api\V1;

use App\Models\BulkTemplateField;
use Illuminate\Validation\Rule;

class UpdateBulkTemplateFieldRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'label' => ['sometimes', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'data_type' => ['sometimes', Rule::in(BulkTemplateField::TYPES)],
            'is_required' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
            'options' => ['required_if:data_type,select', 'array', 'max:20'],
            'options.*' => ['required', 'string', 'max:80'],
            'field_key' => 'prohibited',
            'is_system' => 'prohibited',
        ];
    }
}
