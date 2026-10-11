<?php

namespace App\Http\Requests\Api\V1;

use App\Models\BulkTemplateField;
use Illuminate\Validation\Rule;

class StoreBulkTemplateFieldRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'field_key' => ['required', 'regex:/^[a-z][a-z0-9_]{1,40}$/', Rule::notIn(BulkTemplateField::SYSTEM_KEYS)],
            'label' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'data_type' => ['required', Rule::in(BulkTemplateField::TYPES)],
            'is_required' => ['required', 'boolean'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'options' => ['required_if:data_type,select', 'array', 'min:1', 'max:20'],
            'options.*' => ['required', 'string', 'max:80'],
        ];
    }
}
