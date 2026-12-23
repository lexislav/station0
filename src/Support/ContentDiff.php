<?php

declare(strict_types=1);

namespace Station0\Support;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use Symfony\Component\Yaml\Yaml;

/**
 * Field-by-field comparison of two versions of a page / collection item
 * (0.57: a pending revision against the live entry; 0.61: content history and
 * the edit-conflict notice).
 *
 * The caller flattens each version into rows `key => [label, value]`
 * (title, fields, blocks — whatever it edits); rows() keeps the keys whose
 * text differs, in the order of $after then $before, with a word diff.
 * A row flagged `[label, value, 'markdown']` (text blocks, markdown fields,
 * item bodies) counts as unchanged when both versions render the same:
 * the editor rewrites Markdown it did not change (`-` ⇒ `*`, table rules),
 * which is no change for the reviewer.
 */
final class ContentDiff
{
    /** Above this many token pairs the word diff gives up and shows old / new whole. */
    private const MAX_CELLS = 250_000;

    /**
     * @param array<string, array{0: string, 1: mixed, 2?: string}> $before key ⇒ [label, value, kind?]
     * @param array<string, array{0: string, 1: mixed, 2?: string}> $after
     * @return list<array{key: string, label: string, before: string, after: string, html: string, kind: string}>
     *         kind = changed | added | removed
     */
    public static function rows(array $before, array $after): array
    {
        $out = [];
        foreach (array_keys($after + $before) as $key) {
            $a = self::text($before[$key][1] ?? null);
            $b = self::text($after[$key][1] ?? null);
            if ($a === $b) {
                continue;
            }
            if (($after[$key][2] ?? $before[$key][2] ?? null) === 'markdown'
                && $a !== '' && $b !== '' && self::sameMarkdown($a, $b)) {
                continue;
            }
            $out[] = [
                'key'    => (string) $key,
                'label'  => (string) ($after[$key][0] ?? $before[$key][0] ?? $key),
                'before' => $a,
                'after'  => $b,
                'html'   => self::words($a, $b),
                'kind'   => $a === '' ? 'added' : ($b === '' ? 'removed' : 'changed'),
            ];
        }
        return $out;
    }

    /**
     * A block's values without the ones that say nothing ('' / null / [] /
     * false, a trailing line break): the form writes every field of a block
     * out, a hand-written block has only what it needs.
     */
    public static function filled(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $value = match (true) {
                is_array($value)  => self::filled($value),
                is_string($value) => rtrim($value),
                default           => $value,
            };
            // A row of a list keeps its place, empty or not.
            if (is_int($key) || !in_array($value, ['', null, [], false], true)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /** True when two Markdown texts render to the same HTML (whitespace between tags ignored). */
    public static function sameMarkdown(string $a, string $b): bool
    {
        static $converter = null;
        $converter ??= new GithubFlavoredMarkdownConverter(['html_input' => 'allow', 'allow_unsafe_links' => true]);
        $html = static fn (string $md): string => trim((string) preg_replace(
            ['/>\s+</', '/\s+/'],
            ['><', ' '],
            (string) $converter->convert($md),
        ));
        try {
            return $html($a) === $html($b);
        } catch (\Throwable) {
            return false;
        }
    }

    /** A stored value as plain text: scalars as they are, lists joined, structures as YAML. */
    public static function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }
        if ($value instanceof \Stringable) {
            return trim((string) $value);
        }
        if (is_array($value)) {
            if ($value === []) {
                return '';
            }
            if (array_is_list($value) && array_filter($value, 'is_scalar') === $value) {
                return implode(', ', array_map(static fn ($v): string => trim((string) $v), $value));
            }
            return rtrim(Yaml::dump($value, 4, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
        }
        return '';
    }

    /**
     * $a → $b as escaped HTML: removed words in `<del>`, added in `<ins>`,
     * whitespace kept (show it with `white-space: pre-wrap`).
     */
    public static function words(string $a, string $b): string
    {
        $x = self::tokens($a);
        $y = self::tokens($b);
        $n = count($x);
        $m = count($y);

        // Common head and tail first: a typo fix in a long text stays cheap.
        $head = 0;
        while ($head < $n && $head < $m && $x[$head] === $y[$head]) {
            $head++;
        }
        $tail = 0;
        while ($tail < $n - $head && $tail < $m - $head && $x[$n - 1 - $tail] === $y[$m - 1 - $tail]) {
            $tail++;
        }
        $xs = array_slice($x, $head, $n - $head - $tail);
        $ys = array_slice($y, $head, $m - $head - $tail);

        $html = self::esc(implode('', array_slice($x, 0, $head)));
        if (count($xs) * count($ys) > self::MAX_CELLS) {
            $html .= self::wrap('del', implode('', $xs)) . self::wrap('ins', implode('', $ys));
        } else {
            $html .= self::lcs($xs, $ys);
        }
        return $html . self::esc(implode('', array_slice($x, $n - $tail)));
    }

    /** @param list<string> $x @param list<string> $y */
    private static function lcs(array $x, array $y): string
    {
        $n = count($x);
        $m = count($y);
        // $len[$i][$j] = LCS length of $x[$i..] and $y[$j..]
        $len = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $len[$i][$j] = $x[$i] === $y[$j] ? $len[$i + 1][$j + 1] + 1 : max($len[$i + 1][$j], $len[$i][$j + 1]);
            }
        }
        $html = '';
        $del  = '';
        $ins  = '';
        $flush = static function () use (&$html, &$del, &$ins): void {
            $html .= self::wrap('del', $del) . self::wrap('ins', $ins);
            $del = $ins = '';
        };
        $i = $j = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $x[$i] === $y[$j]) {
                $flush();
                $html .= self::esc($x[$i]);
                $i++;
                $j++;
            } elseif ($j < $m && ($i >= $n || $len[$i][$j + 1] >= $len[$i + 1][$j])) {
                $ins .= $y[$j++];
            } else {
                $del .= $x[$i++];
            }
        }
        $flush();
        return $html;
    }

    /** @return list<string> words and the whitespace between them */
    private static function tokens(string $s): array
    {
        if ($s === '') {
            return [];
        }
        return preg_split('/(\s+)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$s];
    }

    private static function wrap(string $tag, string $text): string
    {
        return $text === '' ? '' : '<' . $tag . '>' . self::esc($text) . '</' . $tag . '>';
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
