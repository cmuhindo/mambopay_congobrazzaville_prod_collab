<?php

namespace App\Http\Resources;

use App\Models\Merchant;
use App\Support\CustomerMerchantIdentity;
use App\Support\EvoucherLedgerPersistence;
use App\Support\XafAmount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerDashboardVoucherResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $merchant = $this->displayMerchantForDashboard();

        return [
            'id' => $this->id,
            'parent_voucher_id' => $this->parent_voucher_id === null
                ? null
                : (int) $this->parent_voucher_id,
            'voucher_name' => $this->voucher_name,
            'voucher_type' => $this->voucher_type,
            'categories' => $this->whenLoaded('categories', fn () => $this->categories
                ->map(fn ($category) => [
                    'category_id' => (int) $category->category_id,
                    'category_name' => $category->category_name,
                    'merchant_id' => $category->merchant_id === null
                        ? null : (int) $category->merchant_id,
                    'merchant_name' => $category->merchant_name,
                ])->values()),
            'coupon_name' => $this->coupon_name,
            'amount' => XafAmount::wholeUnits($this->amount),
            'status' => $this->status,
            'transaction_status' => EvoucherLedgerPersistence::purchaseTransactionStatusFrom($this->resource),
            'status_message' => $this->status_message,
            'personal_message' => $this->displayedPersonalMessageForDashboard(),
            'personal_message_translations' => app(\App\Services\VoucherMessageTranslationService::class)
                ->payloadFor($this->resource),

            'merchant_id' => $this->isMerchantLockedForDashboard()
                ? $this->effectiveLockedMerchantIdForDashboard()
                : null,
            'merchant_name' => $this->merchant_name,
            'merchant' => CustomerMerchantIdentity::payload($merchant),
            'merchant_logo_url' => $merchant?->logoUrl(),
            'target_scope' => $this->targetScopeForDashboard(),
            'redeemable_at' => $this->displayedRedeemableAtForDashboard(),

            'outlet_id' => $this->outlet_id,
            'outlet_name' => $this->whenLoaded('outlet', fn () => $this->outlet?->name),

            'voucher_expiry_date' => $this->voucher_expiry_date,
            'created_at' => optional($this->created_at)?->toIso8601String(),
        ];
    }

    private function isMerchantLockedForDashboard(): bool
    {
        return $this->merchant_locked === 'true' || $this->merchant_locked === true;
    }

    private function effectiveLockedMerchantIdForDashboard(): ?int
    {
        if (! $this->isMerchantLockedForDashboard()) {
            return null;
        }

        $candidate = $this->locked_merchant_id ?? $this->merchant_id;

        if ($candidate === null || $candidate === '') {
            return null;
        }

        return (int) $candidate;
    }

    private function targetScopeForDashboard(): string
    {
        if ($this->outlet_id !== null) {
            return 'outlet';
        }

        return $this->isMerchantLockedForDashboard()
            ? 'merchant'
            : 'category';
    }

    private function displayMerchantForDashboard(): ?Merchant
    {
        if ($this->isMerchantLockedForDashboard()) {
            $expectedId = $this->effectiveLockedMerchantIdForDashboard();

            if ($expectedId === null) {
                return null;
            }

            if ($this->relationLoaded('lockedMerchant')
                && $this->lockedMerchant !== null
                && (int) $this->lockedMerchant->id === $expectedId) {
                return $this->lockedMerchant;
            }

            if ($this->relationLoaded('merchant')
                && $this->merchant !== null
                && (int) $this->merchant->id === $expectedId) {
                return $this->merchant;
            }

            return Merchant::find($expectedId);
        }

        if ($this->relationLoaded('outlet')
            && $this->outlet !== null
            && $this->outlet->relationLoaded('merchant')) {
            return $this->outlet->merchant;
        }

        if ($this->relationLoaded('latestRedemption')
            && $this->latestRedemption !== null
            && $this->latestRedemption->relationLoaded('merchant')) {
            return $this->latestRedemption->merchant;
        }

        return null;
    }

    private function displayedPersonalMessageForDashboard(): ?string
    {
        return $this->resource->displayedPersonalMessage();
    }

    private function displayedRedeemableAtForDashboard(): string
    {
        $merchant = $this->isMerchantLockedForDashboard()
            ? (string) $this->merchant_name
            : 'Tous les marchands';

        if ($this->outlet_id === null) {
            return $merchant;
        }

        $outletName = '';

        if ($this->relationLoaded('outlet') && $this->outlet !== null) {
            $outletName = trim((string) $this->outlet->name);
        }

        if ($outletName === '') {
            return $merchant;
        }

        return $merchant . ' · ' . $outletName;
    }
}
