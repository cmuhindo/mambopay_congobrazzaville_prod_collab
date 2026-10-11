<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer-safe category browse row.
 *
 * Not VoucherCategoryResource. Amount is absent: it is a purchase input.
 */
class CustomerCatalogueCategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category_name' => $this->category_name,
            'coupon_name' => $this->coupon_name,
        ];
    }
}
