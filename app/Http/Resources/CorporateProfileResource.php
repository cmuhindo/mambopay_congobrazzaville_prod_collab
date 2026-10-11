<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Business profile. No PIN, password, or entitlement secret.
 */
class CorporateProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'customer_id' => (int) $this->customer_id,
            'company_name' => $this->company_name,
            'company_email' => $this->company_email,
            'company_phone' => $this->company_phone,
            'registration_number' => $this->registration_number,
            'tax_identifier' => $this->tax_identifier,
            'business_type' => $this->business_type,
            'website' => $this->website,
            'primary_contact_name' => $this->primary_contact_name,
            'primary_contact_email' => $this->primary_contact_email,
            'primary_contact_phone' => $this->primary_contact_phone,
            'business_address' => $this->business_address,
            'city' => $this->city,
            'country' => $this->country,
            'postal_address' => $this->postal_address,
            'updated_at' => optional($this->updated_at)?->toIso8601String(),
        ];
    }
}
