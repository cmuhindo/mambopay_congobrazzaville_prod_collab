<?php

namespace App\Support;

use App\Models\Merchant;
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
            ->whereExists(static function ($query): void {
                $query->selectRaw('1')
                    ->from('vouchers')
                    ->whereColumn('vouchers.category_id', 'voucher_categories.id')
                    ->where('vouchers.status', 'active');
            });
    }

    public static function issuableCategory(int $id): ?VoucherCategory
    {
        return self::issuableCategories()->whereKey($id)->first();
    }

    /**
     * Merchants a customer may pick for a category in browse or bulk coverage.
     *
     * Authoritative purchase/bulk path: merchants.category_id equals the
     * selected voucher category. merchant_voucher_categories is redemption
     * and USSD membership only and must not expand this list.
     *
     * Catalogue visibility (not a purchase gate): only active merchants.
     */
    public static function purchaseBrowseMerchants(int $categoryId): Builder
    {
        return Merchant::query()
            ->where('merchants.category_id', $categoryId)
            ->where('merchants.status', 'active');
    }

    /**
     * Active merchants a corporate bulk order may name when no category
     * filter is supplied. Option A specific-merchant selection uses
     * purchaseBrowseMerchants() for the selected category instead.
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
