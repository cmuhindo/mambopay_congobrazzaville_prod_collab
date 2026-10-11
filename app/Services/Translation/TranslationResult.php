<?php

namespace App\Services\Translation;

final class TranslationResult
{
    public function __construct(
        public readonly string $text,
        public readonly ?string $detectedSourceLanguage = null,
    ) {}
}
