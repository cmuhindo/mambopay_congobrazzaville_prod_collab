<?php

namespace App\Support;

use InvalidArgumentException;

final class Msisdn
{
    private function __construct()
    {
    }

    public static function normalize(?string $value): string
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            throw new InvalidArgumentException('MSISDN is required.');
        }

        $digits = preg_replace('/[^0-9]/', '', $raw);

        if (!is_string($digits) || $digits === '') {
            throw new InvalidArgumentException('MSISDN must contain digits.');
        }

        // Convert 00242XXXXXXXXX to 242XXXXXXXXX.
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        // Keep numbers already using the Congo-Brazzaville country code.
        if (str_starts_with($digits, '242')) {
            $canonical = $digits;
        } else {
            // Local form, for example 067077777.
            if (strlen($digits) !== 9 || !str_starts_with($digits, '0')) {
                throw new InvalidArgumentException(
                    'Invalid Congo-Brazzaville MSISDN. Expected 242XXXXXXXXX or 0XXXXXXXX.'
                );
            }

            $canonical = '242' . $digits;
        }

        if (!preg_match('/^242[0-9]{9}$/', $canonical)) {
            throw new InvalidArgumentException(
                'Invalid Congo-Brazzaville MSISDN. Expected 242XXXXXXXXX.'
            );
        }

        return $canonical;
    }

    public static function nullable(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return self::normalize($value);
    }
}