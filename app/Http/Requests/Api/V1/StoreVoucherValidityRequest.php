<?php

namespace App\Http\Requests\Api\V1;

class StoreVoucherValidityRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'validity_name' => 'required|string|max:191|unique:voucher_validities,validity_name',
            'no_of_days' => ['required', 'integer', 'min:1'],
            'status' => 'prohibited',
            'id' => 'prohibited',
        ];
    }
}
