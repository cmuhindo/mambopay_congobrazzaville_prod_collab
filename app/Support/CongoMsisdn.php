<?php

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * Canonical MSISDN contract for MamboPay.
 *
 * Congo-Brazzaville (CG, +242) remains the default region for numbers typed
 * without an international prefix. Certified Airtel 05 / MTN 06 ranges keep
 * their existing E.164 form (+2420XXXXXXXX). Every other country is validated
 * through Google's libphonenumber metadata: length and pattern for that
 * territory, then stored as E.164.
 */
final class CongoMsisdn
{
    public const COUNTRY_CODE = '242';

    public const DIAL_CODE = '+242';

    public const DEFAULT_REGION = 'CG';

    public const NATIONAL_DIGITS = 9;

    private const NATIONAL_PATTERN = '/^0[56]\d{7}$/';

    private const INPUT_PATTERN = '/^\+?[\d\s().-]+$/';

    public static function digits(?string $msisdn): string
    {
        return preg_replace('/\D/', '', (string) $msisdn) ?: '';
    }

    public static function canonical(?string $msisdn): string
    {
        if (self::isCertifiedCongoMobile($msisdn)) {
            return self::DIAL_CODE.self::congoNationalDigits($msisdn);
        }

        $parsed = self::parsed($msisdn);
        if ($parsed === null || ! self::isAcceptableParsed($parsed)) {
            return '';
        }

        return self::util()->format($parsed, PhoneNumberFormat::E164);
    }

    public static function nationalDigits(?string $msisdn): string
    {
        if (self::isCertifiedCongoMobile($msisdn)) {
            return self::congoNationalDigits($msisdn);
        }

        $parsed = self::parsed($msisdn);
        if ($parsed === null) {
            $digits = self::digits($msisdn);

            return str_starts_with($digits, self::COUNTRY_CODE)
                ? substr($digits, strlen(self::COUNTRY_CODE))
                : $digits;
        }

        return (string) $parsed->getNationalNumber();
    }

    /**
     * Digits-only international form required by the current MoMo/SMS adapters.
     */
    public static function providerDigits(?string $msisdn): string
    {
        $canonical = self::canonical($msisdn);

        return $canonical === '' ? '' : substr($canonical, 1);
    }

    /**
     * Read-compatible forms for records created before E.164 storage.
     *
     * @return list<string>
     */
    public static function variants(?string $msisdn): array
    {
        $canonical = self::canonical($msisdn);

        if ($canonical === '') {
            return [];
        }

        $values = [
            $canonical,
            substr($canonical, 1),
        ];

        if (self::regionOf($canonical) === self::DEFAULT_REGION) {
            $values[] = self::congoNationalDigits($canonical);
        }

        return array_values(array_unique($values));
    }

    public static function matches(?string $left, ?string $right): bool
    {
        $left = self::canonical($left);
        $right = self::canonical($right);

        return $left !== '' && $left === $right;
    }

    public static function isValid(?string $msisdn): bool
    {
        if (self::isCertifiedCongoMobile($msisdn)) {
            return true;
        }

        $parsed = self::parsed($msisdn);

        return $parsed !== null && self::isAcceptableParsed($parsed);
    }

    /**
     * The currently certified MoMo adapter is MTN Congo (06).
     *
     * This is provider eligibility, not general phone validity. Keeping the
     * distinction explicit allows Airtel 05 identities and contacts without
     * silently routing them through the wrong financial provider.
     */
    public static function isMtnMobile(?string $msisdn): bool
    {
        return self::isCertifiedCongoMobile($msisdn)
            && str_starts_with(self::congoNationalDigits($msisdn), '06');
    }

    private static function isCertifiedCongoMobile(?string $msisdn): bool
    {
        $input = trim((string) $msisdn);

        if ($input === '' || ! preg_match(self::INPUT_PATTERN, $input)) {
            return false;
        }

        $national = self::congoNationalDigits($input);

        return (bool) preg_match(self::NATIONAL_PATTERN, $national);
    }

    private static function congoNationalDigits(?string $msisdn): string
    {
        $digits = self::digits($msisdn);

        if (strlen($digits) === strlen(self::COUNTRY_CODE) + self::NATIONAL_DIGITS
            && str_starts_with($digits, self::COUNTRY_CODE)) {
            return substr($digits, strlen(self::COUNTRY_CODE));
        }

        return $digits;
    }

    private static function parsed(?string $msisdn): ?\libphonenumber\PhoneNumber
    {
        $input = trim((string) $msisdn);

        if ($input === '' || ! preg_match(self::INPUT_PATTERN, $input)) {
            return null;
        }

        try {
            return self::util()->parse($input, self::DEFAULT_REGION);
        } catch (NumberParseException) {
            return null;
        }
    }

    private static function isAcceptableParsed(\libphonenumber\PhoneNumber $parsed): bool
    {
        $util = self::util();
        if (! $util->isValidNumber($parsed)) {
            return false;
        }

        $region = $util->getRegionCodeForNumber($parsed);
        if ($region === self::DEFAULT_REGION) {
            return self::isCertifiedCongoMobile(
                $util->format($parsed, PhoneNumberFormat::E164)
            );
        }

        $type = $util->getNumberType($parsed);

        return in_array($type, [
            PhoneNumberType::MOBILE,
            PhoneNumberType::FIXED_LINE_OR_MOBILE,
        ], true);
    }

    private static function regionOf(string $canonical): ?string
    {
        $parsed = self::parsed($canonical);

        return $parsed === null ? null : self::util()->getRegionCodeForNumber($parsed);
    }

    private static function util(): PhoneNumberUtil
    {
        return PhoneNumberUtil::getInstance();
    }
}
