<?php

declare(strict_types=1);

namespace Station0\Support;

use Station0\Service\Page;

/**
 * Order of a parent page's children (`ChildOrder:` front matter).
 *
 * - `date-desc` / `date-asc` — by date: PublishedAt, else PublishAt, else
 *   Updated, else the content file's mtime; pages without a date go last.
 * - `title-asc` / `title-desc` — by title (locale-aware with ext-intl).
 * - `custom` — `Sort:` (pages without one last), then title.
 *
 * Ties: title, then slug. Default: `date-desc` for a stream (a page with
 * AllowedChildTemplates), `custom` for every other parent.
 */
final class PageOrder
{
    public const DATE_DESC  = 'date-desc';
    public const DATE_ASC   = 'date-asc';
    public const TITLE_ASC  = 'title-asc';
    public const TITLE_DESC = 'title-desc';
    public const CUSTOM     = 'custom';

    public const MODES = [self::DATE_DESC, self::DATE_ASC, self::TITLE_ASC, self::TITLE_DESC, self::CUSTOM];

    /** A valid mode (case-insensitive, trimmed) or null. */
    public static function normalize(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));
        return in_array($value, self::MODES, true) ? $value : null;
    }

    /** The mode in effect: the stored one when valid, else the default for the parent's kind. */
    public static function effective(mixed $stored, bool $isStream): string
    {
        return self::normalize($stored) ?? self::defaultFor($isStream);
    }

    /** The same order in the other direction (date-desc ⇄ date-asc, title-asc ⇄ title-desc); null for custom. */
    public static function reversed(string $mode): ?string
    {
        return [
            self::DATE_DESC  => self::DATE_ASC,
            self::DATE_ASC   => self::DATE_DESC,
            self::TITLE_ASC  => self::TITLE_DESC,
            self::TITLE_DESC => self::TITLE_ASC,
        ][self::normalize($mode) ?? ''] ?? null;
    }

    public static function defaultFor(bool $isStream): string
    {
        return $isStream ? self::DATE_DESC : self::CUSTOM;
    }

    /**
     * The date a page is ordered by (Unix time), or null when it has none.
     *
     * @param (\Closure(Page): ?int)|null $mtime file mtime fallback
     */
    public static function dateOf(Page $page, ?\Closure $mtime = null): ?int
    {
        foreach ([$page->publishedAt, $page->publishAt, $page->updated] as $value) {
            if ($value !== null && trim($value) !== '') {
                $ts = strtotime($value);
                if ($ts !== false) {
                    return $ts;
                }
            }
        }
        return $mtime !== null ? $mtime($page) : null;
    }

    /**
     * $pages sorted by $mode.
     *
     * @param list<Page>                  $pages
     * @param string                      $locale collation locale ('' = root)
     * @param (\Closure(Page): ?int)|null $mtime
     * @return list<Page>
     */
    public static function sort(array $pages, string $mode, string $locale = '', ?\Closure $mtime = null): array
    {
        $mode     = self::normalize($mode) ?? self::CUSTOM;
        $collator = self::collator($locale);
        $title    = $collator !== null
            ? fn (Page $a, Page $b): int => (int) $collator->compare($a->title, $b->title)
            : fn (Page $a, Page $b): int => strcmp(mb_strtolower($a->title), mb_strtolower($b->title));
        $tie = fn (Page $a, Page $b): int => $title($a, $b) ?: strcmp($a->slug, $b->slug);

        if ($mode === self::DATE_DESC || $mode === self::DATE_ASC) {
            $dates = [];
            foreach ($pages as $p) {
                $dates[spl_object_id($p)] = self::dateOf($p, $mtime);
            }
            $sign = $mode === self::DATE_DESC ? -1 : 1;
            usort($pages, function (Page $a, Page $b) use ($dates, $sign, $tie): int {
                $da = $dates[spl_object_id($a)];
                $db = $dates[spl_object_id($b)];
                if ($da !== $db) {
                    if ($da === null || $db === null) {
                        return $da === null ? 1 : -1;   // undated last
                    }
                    return $sign * ($da <=> $db);
                }
                return $tie($a, $b);
            });
            return $pages;
        }

        if ($mode === self::TITLE_ASC || $mode === self::TITLE_DESC) {
            $sign = $mode === self::TITLE_DESC ? -1 : 1;
            usort($pages, fn (Page $a, Page $b): int => ($sign * $title($a, $b)) ?: strcmp($a->slug, $b->slug));
            return $pages;
        }

        usort($pages, function (Page $a, Page $b) use ($tie): int {
            $sa = $a->sort ?? PHP_INT_MAX;
            $sb = $b->sort ?? PHP_INT_MAX;
            return $sa !== $sb ? $sa <=> $sb : $tie($a, $b);
        });
        return $pages;
    }

    /** @var array<string, \Collator|false> */
    private static array $collators = [];

    private static function collator(string $locale): ?\Collator
    {
        if (!class_exists(\Collator::class)) {
            return null;
        }
        $locale = $locale !== '' ? $locale : 'root';
        if (!array_key_exists($locale, self::$collators)) {
            $c = \Collator::create($locale);
            self::$collators[$locale] = $c instanceof \Collator ? $c : false;
        }
        return self::$collators[$locale] ?: null;
    }
}
