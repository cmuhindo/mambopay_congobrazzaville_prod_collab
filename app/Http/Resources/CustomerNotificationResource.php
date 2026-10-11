<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer-safe inbox payload. No provider refs, tokens, or payout MSISDNs.
 *
 * `title` and `message` remain the stored fallback copy. Flutter localizes
 * from `type` + `params` and must not treat stored French bodies as the
 * source of truth for display language.
 */
class CustomerNotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $metadata = is_array($this->metadata) ? $this->metadata : [];
        $safe = [];
        foreach (['purchase_id', 'voucher_id', 'redemption_id', 'refund_id', 'remainder_voucher_id'] as $key) {
            if (isset($metadata[$key]) && is_numeric($metadata[$key])) {
                $safe[$key] = (int) $metadata[$key];
            }
        }

        $params = [];
        foreach ([
            'voucher_name',
            'category_name',
            'amount',
            'currency',
            'merchant_name',
            'outlet_name',
            'voucher_code',
            'remaining_amount',
            'is_gift',
            'audience',
            'purchaser_name',
            'purchaser_phone',
            'recipient_name',
            'recipient_phone',
            'redemption_type',
            'occurred_at',
        ] as $key) {
            if (! isset($metadata[$key])) {
                continue;
            }
            $value = trim((string) $metadata[$key]);
            if ($value === '') {
                continue;
            }
            if (in_array($key, ['amount', 'remaining_amount'], true) && preg_match('/^\d+$/', $value)) {
                $params[$key] = (int) $value;
                continue;
            }
            $params[$key] = $value;
        }

        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $this->title,
            'message' => $this->body,
            'read_at' => optional($this->read_at)?->toIso8601String(),
            'created_at' => optional($this->created_at)?->toIso8601String(),
            'reference_type' => $this->reference_type,
            'reference_id' => $this->reference_id === null ? null : (int) $this->reference_id,
            'metadata' => $safe === [] ? (object) [] : $safe,
            'params' => $params === [] ? (object) [] : $params,
        ];
    }
}
