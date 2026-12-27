<?php

declare(strict_types=1);

namespace Station0\Support;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use Symfony\Component\Yaml\Yaml;

/**
 * Text-level comparison of two values: word diff, list diff, "is this the
 * same Markdown?", a stored value as text. Which fields, blocks and rows are
 * compared, and what they are called, is Service\EntryDiff.
 */
final class ContentDiff
{
    /** Above this many token pairs the word diff gives up and shows old / new whole. */
    private const MAX_CELLS = 250_000;

    /**
     * True when two Markdown texts render to the same HTML: the editor rewrites
     * Markdown it did not change (`-` ⇒ `*`, table rules). Whitespace is
     * ignored except in code, where it shows.
     */
    public static function sameMarkdown(string $a, string $b): bool
    {
        static $converter = null;
        $converter ??= new GithubFlavoredMarkdownConverter(['html_input' => 'allow', 'allow_unsafe_links' => true]);
        $html = static function (string $md) use ($converter): string {
            $out = (string) $converter->convert($md);
            return str_contains($out, '<pre') ? $out : trim((string) preg_replace(['/>\s+</', '/\s+/'], ['><', ' '], $out));
        };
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
        if (is_scalar($value) || $value instanceof \Stringable) {
            return trim(str_replace("\r\n", "\n", (string) $value));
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
            $html .= self::mark('del', implode('', $xs)) . self::mark('ins', implode('', $ys));
        } else {
            $html .= self::lcs($xs, $ys);
        }
        return $html . self::esc(implode('', array_slice($x, $n - $tail)));
    }

    /**
     * Two lists of names (tags, options): "~~News~~, Coffee, __Recipes__".
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    public static function items(array $a, array $b): string
    {
        return implode(', ', array_map(
            static fn (array $op): string => $op[0] === '' ? self::esc($op[1]) : self::mark($op[0], $op[1]),
            count($a) * count($b) > self::MAX_CELLS
                ? [...array_map(static fn (string $v): array => ['del', $v], $a), ...array_map(static fn (string $v): array => ['ins', $v], $b)]
                : self::steps($a, $b),
        ));
    }

    /** @param list<string> $x @param list<string> $y */
    private static function lcs(array $x, array $y): string
    {
        $html = '';
        $run  = ['del' => '', 'ins' => ''];
        foreach ([...self::steps($x, $y), ['', '']] as [$tag, $text]) {
            if ($tag !== '') {
                $run[$tag] .= $text;
                continue;
            }
            $html .= self::mark('del', $run['del']) . self::mark('ins', $run['ins']) . self::esc($text);
            $run   = ['del' => '', 'ins' => ''];
        }
        return $html;
    }

    /**
     * Shortest way from $x to $y (longest common subsequence).
     *
     * @param list<string> $x
     * @param list<string> $y
     * @return list<array{0: string, 1: string}> ['' | 'del' | 'ins', entry]
     */
    private static function steps(array $x, array $y): array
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
        $out = [];
        $i = $j = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $x[$i] === $y[$j]) {
                $out[] = ['', $x[$i++]];
                $j++;
            } elseif ($j < $m && ($i >= $n || $len[$i][$j + 1] >= $len[$i + 1][$j])) {
                $out[] = ['ins', $y[$j++]];
            } else {
                $out[] = ['del', $x[$i++]];
            }
        }
        return $out;
    }

    /** @return list<string> words and the whitespace between them */
    private static function tokens(string $s): array
    {
        if ($s === '') {
            return [];
        }
        return preg_split('/(\s+)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$s];
    }

    /** $text escaped in `<$tag>`, '' when empty. */
    public static function mark(string $tag, string $text): string
    {
        return $text === '' ? '' : '<' . $tag . '>' . self::esc($text) . '</' . $tag . '>';
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
