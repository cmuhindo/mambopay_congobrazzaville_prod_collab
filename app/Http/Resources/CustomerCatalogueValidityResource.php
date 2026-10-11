<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer-safe validity browse row.
 *
 * Global voucher_validities. Not attached to Voucher, Category, or Merchant.
 */
class CustomerCatalogueValidityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'validity_name' => $this->validity_name,
            'no_of_days' => $this->no_of_days,
        ];
    }
}
