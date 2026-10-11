<?php

namespace App\Http\Requests\Api\V1;

use App\Models\NewsletterCampaign;
use Illuminate\Validation\Rule;

class StoreNewsletterCampaignRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:191'],
            'subject' => ['required', 'string', 'max:191'],
            'preview_text' => ['nullable', 'string', 'max:255'],
            'language' => ['nullable', 'string', Rule::in([
                NewsletterCampaign::LANGUAGE_EN,
                NewsletterCampaign::LANGUAGE_FR,
            ])],
            'heading' => ['nullable', 'string', 'max:191'],
            'body' => ['nullable', 'string', 'max:20000'],
            'cta_label' => ['nullable', 'string', 'max:64'],
            'cta_url' => ['nullable', 'string', 'max:255'],
            'offering_ids' => ['nullable', 'array', 'max:12'],
            'offering_ids.*' => ['integer', 'min:1', 'distinct'],
            'scheduled_at' => ['nullable', 'date'],
            'status' => 'prohibited',
            'channel' => 'prohibited',
            'audience' => 'prohibited',
            'recipient_count' => 'prohibited',
            'sent_count' => 'prohibited',
            'failed_count' => 'prohibited',
        ];
    }
}
