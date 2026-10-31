<?php

namespace App\Support;

use App\Models\Merchant;
use Illuminate\Support\Facades\Schema;

/**
 * Merchant eligibility for bulk voucher rows only.
 *
 * Individual purchase browse stays on merchants.category_id. Bulk workbook
 * generation, upload validation, and fulfilment all use this rule.
 *
 * When merchant_voucher_categories exists, membership is Merchant::hasVoucherCategory:
 * the merchant's own category_id, or an additional pivot row whose voucher_id
 * is that category. A pivot-only merchant is eligible. A primary-category
 * merchant stays eligible when no pivot row was written. Without that table,
 * only merchants.category_id matches. An inactive merchant is never eligible.
 */
final class BulkMerchantEligibility
{
    public static function serves(Merchant $merchant, int $categoryId): bool
    {
        if ($categoryId < 1) {
            return false;
        }

        if (Schema::hasTable('merchant_voucher_categories')) {
            $primaryMatch = (int) ($merchant->category_id ?? 0) === $categoryId;

            $pivotMatch = \Illuminate\Support\Facades\DB::table('merchant_voucher_categories')
                ->where('merchant_id', $merchant->getKey())
                ->where('voucher_id', $categoryId)
                ->exists();

            return $primaryMatch || $pivotMatch;
        }

        return $merchant->category_id !== null
            && (int) $merchant->category_id === $categoryId;
    }

    public static function findActive(int $merchantId): ?Merchant
    {
        if ($merchantId < 1) {
            return null;
        }

        $merchant = Merchant::query()->whereKey($merchantId)->first();
        if (! $merchant instanceof Merchant || $merchant->status !== 'active') {
            return null;
        }

        return $merchant;
    }

    public static function eligible(int $merchantId, int $categoryId): ?Merchant
    {
        $merchant = self::findActive($merchantId);
        if ($merchant === null || ! self::serves($merchant, $categoryId)) {
            return null;
        }

        return $merchant;
    }

    /**
     * Resolve a workbook code. id:{primary key} is the alias shown when
     * merchants.merchant_code is empty. It is never written back.
     */
    public static function resolveCode(string $code): ?Merchant
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        if (preg_match('/^id:(\d+)$/', $code, $matches) === 1) {
            return Merchant::query()->whereKey((int) $matches[1])->first();
        }

        if (! Schema::hasColumn('merchants', 'merchant_code')) {
            return null;
        }

        return Merchant::query()->where('merchant_code', $code)->first();
    }
}
