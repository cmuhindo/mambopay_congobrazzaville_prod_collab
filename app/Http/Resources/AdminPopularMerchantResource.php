<?php

namespace App\Http\Resources;

use App\Models\PopularMerchant;
use App\Support\CustomerMerchantIdentity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminPopularMerchantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PopularMerchant $entry */
        $entry = $this->resource;
        $merchant = $entry->merchant;
        $identity = CustomerMerchantIdentity::payload($merchant);

        return [
            'id' => $entry->id,
            'merchant_id' => $entry->merchant_id,
            'display_order' => (int) $entry->display_order,
            'status' => $entry->status,
            'starts_at' => optional($entry->starts_at)?->toIso8601String(),
            'ends_at' => optional($entry->ends_at)?->toIso8601String(),
            'merchant' => $identity === null ? null : array_merge($identity, [
                'category_id' => $merchant?->category_id,
                'category_name' => $merchant?->displayCategoryName(),
                'status' => $merchant?->status,
            ]),
            'updated_at' => optional($entry->updated_at)?->toIso8601String(),
        ];
    }
}
