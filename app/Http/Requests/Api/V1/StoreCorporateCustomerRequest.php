<?php

namespace App\Http\Requests\Api\V1;

use App\Support\CorporateProfileRules;
use Illuminate\Validation\Rule;

class StoreCorporateCustomerRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        $rules = CorporateProfileRules::business(withMsisdn: true);
        $rules['msisdn'] = array_merge(
            $this->congoMobileRules(required: true),
            [Rule::unique('customers', 'msisdn')]
        );
        $rules['company_phone'] = $this->congoMobileRules(required: true);
        $rules['primary_contact_phone'] = $this->congoMobileRules(required: true);
        $rules['company_email'][] = Rule::unique('corporate_profiles', 'company_email');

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
