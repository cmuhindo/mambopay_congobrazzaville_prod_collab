<?php

namespace App\Support;

use App\Models\Merchant;

/**
 * Interprets the client merchant token used at issuance.
 *
 * Token namespace (H-3). Merchant primary keys are positive integers and can
 * never carry a leading zero, so a leading zero is the one digit-space the
 * merchant namespace cannot occupy. Category-wide selections therefore use:
 *
 *     "0{category_id}9"    019 -> category 1, 099 -> category 9, 0129 -> category 12
 *
 * Anything else that is pure digits is a merchant primary key. That restores
 * merchants 19, 29, ... 99, which the previous two-digit "{category_id}9"
 * encoding silently converted into category-wide vouchers.
 *
 * The legacy two-digit form is no longer read unless USSD_LEGACY_CATEGORY_TOKENS
 * is switched on for a deliberate transition window. Reading it made authority
 * depend on mutable state: "19" meant merchant 19 while that row existed and
 * category 1 once it was deleted, so removing a merchant silently widened a
 * merchant-specific token into a category-wide one. With the switch off, "19"
 * is always merchant 19 — and an absent merchant 19 is rejected downstream
 * rather than reinterpreted. No producer emits the legacy form any more
 * (categoryWideTokenFor is canonical-only), so nothing generates it in the
 * first place; the switch exists only in case MTN reports sessions minted
 * before this deployment.
 */
final class VoucherIssuanceTarget
{
    public const CATEGORY_WIDE_MERCHANT_NAME = 'Tous les Marchands';

    /** Canonical category-wide token: leading zero, category id, trailing 9. */
    private const CANONICAL_PATTERN = '/^0([1-9]\d*)9$/';

    /** Deprecated transport form: two digits ending in 9, categories 1-9. */
    private const LEGACY_PATTERN = '/^([1-9])9$/';

    private function __construct(
        public readonly bool $categoryWide,
        public readonly ?int $merchantId,
        public readonly ?int $categoryId,
        public readonly string $merchantLocked,
        public readonly ?int $lockedMerchantId,
    ) {
    }

    public static function fromClientMerchantToken(mixed $token): ?self
    {
        if ($token === null || $token === '') {
            return null;
        }

        $raw = trim((string) $token);

        if (! ctype_digit($raw)) {
            return null;
        }

        $categoryId = self::canonicalCategoryId($raw);
        if ($categoryId !== null) {
            return self::categoryWide($categoryId);
        }

        // A leading zero is reserved for the category namespace. Any other
        // leading-zero token is an unsupported encoding, never a merchant id.
        if ($raw[0] === '0') {
            return null;
        }

        $merchantId = (int) $raw;
        if ($merchantId < 1) {
            return null;
        }

        $legacyCategoryId = self::legacyCategoryId($raw);
        if ($legacyCategoryId !== null
            && self::legacyTokensEnabled()
            && ! Merchant::whereKey($merchantId)->exists()) {
            return self::categoryWide($legacyCategoryId);
        }

        return new self(
            categoryWide: false,
            merchantId: $merchantId,
            categoryId: null,
            merchantLocked: 'true',
            lockedMerchantId: $merchantId,
        );
    }

    /**
     * Emit the canonical category-wide token for a category id.
     */
    public static function categoryWideTokenFor(mixed $categoryId): ?string
    {
        if (! is_int($categoryId) && ! (is_string($categoryId) && ctype_digit(trim($categoryId)))) {
            return null;
        }

        $id = (int) $categoryId;
        if ($id < 1) {
            return null;
        }

        return '0'.$id.'9';
    }

    public static function isCategoryWideToken(mixed $token): bool
    {
        return self::canonicalCategoryId(trim((string) $token)) !== null;
    }

    /**
     * The shape of the deprecated two-digit form. Shape only: whether it is
     * still read is a deployment decision, see legacyTokensEnabled().
     */
    public static function isLegacyCategoryWideToken(mixed $token): bool
    {
        return self::legacyCategoryId(trim((string) $token)) !== null;
    }

    public static function legacyTokensEnabled(): bool
    {
        return filter_var(config('ussd.legacy_category_tokens', false), FILTER_VALIDATE_BOOLEAN);
    }

    private static function canonicalCategoryId(string $raw): ?int
    {
        if (preg_match(self::CANONICAL_PATTERN, $raw, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    private static function legacyCategoryId(string $raw): ?int
    {
        if (preg_match(self::LEGACY_PATTERN, $raw, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    private static function categoryWide(int $categoryId): self
    {
        return new self(
            categoryWide: true,
            merchantId: null,
            categoryId: $categoryId,
            merchantLocked: 'false',
            lockedMerchantId: null,
        );
    }
}
