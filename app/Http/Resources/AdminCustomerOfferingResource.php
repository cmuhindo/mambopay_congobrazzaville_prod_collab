<?php

namespace App\Http\Resources;

use App\Models\CustomerOffering;
use App\Support\CustomerOfferingKinds;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Admin presentation of a customer offering.
 *
 * Does not include face, fee, collection, or payout. Catalogue ids are
 * pointers into the certified purchase path.
 */
class AdminCustomerOfferingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CustomerOffering $offering */
        $offering = $this->resource;

        return [
            'id' => $offering->id,
            'kind' => $offering->kind,
            'title' => $offering->title,
            'short_description' => $offering->short_description,
            'detailed_description' => $offering->detailed_description,
            'terms' => $offering->terms,
            'image_url' => $offering->imageUrl(),
            'category_id' => $offering->category_id,
            'category_name' => $offering->category?->category_name,
            'merchant_id' => $offering->merchant_id,
            'merchant_name' => $offering->merchant?->merchant_name,
            'outlet_id' => $offering->outlet_id,
            'outlet_name' => $offering->outlet?->name,
            'validity_id' => $offering->validity_id,
            'validity_name' => $offering->validity?->validity_name,
            'voucher_id' => $offering->voucher_id,
            'display_order' => (int) $offering->display_order,
            'featured' => (bool) $offering->featured,
            'status' => $offering->status,
            'starts_at' => optional($offering->starts_at)?->toIso8601String(),
            'ends_at' => optional($offering->ends_at)?->toIso8601String(),
            'purchaseable' => CustomerOfferingKinds::isPurchaseable((string) $offering->kind),
            'updated_at' => optional($offering->updated_at)?->toIso8601String(),
        ];
    }
}
