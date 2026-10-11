<?php

namespace App\Contracts;

use App\Services\Translation\TranslationResult;

/**
 * Machine translation of customer-entered eVoucher notes.
 *
 * Implementations may send only the message text and language codes to an
 * external provider. Never send MSISDN, PIN, voucher codes, or payment data.
 */
interface VoucherMessageTranslator
{
    public function translate(string $text, string $targetLocale, ?string $sourceLocale = null): ?TranslationResult;

    public function detectLanguage(string $text): ?string;
}
