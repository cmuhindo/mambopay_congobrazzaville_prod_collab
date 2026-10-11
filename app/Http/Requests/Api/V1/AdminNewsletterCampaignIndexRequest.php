<?php

namespace App\Http\Requests\Api\V1;

class AdminNewsletterCampaignIndexRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', 'max:32'],
            'search' => ['nullable', 'string', 'max:191'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
