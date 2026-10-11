<?php

namespace App\Http\Resources;

use App\Models\NewsletterSubscriber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminNewsletterSubscriberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var NewsletterSubscriber $subscriber */
        $subscriber = $this->resource;
        $customer = $subscriber->customer;
        $name = null;
        if ($customer !== null) {
            $name = trim((string) $customer->first_name.' '.$customer->last_name);
            $name = $name === '' ? null : $name;
        }

        return [
            'id' => $subscriber->id,
            'email' => $subscriber->email,
            'customer_name' => $name,
            'status' => $subscriber->status,
            'subscribed_at' => optional($subscriber->subscribed_at)?->toIso8601String(),
            'unsubscribed_at' => optional($subscriber->unsubscribed_at)?->toIso8601String(),
            'last_activity_at' => optional($subscriber->updated_at)?->toIso8601String(),
        ];
    }
}
