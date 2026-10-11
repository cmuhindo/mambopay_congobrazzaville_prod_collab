<?php

namespace App\Support;

class MsisdnMask
{
    public static function suffix(?string $msisdn): string
    {
        $digits = preg_replace('/\D/', '', (string) $msisdn) ?: '';

        if ($digits === '') {
            return 'none';
        }

        return substr($digits, -4);
    }

    public static function mask(?string $msisdn): string
    {
        $digits = preg_replace('/\D/', '', (string) $msisdn) ?: '';

        if ($digits === '') {
            return 'none';
        }

        if (strlen($digits) <= 4) {
            return str_repeat('*', strlen($digits));
        }

        return str_repeat('*', strlen($digits) - 4).substr($digits, -4);
    }
}
