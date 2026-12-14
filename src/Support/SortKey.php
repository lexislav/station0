<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Numeric-aware comparison of stored front-matter values, shared by select
 * `sort_by` (FieldOptions) and the content query (ContentQuery): numbers
 * (decimal comma and spaces allowed, "1 318,5") compare as numbers, every
 * other scalar as a lower-cased string (ISO dates sort in time order);
 * empty / missing / non-scalar values have no key.
 */
final class SortKey
{
    private const MEMO_MAX = 20_000;

    /** @var array<string, float|string> of() of strings */
    private static array $keys = [];

    /** The comparable key of $raw: float, lower-cased string, or null (no value). */
    public static function of(mixed $raw): float|string|null
    {
        if (is_bool($raw)) {
            return $raw ? 'true' : 'false';
        }
        if ($raw === null || $raw === '' || !is_scalar($raw)) {
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        // Front-matter values repeat (categories, tags, dates): memoized.
        if (isset(self::$keys[$raw])) {
            return self::$keys[$raw];
        }
        if (count(self::$keys) >= self::MEMO_MAX) {
            self::$keys = [];
        }
        $num = str_replace([' ', "\u{a0}", ','], ['', '', '.'], trim($raw));
        return self::$keys[$raw] = is_numeric($num) ? (float) $num : mb_strtolower(trim($raw));
    }

    /**
     * Compare two keys: two numbers numerically, anything else as strings.
     * Callers handle null (missing values go last).
     */
    public static function compare(float|string $a, float|string $b): int
    {
        if (is_float($a) && is_float($b)) {
            return $a <=> $b;
        }
        return strcmp(is_float($a) ? self::numberText($a) : $a, is_float($b) ? self::numberText($b) : $b);
    }

    private static function numberText(float $n): string
    {
        return $n == (int) $n ? (string) (int) $n : (string) $n;
    }
}
