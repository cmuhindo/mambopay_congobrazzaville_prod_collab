<?php

namespace App\Support;

use App\Models\Merchant;
use App\Models\Voucher;
use App\Models\VoucherCategory;
use App\Models\voucherValidity;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only browse queries for the customer catalogue.
 *
 * Purchase still uses merchant.category_id (not the pivot) and requires an
 * active catalog Voucher. These queries do not change issuance.
 */
final class CustomerCatalogueQuery
{
    public static function issuableCategories(): Builder
    {
        return VoucherCategory::query()
            ->where('status', 'active')
            ->whereIn('id', Voucher::query()
                ->select('category_id')
                ->where('status', 'active')
                ->whereNotNull('category_id'));
    }

    public static function issuableCategory(int $id): ?VoucherCategory
    {
        return self::issuableCategories()->whereKey($id)->first();
    }

    /**
     * Merchants a customer may pick for a category in browse.
     *
     * Authoritative purchase path: Merchant::find → merchants.category_id.
     * The USSD pivot list is redemption/menu-only and is not used here.
     *
     * Catalogue visibility (not a purchase gate): only active merchants.
     * Issuance itself still does not check Merchant.status.
     */
    public static function purchaseBrowseMerchants(int $categoryId): Builder
    {
        return Merchant::query()
            ->where('category_id', $categoryId)
            ->where('status', 'active');
    }

    /**
     * Active merchants a corporate bulk order may name.
     *
     * This is the existing merchant status rule. It is not filtered by
     * category: one bulk order can contain many category ids, and the
     * purchase browse filter is per category, not per order.
     */
    public static function selectableMerchants(): Builder
    {
        return Merchant::query()->where('status', 'active');
    }

    public static function activeValidities(): Builder
    {
        return voucherValidity::query()->where('status', 'active');
    }
}
