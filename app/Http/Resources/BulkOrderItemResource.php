<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer-safe bulk line. customer_voucher_id is null until a later handoff.
 */
class BulkOrderItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_name' => $this->employee_name,
            'employee_msisdn' => $this->employee_msisdn,
            'category_id' => (int) $this->category_id,
            'category_name' => $this->relationLoaded('category') ? $this->category?->category_name : null,
            'merchant_scope' => $this->merchant_scope,
            'merchant_id' => $this->merchant_id !== null ? (int) $this->merchant_id : null,
            'merchant_code' => $this->merchant_code,
            'validity_id' => (int) $this->validity_id,
            'validity_name' => $this->relationLoaded('validity') ? $this->validity?->validity_name : null,
            'requested_amount' => (int) $this->requested_amount,
            'personal_message' => $this->personal_message,
            'orchestration_state' => $this->orchestration_state,
            'rejection_reason' => $this->rejection_reason,
            'custom_fields' => $this->custom_fields,
            'customer_voucher_id' => $this->customer_voucher_id !== null ? (int) $this->customer_voucher_id : null,
        ];
    }
}
