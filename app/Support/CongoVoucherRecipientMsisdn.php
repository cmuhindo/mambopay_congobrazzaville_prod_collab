<?php

namespace App\Support;

final class CongoVoucherRecipientMsisdn
{
    /**
     * Validate Congo voucher recipients.
     *
     * Accepts local 04, 05 and 06 numbers, with or without
     * the +242 country prefix.
     *
     * This helper is for voucher recipients only.
     * It must not be used for payer or collection validation.
     */
    public static function isValid(?string $msisdn): bool
    {
        return self::canonical($msisdn) !== null;
    }

    /**
     * Return the canonical +242-prefixed recipient number.
     */
    public static function canonical(?string $msisdn): ?string
    {
        if ($msisdn === null || trim($msisdn) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', trim($msisdn));

        if ($digits === null) {
            return null;
        }

        if (str_starts_with($digits, '242')) {
            $digits = substr($digits, 3);
        }

        if (!preg_match('/^0[456]\d{7}$/', $digits)) {
            return null;
        }

        return '+242' . $digits;
    }
}
