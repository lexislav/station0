<?php

declare(strict_types=1);

namespace Station0\Support;

use League\CommonMark\GithubFlavoredMarkdownConverter;

/**
 * "Did this save change anything?" for the content history: compares what
 * two states of an entry say, not their bytes. The admin form rewrites a
 * file it did not change (a new `Updated:`, its own key order, empty values
 * for untouched inputs, a Markdown body as one text block); none of that is
 * a new version.
 *
 * Treated as the same: another order of keys, `3` / `"3"`, a missing key and
 * an empty value (`''`, `[]`, `false`), line endings and trailing whitespace,
 * a Markdown body and the single text block it is shown as, and text blocks
 * whose Markdown renders to exactly the same HTML.
 */
final class TextState
{
    /**
     * @param array<string, mixed> $metaA front matter, lower-cased keys
     * @param array<string, mixed> $metaB
     * @param list<string> $ignore keys that are not the entry's text (status, dates, structure)
     */
    public static function same(array $metaA, string $bodyA, array $metaB, string $bodyB, array $ignore = []): bool
    {
        $drop = array_flip($ignore);
        return self::value(array_diff_key($metaA, $drop)) === self::value(array_diff_key($metaB, $drop))
            && self::sameBlocks(self::blocks($bodyA), self::blocks($bodyB));
    }

    /** @return list<mixed> the blocks a body is shown as; an empty body = none */
    private static function blocks(string $body): array
    {
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($body === '') {
            return [];
        }
        $blocks = BodyBlocks::parse($body) ?? [['type' => 'text', 'body' => $body]];
        // What the form writes for a page without content.
        $only = count($blocks) === 1 && is_array($blocks[0]) ? $blocks[0] : null;
        return $only !== null && BodyBlocks::typeOf($only) === 'text' && self::value(array_diff_key($only, ['type' => 1])) === null
            ? [] : $blocks;
    }

    /**
     * @param list<mixed> $a
     * @param list<mixed> $b
     */
    private static function sameBlocks(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $i => $x) {
            $y = $b[$i];
            if (!is_array($x) || !is_array($y)) {
                if (self::value($x) !== self::value($y)) {
                    return false;
                }
                continue;
            }
            $x['type'] = BodyBlocks::typeOf($x);
            $y['type'] = BodyBlocks::typeOf($y);
            if (self::value($x) === self::value($y)) {
                continue;
            }
            if ($x['type'] !== $y['type']) {
                return false;
            }
            if ($x['type'] === 'text' && is_scalar($x['body'] ?? '') && is_scalar($y['body'] ?? '')) {
                $same = self::sameMarkdown((string) ($x['body'] ?? ''), (string) ($y['body'] ?? ''));
                unset($x['body'], $y['body']);
            } elseif (BodyBlocks::isContainer($x)) {
                [$cx, $cy] = [BodyBlocks::nested($x), BodyBlocks::nested($y)];
                $same = count($cx) === count($cy);
                foreach ($cx as $c => $list) {
                    $same = $same && self::sameBlocks($list, $cy[$c]);
                }
                unset($x['columns'], $y['columns']);
            } else {
                return false;
            }
            if (!$same || self::value($x) !== self::value($y)) {
                return false;
            }
        }
        return true;
    }

    /** Both render to the same HTML, to the character. */
    private static function sameMarkdown(string $a, string $b): bool
    {
        static $converter = null;
        $converter ??= new GithubFlavoredMarkdownConverter(['html_input' => 'allow', 'allow_unsafe_links' => true]);
        try {
            return (string) $converter->convert($a) === (string) $converter->convert($b);
        } catch (\Throwable) {
            return false;
        }
    }

    /** A stored value in one spelling; null = empty. */
    private static function value(mixed $v): mixed
    {
        if (is_array($v)) {
            $list = array_is_list($v);
            $out  = [];
            foreach ($v as $k => $x) {
                $n = self::value($x);
                // An empty row still is a row; an empty key is no key.
                if ($n !== null || $list) {
                    $out[$k] = $n;
                }
            }
            if (!$list) {
                ksort($out, SORT_STRING);
            }
            return $out === [] ? null : $out;
        }
        if ($v === null || is_bool($v)) {
            return $v ? 'true' : null;
        }
        if (!is_scalar($v)) {
            return serialize($v);
        }
        $s = rtrim(str_replace("\r\n", "\n", (string) $v));
        $s = str_contains($s, "\n") ? $s : ltrim($s);
        return $s === '' || $s === 'false' ? null : $s;
    }
}
