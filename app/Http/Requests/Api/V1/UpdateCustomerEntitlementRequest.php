<?php

namespace App\Http\Requests\Api\V1;

use App\Models\CustomerEntitlement;
use Illuminate\Validation\Rule;

class UpdateCustomerEntitlementRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'account_type' => ['required', 'string', Rule::in(CustomerEntitlement::ACCOUNT_TYPES)],
            'bulk_purchase_enabled' => ['required', 'boolean'],
            'bulk_purchase_status' => ['required', 'string', Rule::in(CustomerEntitlement::BULK_STATUSES)],
            'suspension_reason' => ['nullable', 'string', 'max:255'],
            'eligible' => 'prohibited',
            'customer_id' => 'prohibited',
            'updated_by' => 'prohibited',
            'id' => 'prohibited',
            'status' => 'prohibited',
            'user_type' => 'prohibited',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($this->input('account_type') === CustomerEntitlement::ACCOUNT_INDIVIDUAL
                && $this->boolean('bulk_purchase_enabled')) {
                $validator->errors()->add(
                    'bulk_purchase_enabled',
                    'Bulk purchase cannot be enabled for an individual customer.'
                );
            }
        });
    }
}
