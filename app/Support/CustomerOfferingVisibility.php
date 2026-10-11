<?php

namespace App\Support;

use App\Models\CustomerOffering;
use App\Models\Merchant;
use App\Models\MerchantOutlet;
use Carbon\Carbon;

/**
 * Whether a customer offering may appear on customer GET surfaces.
 *
 * Does not calculate money. Purchaseable rows must still point at the
 * certified catalogue; they never become a second purchase engine.
 */
final class CustomerOfferingVisibility
{
    /**
     * Purchaseable, currently visible offering. Null when the id is missing,
     * hidden, inactive, or informational (event).
     */
    public static function purchaseableForCustomer(int $id): ?CustomerOffering
    {
        if ($id < 1) {
            return null;
        }

        $offering = self::customerQuery()->whereKey($id)->first();
        if ($offering === null || ! $offering->isPurchaseable()) {
            return null;
        }

        if (! self::isVisibleToCustomer($offering)) {
            return null;
        }

        return $offering;
    }

    public static function isVisibleToCustomer(CustomerOffering $offering): bool
    {
        if ((string) $offering->status !== CustomerOffering::STATUS_ACTIVE) {
            return false;
        }

        $now = Carbon::now();
        if ($offering->starts_at !== null && $offering->starts_at->isFuture()) {
            return false;
        }
        if ($offering->ends_at !== null && $offering->ends_at->isPast()) {
            return false;
        }

        if (! $offering->isPurchaseable()) {
            return true;
        }

        $categoryId = (int) ($offering->category_id ?? 0);
        if ($categoryId < 1 || CustomerCatalogueQuery::issuableCategory($categoryId) === null) {
            return false;
        }

        if ($offering->merchant_id !== null) {
            $merchant = Merchant::query()
                ->whereKey((int) $offering->merchant_id)
                ->where('status', 'active')
                ->where('category_id', $categoryId)
                ->first();
            if ($merchant === null) {
                return false;
            }
        }

        if ($offering->outlet_id !== null) {
            $outlet = MerchantOutlet::query()
                ->whereKey((int) $offering->outlet_id)
                ->where('status', MerchantOutlet::STATUS_ACTIVE)
                ->first();
            if ($outlet === null) {
                return false;
            }
            if ($offering->merchant_id !== null && (int) $outlet->merchant_id !== (int) $offering->merchant_id) {
                return false;
            }
        }

        if ($offering->validity_id !== null) {
            $validity = CustomerCatalogueQuery::activeValidities()
                ->whereKey((int) $offering->validity_id)
                ->first();
            if ($validity === null) {
                return false;
            }
        }

        return true;
    }

    public static function customerQuery(?string $kind = null)
    {
        $issuableCategoryIds = CustomerCatalogueQuery::issuableCategories()->select('id');
        $activeMerchantIds = Merchant::query()->where('status', 'active')->select('id');
        $activeOutletIds = MerchantOutlet::query()->where('status', MerchantOutlet::STATUS_ACTIVE)->select('id');

        return CustomerOffering::query()
            ->with(['category', 'merchant', 'outlet', 'validity'])
            ->where('status', CustomerOffering::STATUS_ACTIVE)
            ->where(function ($inner) {
                $inner->whereNull('starts_at')->orWhere('starts_at', '<=', Carbon::now());
            })
            ->where(function ($inner) {
                $inner->whereNull('ends_at')->orWhere('ends_at', '>=', Carbon::now());
            })
            ->where(function ($outer) use ($issuableCategoryIds, $activeMerchantIds, $activeOutletIds) {
                $outer->where('kind', CustomerOfferingKinds::EVENT)
                    ->orWhere(function ($buy) use ($issuableCategoryIds, $activeMerchantIds, $activeOutletIds) {
                        $buy->whereIn('kind', CustomerOfferingKinds::PURCHASEABLE)
                            ->whereIn('category_id', $issuableCategoryIds)
                            ->where(function ($merchant) use ($activeMerchantIds) {
                                $merchant->whereNull('merchant_id')
                                    ->orWhereIn('merchant_id', $activeMerchantIds);
                            })
                            ->where(function ($outlet) use ($activeOutletIds) {
                                $outlet->whereNull('outlet_id')
                                    ->orWhere(function ($owned) use ($activeOutletIds) {
                                        $owned->whereIn('outlet_id', $activeOutletIds)
                                            ->where(function ($match) {
                                                $match->whereNull('merchant_id')
                                                    ->orWhereExists(function ($sub) {
                                                        $sub->selectRaw('1')
                                                            ->from('merchant_branches')
                                                            ->whereColumn('merchant_branches.id', 'customer_offerings.outlet_id')
                                                            ->whereColumn('merchant_branches.merchant_id', 'customer_offerings.merchant_id');
                                                    });
                                            });
                                    });
                            });
                    });
            })
            ->ofKind($kind)
            ->orderBy('display_order')
            ->orderByDesc('id');
    }
}
