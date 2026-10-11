<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Validation\Rule;

class UpdateVoucherValidityRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        $id = $this->route('voucher_validity');

        return [
            'validity_name' => [
                'required',
                'string',
                'max:191',
                Rule::unique('voucher_validities', 'validity_name')
                    ->ignore($id),
            ],
            'no_of_days' => [
                'required',
                'integer',
                'min:1',
            ],
            'status' => [
                'required',
                'string',
                Rule::in(['active', 'inactive']),
            ],
        ];
    }
}
