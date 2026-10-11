<?php

namespace App\Http\Requests\Api\V1;

use App\Support\CorporateProfileRules;
use Illuminate\Validation\Rule;

class UpdateCorporateProfileRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        $customerId = (int) $this->route('customer');
        $rules = CorporateProfileRules::business(withMsisdn: false);
        $rules['company_phone'] = $this->congoMobileRules(required: true);
        $rules['primary_contact_phone'] = $this->congoMobileRules(required: true);
        $rules['company_email'][] = Rule::unique('corporate_profiles', 'company_email')
            ->ignore($customerId, 'customer_id');

        return $rules;
    }

    protected function congoMsisdnFields(): array
    {
        return array_merge(parent::congoMsisdnFields(), [
            'company_phone',
            'primary_contact_phone',
        ]);
    }
}
