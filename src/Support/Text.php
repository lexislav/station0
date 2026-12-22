<?php

declare(strict_types=1);

namespace Station0\Support;

use League\CommonMark\GithubFlavoredMarkdownConverter;

/**
 * Plain text from HTML / Markdown: one line, optionally shortened — meta
 * tags, feed summaries, llms.txt. (Not final: `Station0\Plugin\Seo\Text`,
 * its name up to 0.60, extends it.)
 */
class Text
{
    /**
     * HTML and light Markdown removed, entities decoded, whitespace collapsed;
     * with $max, cut at a word boundary and ended with "…".
     */
    public static function plain(?string $value, ?int $max = null): string
    {
        return self::flatten($value, $max, true);
    }

    /**
     * A Markdown field (FAQ answer) as plain text: rendered through
     * CommonMark, so emphasis spanning line breaks and escapes are handled
     * like on the page, then tags removed as in plain(). Its own converter:
     * the site's one escapes raw HTML, so `a<br>b` would keep a literal
     * "<br>" in the text.
     */
    public static function fromMarkdown(?string $markdown, ?int $max = null): string
    {
        $md = trim((string) $markdown);
        if ($md === '') {
            return '';
        }
        static $converter = null;
        $converter ??= new GithubFlavoredMarkdownConverter(['allow_unsafe_links' => false]);
        return self::flatten($converter->convert($md)->getContent(), $max, false);
    }

    private static function flatten(?string $value, ?int $max, bool $markdown): string
    {
        $s = (string) $value;
        if ($s === '') {
            return '';
        }
        $s = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $s) ?? $s;
        $s = preg_replace('#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', ' ', $s) ?? $s;
        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($markdown) {
            // Markdown: images, links, emphasis, headings, list markers, code.
            $s = preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $s) ?? $s;
            $s = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $s) ?? $s;
            $s = preg_replace('/^[ \t]*(#{1,6}|[-*+]|\d+\.|>)[ \t]+/mu', '', $s) ?? $s;   // line starts only
            $s = preg_replace('/(\*\*|__|\*|_|`)(\S(?:.*?\S)?)\1/u', '$2', $s) ?? $s;
        }
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);

        if ($max !== null && mb_strlen($s) > $max) {
            $cut = mb_substr($s, 0, $max);
            $space = mb_strrpos($cut, ' ');
            if ($space !== false && $space > $max * 0.6) {
                $cut = mb_substr($cut, 0, $space);
            }
            $s = rtrim($cut, " \t,.;:-–—") . '…';
        }
        return $s;
    }

    public static function attr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
