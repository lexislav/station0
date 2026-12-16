<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

/**
 * Probable bots among counted views (docs/analytics.md, "Probable bots"):
 * crawlers that send a real browser's user agent pass every server-side
 * check, but they walk a site in one long visit at a steady pace — people
 * read, go back, pause. A visit is flagged, never dropped: its hits get
 * `bot = 1` and the reports leave them out unless asked (`?views=all`).
 *
 * - **Regular:** at least REGULAR_MIN views, the gaps between them nearly
 *   even (coefficient of variation ≤ MAX_CV) and short (median ≤
 *   REGULAR_MEDIAN seconds).
 * - **Fast and long:** at least FAST_MIN views with a median gap ≤
 *   FAST_MEDIAN seconds, however irregular.
 */
final class Bots
{
    public const REGULAR_MIN = 20;
    public const MAX_CV = 0.6;
    public const REGULAR_MEDIAN = 60;
    public const FAST_MIN = 100;
    public const FAST_MEDIAN = 20;

    /** @param list<int> $timestamps the visit's hits (unix time), any order */
    public static function isSuspect(array $timestamps): bool
    {
        $n = count($timestamps);
        if ($n < self::REGULAR_MIN) {
            return false;
        }
        sort($timestamps);
        $gaps = [];
        for ($i = 1; $i < $n; $i++) {
            $gaps[] = $timestamps[$i] - $timestamps[$i - 1];
        }
        $median = self::median($gaps);
        if ($n >= self::FAST_MIN && $median <= self::FAST_MEDIAN) {
            return true;
        }
        if ($median > self::REGULAR_MEDIAN) {
            return false;
        }
        $mean = array_sum($gaps) / count($gaps);
        if ($mean <= 0) {
            return true;   // all at once: nobody reads 20 pages in one second
        }
        $var = 0.0;
        foreach ($gaps as $g) {
            $var += ($g - $mean) ** 2;
        }
        $cv = sqrt($var / count($gaps)) / $mean;
        return $cv <= self::MAX_CV;
    }

    /** @param list<int|float> $values */
    private static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);
        return $n % 2 ? (float) $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }
}
