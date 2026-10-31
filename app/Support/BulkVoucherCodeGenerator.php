<?php

namespace App\Support;

use App\Models\CustomerVoucher;
use RuntimeException;

final class BulkVoucherCodeGenerator
{
    public static function uniqueSixDigit(): string
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $code = str_pad(
                (string) random_int(0, 999999),
                6,
                '0',
                STR_PAD_LEFT
            );

            if (!CustomerVoucher::query()
                ->where('voucher_code', $code)
                ->exists()) {
                return $code;
            }
        }

        throw new RuntimeException(
            'Unable to generate a unique six-digit bulk voucher code.'
        );
    }
}
