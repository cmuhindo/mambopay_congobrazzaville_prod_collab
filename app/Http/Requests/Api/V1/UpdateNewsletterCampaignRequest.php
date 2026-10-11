<?php

namespace App\Http\Requests\Api\V1;

class UpdateNewsletterCampaignRequest extends StoreNewsletterCampaignRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['name'] = ['sometimes', 'required', 'string', 'max:191'];
        $rules['subject'] = ['sometimes', 'required', 'string', 'max:191'];

        return $rules;
    }
}
