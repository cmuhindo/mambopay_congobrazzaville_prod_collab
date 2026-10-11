<?php

namespace App\Http\Resources;

use App\Support\CustomerMerchantIdentity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer-safe merchant browse row for a category.
 *
 * Not MerchantResource. Ranking, featured, and ussd_visibility stay off.
 */
class CustomerCatalogueMerchantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return CustomerMerchantIdentity::payload($this->resource) ?? [
            'id' => $this->id,
            'merchant_name' => $this->merchant_name,
            'scope' => 'merchant',
            'logo_url' => null,
        ];
    }
}
