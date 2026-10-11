<?php

namespace App\Services;

use App\Contracts\VoucherMessageTranslator;
use App\Jobs\TranslateVoucherPersonalMessage;
use App\Models\CustomerVoucher;
use App\Models\VoucherMessageTranslation;
use App\Services\Translation\TranslationResult;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Stores translations of customer-entered eVoucher notes.
 *
 * The original CustomerVoucher.personal_message is never rewritten.
 * Translation is auxiliary: failures must not affect purchase or redemption.
 */
class VoucherMessageTranslationService
{
    public const LOCALES = ['en', 'fr'];

    public function __construct(private readonly VoucherMessageTranslator $translator) {}

    public function scheduleFor(CustomerVoucher $voucher): void
    {
        if (! $this->translationsTableExists()) {
            return;
        }

        if ($voucher->displayedPersonalMessage() === null) {
            return;
        }

        if ($voucher->parent_voucher_id && $this->copyFromParent($voucher) > 0) {
            return;
        }

        TranslateVoucherPersonalMessage::dispatch($voucher->id)->afterCommit();
    }

    public function invalidateAndReschedule(CustomerVoucher $voucher): void
    {
        if (! $this->translationsTableExists()) {
            return;
        }

        VoucherMessageTranslation::query()
            ->where('customer_voucher_id', $voucher->id)
            ->delete();

        $this->scheduleFor($voucher);
    }

    public function copyFromParent(CustomerVoucher $child): int
    {
        if (! $this->translationsTableExists() || $child->parent_voucher_id === null) {
            return 0;
        }

        $copied = 0;

        $rows = VoucherMessageTranslation::query()
            ->where('customer_voucher_id', $child->parent_voucher_id)
            ->get();

        foreach ($rows as $row) {
            $locale = $this->supportedLocale((string) $row->locale);
            $text = trim((string) $row->translated_message);
            if ($locale === null || $text === '') {
                continue;
            }

            $this->store($child->id, $locale, $text, $row->source_language);
            $copied++;
        }

        return $copied;
    }

    public function translateAndStore(CustomerVoucher $voucher): void
    {
        if (! $this->translationsTableExists()) {
            return;
        }

        $original = $voucher->displayedPersonalMessage();
        if ($original === null) {
            return;
        }

        $existing = VoucherMessageTranslation::query()
            ->where('customer_voucher_id', $voucher->id)
            ->get()
            ->keyBy(fn (VoucherMessageTranslation $row) => strtolower((string) $row->locale));

        $source = $this->detectSource($original, $existing);

        foreach (self::LOCALES as $locale) {
            $current = $existing->get($locale);
            if ($current !== null && trim((string) $current->translated_message) !== '') {
                continue;
            }

            if ($source === $locale) {
                $this->store($voucher->id, $locale, $original, $source);
                continue;
            }

            try {
                $result = $this->translator->translate($original, $locale, $source);
            } catch (\Throwable $e) {
                Log::warning('voucher_message_translation.translate_failed', [
                    'customer_voucher_id' => $voucher->id,
                    'locale' => $locale,
                ]);

                throw $e;
            }

            if (! $result instanceof TranslationResult) {
                continue;
            }

            $translated = trim($result->text);
            if ($translated === '') {
                continue;
            }

            $detected = $this->languageTag($result->detectedSourceLanguage ?? $source);
            $this->store($voucher->id, $locale, $translated, $this->supportedLocale($detected) ?? $detected);
        }
    }

    /**
     * Customer-safe locale → text map. No provider metadata.
     *
     * @return array<string, string>
     */
    public function payloadFor(CustomerVoucher $voucher): array
    {
        if (! $this->translationsTableExists()) {
            return [];
        }

        $rows = $voucher->relationLoaded('messageTranslations')
            ? $voucher->messageTranslations
            : $voucher->messageTranslations()->get();

        $payload = [];

        foreach ($rows as $row) {
            $locale = $this->supportedLocale((string) $row->locale);
            $text = trim((string) $row->translated_message);
            if ($locale === null || $text === '') {
                continue;
            }

            $payload[$locale] = $text;
        }

        return $payload;
    }

    private function detectSource(string $original, $existing): ?string
    {
        foreach ($existing as $row) {
            $stored = $this->languageTag($row->source_language);
            if ($stored !== null) {
                return $this->supportedLocale($stored) ?? $stored;
            }
        }

        try {
            $detected = $this->languageTag($this->translator->detectLanguage($original));

            return $this->supportedLocale($detected) ?? $detected;
        } catch (\Throwable) {
            return null;
        }
    }

    private function store(int $voucherId, string $locale, string $text, ?string $sourceLanguage): void
    {
        VoucherMessageTranslation::query()->updateOrCreate(
            [
                'customer_voucher_id' => $voucherId,
                'locale' => $locale,
            ],
            [
                'translated_message' => $text,
                'source_language' => $this->languageTag($sourceLanguage),
            ]
        );
    }

    public function supportedLocale(?string $locale): ?string
    {
        $code = strtolower(trim((string) $locale));
        if (str_starts_with($code, 'fr')) {
            return 'fr';
        }
        if (str_starts_with($code, 'en')) {
            return 'en';
        }

        return null;
    }

    public function languageTag(?string $locale): ?string
    {
        $code = strtolower(trim((string) $locale));

        return $code === '' ? null : $code;
    }

    public function translationsTableExists(): bool
    {
        return Schema::hasTable('voucher_message_translations');
    }
}
