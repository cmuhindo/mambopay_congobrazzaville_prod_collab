<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'customer_id' => (int) $this->id,
            'msisdn' => $this->msisdn,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'user_type' => $this->user_type,
            'status' => $this->status,
            'registration_date' => $this->registration_date,
            'corporate_profile' => $this->whenLoaded(
                'corporateProfile',
                fn () => $this->corporateProfile === null
                    ? null
                    : (new CorporateProfileResource($this->corporateProfile))->resolve($request)
            ),
            'bulk_purchase' => $this->whenLoaded('entitlement', function () {
                $accountType = $this->entitlement?->account_type;
                $enabled = (bool) ($this->entitlement?->bulk_purchase_enabled ?? false);
                $status = $this->entitlement?->bulk_purchase_status;

                return [
                    'account_type' => $accountType,
                    'enabled' => $enabled,
                    'status' => $status,
                    'eligible' => $accountType === 'corporate'
                        && $enabled
                        && $status === 'active',
                ];
            }),
            'entitlement' => $this->whenLoaded('entitlement', function () {
                return [
                    'account_type' => $this->entitlement?->account_type,
                    'bulk_purchase_enabled' => (bool) ($this->entitlement?->bulk_purchase_enabled ?? false),
                    'bulk_purchase_status' => $this->entitlement?->bulk_purchase_status,
                ];
            }),
        ];
    }
}
