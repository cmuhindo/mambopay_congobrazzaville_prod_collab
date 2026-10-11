<?php

namespace App\Http\Requests\Api\V1;

use App\Models\NewsletterSubscriber;
use Illuminate\Validation\Rule;

class AdminNewsletterSubscriberIndexRequest extends AdminApiFormRequest
{
    public function rules(): array
    {
        return [
            'status' => [
                'nullable',
                'string',
                Rule::in([
                    NewsletterSubscriber::STATUS_SUBSCRIBED,
                    NewsletterSubscriber::STATUS_UNSUBSCRIBED,
                ]),
            ],
            'search' => ['nullable', 'string', 'max:191'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
