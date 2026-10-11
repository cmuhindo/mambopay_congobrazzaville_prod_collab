<?php

namespace App\Http\Resources;

use App\Support\CongoMsisdn;
use App\Support\MsisdnMask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Purchaser-safe purchase status payload.
 *
 * This is not CustomerVoucherResource and not the receiver wallet resource.
 * Voucher codes stay on My Vouchers. Payment internals stay off this contract.
 * amount is voucher face value. purchase_fee and collection_amount are
 * server-derived; clients must not calculate them.
 */
class CustomerPurchaseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sender = (string) $this->sender_msisdn;
        $receiver = (string) $this->receiver_msisdn;

        return [
            'id' => $this->id,
            'status' => $this->status,
            'transaction_status' => $this->transaction_status,
            'status_message' => $this->status_message,
            'amount' => $this->amount,
            'purchase_fee' => (int) ($this->wallet_collection_fees ?? 0),
            'collection_amount' => (int) $this->amount + (int) ($this->wallet_collection_fees ?? 0),
            'currency' => (string) config('momo.currency', 'XAF'),
            'is_self' => CongoMsisdn::matches($sender, $receiver),
            'receiver_display' => '••••'.MsisdnMask::suffix($receiver),

            'voucher_name' => $this->voucher_name,
            'coupon_name' => $this->coupon_name,

            'merchant_id' => $this->merchant_locked
                ? ($this->locked_merchant_id ?? $this->merchant_id)
                : null,
            'merchant_name' => $this->merchant_name,
            'target_scope' => $this->merchant_locked ? 'merchant' : 'category',
            'redeemable_at' => null,

            'outlet_id' => null,
            'outlet_name' => null,

            'voucher_expiry_date' => $this->voucher_expiry_date,
            'created_at' => optional($this->created_at)?->toIso8601String(),
        ];
    }
}
