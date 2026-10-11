<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Customer Home hero carousel timing. One platform setting, not per-slide.
 *
 * Stored in the existing `settings` table so no extra schema is required.
 */
final class HeroSliderSettings
{
    public const AUTOPLAY = 'hero_slider_autoplay';

    public const DELAY_SECONDS = 'hero_slider_delay_seconds';

    public const DEFAULT_DELAY = 5;

    public const MIN_DELAY = 2;

    public const MAX_DELAY = 60;

    /**
     * @return array{autoplay: bool, delay_seconds: int}
     */
    public static function defaults(): array
    {
        return [
            'autoplay' => true,
            'delay_seconds' => self::DEFAULT_DELAY,
        ];
    }

    /**
     * @return array{autoplay: bool, delay_seconds: int}
     */
    public static function read(): array
    {
        $autoplayRaw = strtolower(trim((string) get_option(self::AUTOPLAY, '1')));
        $delayRaw = get_option(self::DELAY_SECONDS, (string) self::DEFAULT_DELAY);
        $delay = is_numeric($delayRaw) ? (int) $delayRaw : self::DEFAULT_DELAY;

        return [
            'autoplay' => ! in_array($autoplayRaw, ['0', 'false', 'off', 'no'], true),
            'delay_seconds' => self::clamp($delay),
        ];
    }

    /**
     * @return array{autoplay: bool, delay_seconds: int}
     */
    public static function write(bool $autoplay, int $delaySeconds): array
    {
        $delay = self::clamp($delaySeconds);
        $autoplayStored = $autoplay ? '1' : '0';
        $delayStored = (string) $delay;

        update_option(self::AUTOPLAY, $autoplayStored);
        update_option(self::DELAY_SECONDS, $delayStored);
        Cache::put(self::AUTOPLAY, $autoplayStored);
        Cache::put(self::DELAY_SECONDS, $delayStored);

        return [
            'autoplay' => $autoplay,
            'delay_seconds' => $delay,
        ];
    }

    public static function clamp(int $seconds): int
    {
        return max(self::MIN_DELAY, min(self::MAX_DELAY, $seconds));
    }
}
