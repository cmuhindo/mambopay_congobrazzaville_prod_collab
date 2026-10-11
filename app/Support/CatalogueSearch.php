<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Bounded catalogue search term from the public query string.
 *
 * Empty and oversized values are dropped so list endpoints stay
 * `?page=1&per_page=15` when the caller is not searching.
 */
final class CatalogueSearch
{
    public const MAX_LENGTH = 100;

    public static function term(?Request $request = null, ?string $raw = null): ?string
    {
        $value = $raw;
        if ($value === null && $request !== null) {
            $value = (string) $request->query('search', '');
        }

        $term = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        if ($term === '') {
            return null;
        }

        if (mb_strlen($term) > self::MAX_LENGTH) {
            $term = mb_substr($term, 0, self::MAX_LENGTH);
        }

        return $term;
    }
}
