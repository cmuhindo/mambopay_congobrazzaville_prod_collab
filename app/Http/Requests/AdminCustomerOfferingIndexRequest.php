<?php

namespace App\Http\Requests;

use App\Support\CustomerOfferingKinds;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminCustomerOfferingIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'kind' => ['nullable', 'string', Rule::in(CustomerOfferingKinds::ALL)],
            'status' => ['nullable', 'string', Rule::in(['draft', 'active', 'inactive'])],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'merchant_id' => ['nullable', 'integer', 'min:1'],
            'featured' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:64'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (! $this->exists('featured')) {
            return;
        }

        $raw = $this->input('featured');
        if (is_bool($raw)) {
            return;
        }

        $normalized = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($normalized !== null) {
            $this->merge(['featured' => $normalized]);
        }
    }
}
