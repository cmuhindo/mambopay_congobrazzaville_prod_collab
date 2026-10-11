<?php

namespace App\Services\Translation;

use App\Contracts\VoucherMessageTranslator;

/**
 * Default driver. Never calls an external service.
 *
 * Purchase, issuance, and redemption stay available when translation is
 * unconfigured or deliberately disabled.
 */
class NullVoucherMessageTranslator implements VoucherMessageTranslator
{
    public function translate(string $text, string $targetLocale, ?string $sourceLocale = null): ?TranslationResult
    {
        return null;
    }

    public function detectLanguage(string $text): ?string
    {
        return null;
    }
}
