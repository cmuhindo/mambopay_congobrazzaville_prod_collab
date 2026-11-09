<?php

namespace App\Services\WebCustomerAuth;

/**
 * MSISDN normalisation owned by Stage 34.
 *
 * Self-contained so it does not depend on Development-only helpers when the
 * feature is promoted. Legacy rows may be stored as +2420XXXXXXXX,
 * 2420XXXXXXXX or 0XXXXXXXX; all of those are one identity.
 */
final class WebCustomerMsisdn
{
    private const CONGO_CODE = '242';

    private const CONGO_NATIONAL = '/^0[456]\d{7}$/';

    public static function canonical(?string $input): ?string
    {
        $raw = trim((string) $input);
        if ($raw === '' || ! preg_match('/^\+?[\d\s().-]+$/', $raw)) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $raw) ?? '';

        if (preg_match(self::CONGO_NATIONAL, $digits)) {
            return '+'.self::CONGO_CODE.$digits;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, self::CONGO_CODE)
            && preg_match(self::CONGO_NATIONAL, substr($digits, 3))) {
            return '+'.$digits;
        }

        if (str_starts_with($raw, '+') && ! str_starts_with($digits, self::CONGO_CODE)
            && preg_match('/^[1-9]\d{7,14}$/', $digits)) {
            return '+'.$digits;
        }

        return null;
    }

    /**
     * Every stored representation that denotes the same canonical number.
     *
     * @return list<string>
     */
    public static function variants(string $canonical): array
    {
        $digits = ltrim($canonical, '+');
        $values = [$canonical, $digits];

        if (str_starts_with($digits, self::CONGO_CODE)) {
            $values[] = substr($digits, 3);
        }

        return array_values(array_unique($values));
    }

    public static function forStorage(string $canonical): string
    {
        $digits = ltrim($canonical, '+');

        return match (config('web_customer_auth.msisdn_storage', 'e164')) {
            'digits' => $digits,
            'national' => str_starts_with($digits, self::CONGO_CODE) ? substr($digits, 3) : $digits,
            default => $canonical,
        };
    }

    /**
     * Throttle key that never contains anything beyond the dialled number.
     */
    public static function throttleKey(?string $input): string
    {
        return self::canonical($input) ?? (preg_replace('/\D/', '', (string) $input) ?: 'none');
    }
}
