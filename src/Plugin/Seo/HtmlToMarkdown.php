<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

/**
 * Rendered block HTML → Markdown for the Markdown version of a page (blocks
 * without their own `markdown.twig`). Keeps the structure a reader needs —
 * headings, paragraphs, lists, links, images, emphasis, code, simple
 * tables — and drops the rest (scripts, forms, navigation, SVG, iframes).
 * Every `href` / `src` goes through $link (absolute URLs).
 */
final class HtmlToMarkdown
{
    private const DROP = ['script', 'style', 'noscript', 'template', 'svg', 'iframe', 'object', 'embed',
        'form', 'button', 'input', 'select', 'textarea', 'nav', 'canvas', 'video', 'audio', 'head', 'title'];

    private const BLOCK = ['p', 'div', 'section', 'article', 'header', 'footer', 'main', 'aside', 'figure',
        'figcaption', 'address', 'details', 'summary', 'dl', 'dt', 'dd', 'body', 'html'];

    /** @var \Closure(string): string */
    private \Closure $link;

    /** @param \Closure(string): string $link makes a URL absolute */
    private function __construct(\Closure $link)
    {
        $this->link = $link;
    }

    /** @param \Closure(string): string $link */
    public static function convert(string $html, \Closure $link): string
    {
        if (trim(strip_tags($html, '<img>')) === '') {
            return '';
        }
        $doc  = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"?><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return '';
        }
        $md = (new self($link))->children($body);
        return trim(preg_replace("/[ \t]+\n/", "\n", preg_replace("/\n{3,}/", "\n\n", $md) ?? $md) ?? $md);
    }

    private function children(\DOMNode $node, bool $pre = false): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->node($child, $pre);
        }
        return $out;
    }

    private function node(\DOMNode $node, bool $pre = false): string
    {
        if ($node instanceof \DOMText) {
            return $pre ? $node->data : (preg_replace('/\s+/u', ' ', $node->data) ?? $node->data);
        }
        if (!$node instanceof \DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP, true) || $node->getAttribute('hidden') !== ''
            || strtolower($node->getAttribute('aria-hidden')) === 'true') {
            return '';
        }
        switch ($tag) {
            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                $text = $this->line($this->children($node));
                return $text === '' ? '' : "\n\n" . str_repeat('#', (int) $tag[1]) . ' ' . $text . "\n\n";
            case 'br':
                return "\n";
            case 'hr':
                return "\n\n* * *\n\n";
            case 'a':
                $text = $this->line($this->children($node));
                $href = trim($node->getAttribute('href'));
                if ($href === '' || $text === '' || str_starts_with($href, '#') || preg_match('/^javascript:/i', $href)) {
                    return $text;
                }
                return '[' . self::label($text) . '](' . self::target(($this->link)($href)) . ')';
            case 'img':
                $src = trim($node->getAttribute('src'));
                if ($src === '' || str_starts_with($src, 'data:')) {
                    return '';
                }
                return '![' . self::label($this->line($node->getAttribute('alt'))) . '](' . self::target(($this->link)($src)) . ')';
            case 'strong': case 'b':
                return $this->wrap('**', $this->children($node));
            case 'em': case 'i':
                return $this->wrap('*', $this->children($node));
            case 'code':
                $code = trim($node->textContent);
                return $code === '' ? '' : (str_contains($code, '`') ? '`` ' . $code . ' ``' : '`' . $code . '`');
            case 'pre':
                return "\n\n```\n" . rtrim($node->textContent) . "\n```\n\n";
            case 'blockquote':
                $inner = trim($this->children($node));
                return $inner === '' ? '' : "\n\n" . preg_replace('/^/m', '> ', $inner) . "\n\n";
            case 'ul': case 'ol':
                return "\n\n" . $this->list($node, $tag === 'ol') . "\n\n";
            case 'tr':
                $cells = [];
                foreach ($node->childNodes as $cell) {
                    if ($cell instanceof \DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                        $cells[] = str_replace('|', '\|', $this->line($this->children($cell)));
                    }
                }
                return $cells === [] ? '' : '| ' . implode(' | ', $cells) . " |\n";
            case 'table':
                // First row as the header row of a Markdown table.
                $rows = array_values(array_filter(explode("\n", $this->children($node)), static fn ($l) => str_starts_with($l, '|')));
                if ($rows === []) {
                    return '';
                }
                $cols = substr_count($rows[0], ' | ') + 1;
                array_splice($rows, 1, 0, ['|' . str_repeat(' --- |', $cols)]);
                return "\n\n" . implode("\n", $rows) . "\n\n";
            case 'caption':
                return "\n\n" . $this->line($this->children($node)) . "\n\n";
        }
        $inner = $this->children($node);
        return in_array($tag, self::BLOCK, true) ? "\n\n" . trim($inner) . "\n\n" : $inner;
    }

    private function list(\DOMElement $list, bool $ordered): string
    {
        $lines = [];
        $n     = 0;
        foreach ($list->childNodes as $li) {
            if (!$li instanceof \DOMElement || strtolower($li->tagName) !== 'li') {
                continue;
            }
            $marker = $ordered ? (++$n) . '. ' : '- ';
            $text   = trim(preg_replace("/\n{3,}/", "\n\n", $this->children($li)) ?? '');
            if ($text === '') {
                continue;
            }
            // Continuation lines (nested lists, paragraphs) indented under the marker.
            $text    = preg_replace('/\n(?=.)/', "\n" . str_repeat(' ', strlen($marker)), $text) ?? $text;
            $text    = preg_replace("/\n\s*\n/", "\n", $text) ?? $text;
            $lines[] = $marker . $text;
        }
        return implode("\n", $lines);
    }

    private function wrap(string $mark, string $inner): string
    {
        $text = trim($inner);
        if ($text === '') {
            return $inner;
        }
        $lead  = preg_match('/^\s/u', $inner) ? ' ' : '';
        $trail = preg_match('/\s$/u', $inner) ? ' ' : '';
        return $lead . $mark . $text . $mark . $trail;
    }

    private function line(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    private static function label(string $s): string
    {
        return str_replace(['[', ']'], ['\[', '\]'], $s);
    }

    private static function target(string $url): string
    {
        return str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $url);
    }
}
