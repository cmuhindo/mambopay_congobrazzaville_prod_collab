<?php

namespace App\Http\Resources;

use App\Models\NewsletterCampaign;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminNewsletterCampaignResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var NewsletterCampaign $campaign */
        $campaign = $this->resource;

        return [
            'id' => $campaign->id,
            'channel' => $campaign->channel,
            'name' => $campaign->name,
            'subject' => $campaign->subject,
            'preview_text' => $campaign->preview_text,
            'language' => $campaign->language,
            'heading' => $campaign->heading,
            'body' => $campaign->body,
            'cta_label' => $campaign->cta_label,
            'cta_url' => $campaign->cta_url,
            'offering_ids' => $campaign->offeringIdList(),
            'audience' => $campaign->audience,
            'status' => $campaign->status,
            'scheduled_at' => optional($campaign->scheduled_at)?->toIso8601String(),
            'sent_at' => optional($campaign->sent_at)?->toIso8601String(),
            'recipient_count' => (int) $campaign->recipient_count,
            'queued_count' => (int) $campaign->queued_count,
            'sent_count' => (int) $campaign->sent_count,
            'failed_count' => (int) $campaign->failed_count,
            'created_at' => optional($campaign->created_at)?->toIso8601String(),
            'updated_at' => optional($campaign->updated_at)?->toIso8601String(),
        ];
    }
}
