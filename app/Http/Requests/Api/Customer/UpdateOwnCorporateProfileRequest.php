<?php

namespace App\Http\Requests\Api\Customer;

use App\Http\Requests\Concerns\NormalizesCongoMsisdns;
use App\Models\Customer;
use App\Support\CorporateProfileRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOwnCorporateProfileRequest extends FormRequest
{
    use NormalizesCongoMsisdns {
        congoMsisdnFields as protected baseCongoMsisdnFields;
    }

    public function authorize(): bool
    {
        return $this->user() instanceof Customer;
    }

    public function rules(): array
    {
        $customerId = (int) ($this->user()?->id ?? 0);
        $rules = CorporateProfileRules::business(withMsisdn: false);
        $rules['company_phone'] = $this->congoMobileRules(required: true);
        $rules['primary_contact_phone'] = $this->congoMobileRules(required: true);
        $rules['company_email'][] = Rule::unique('corporate_profiles', 'company_email')
            ->ignore($customerId, 'customer_id');

        return $rules;
    }

    protected function congoMsisdnFields(): array
    {
        return array_merge($this->baseCongoMsisdnFields(), [
            'company_phone',
            'primary_contact_phone',
        ]);
    }
}
