<?php

namespace App\Http\Resources;

use App\Models\CustomerOffering;
use App\Models\MerchantOutlet;
use App\Support\CustomerMerchantIdentity;
use App\Support\CustomerOfferingKinds;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer-safe discovery row.
 *
 * Purchaseable offerings expose catalogue pointers only. Amounts, fees,
 * collection, payout, MSISDNs and provider ids are absent.
 */
class CustomerOfferingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CustomerOffering $offering */
        $offering = $this->resource;
        $purchaseable = CustomerOfferingKinds::isPurchaseable((string) $offering->kind);

        $payload = [
            'id' => $offering->id,
            'kind' => $offering->kind,
            'title' => $offering->title,
            'short_description' => $offering->short_description,
            'detailed_description' => $offering->detailed_description,
            'terms' => $offering->terms,
            'image_url' => $offering->imageUrl(),
            'featured' => (bool) $offering->featured,
            'starts_at' => optional($offering->starts_at)?->toIso8601String(),
            'ends_at' => optional($offering->ends_at)?->toIso8601String(),
            'category_name' => $offering->category?->category_name,
            'merchant_name' => $offering->merchant?->merchant_name,
            'merchant_logo_url' => $offering->merchant?->logoUrl(),
            'outlet_name' => $offering->outlet?->name,
            'validity_name' => $offering->validity?->validity_name,
            'purchaseable' => $purchaseable,
        ];

        if ($purchaseable) {
            $category = $offering->category;
            $merchant = $offering->merchant;
            $outlet = $offering->outlet;
            $validity = $offering->validity;
            $payload['purchase'] = [
                'available' => true,
                'category' => $category === null ? null : [
                    'id' => $category->id,
                    'category_name' => $category->category_name,
                    'coupon_name' => $category->coupon_name,
                ],
                'merchant' => CustomerMerchantIdentity::payload($merchant),
                'outlet' => ($outlet === null || (string) $outlet->status !== MerchantOutlet::STATUS_ACTIVE)
                    ? null
                    : [
                        'id' => $outlet->id,
                        'name' => $outlet->name,
                        'scope' => 'outlet',
                    ],
                'validity' => ($validity === null || (string) $validity->status !== 'active')
                    ? null
                    : [
                        'id' => $validity->id,
                        'validity_name' => $validity->validity_name,
                        'no_of_days' => $validity->no_of_days,
                    ],
            ];
        }

        return $payload;
    }
}
