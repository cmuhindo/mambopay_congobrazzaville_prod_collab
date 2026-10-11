<?php

namespace App\Http\Resources;

use App\Models\PopularMerchant;
use App\Support\CustomerMerchantIdentity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer Home Popular with Congolese row. Logo comes from the merchant.
 */
class CustomerPopularMerchantResource extends JsonResource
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
            'display_order' => (int) $entry->display_order,
            'merchant' => $identity === null ? null : array_merge($identity, [
                'category_id' => $merchant?->category_id,
                'category_name' => $merchant?->displayCategoryName(),
            ]),
        ];
    }
}
