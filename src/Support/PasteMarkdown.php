<?php

declare(strict_types=1);

namespace Station0\Support;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Clipboard HTML (Word / Office, Google Docs, web pages, mail clients) →
 * clean Markdown for the admin's Markdown editors.
 *
 * Two passes over an HTML5 parse of the clipboard:
 *
 * 1. normalize — drop what carries no content (comments incl. Office
 *    conditional comments, scripts, styles, hidden elements, form controls,
 *    media embeds), turn Word's `mso-list` paragraphs into real nested
 *    lists, turn styled spans into `strong` / `em` / `s` / `code`
 *    (Google Docs bold = `font-weight:700`, its `<b style="font-weight:normal"
 *    id="docs-internal-guid-…">` wrapper is unwrapped), monospace
 *    `white-space: pre` containers into `pre`, and merge adjacent runs.
 * 2. render — headings, paragraphs, hard breaks, emphasis, strikethrough,
 *    links, images, inline code, code blocks, nested lists, quotes and GFM
 *    tables. Everything else (attributes, classes, spans, fonts, Office
 *    namespaces) simply has no Markdown form. Text is escaped so that it
 *    stays text.
 *
 * Images: `http(s)://` sources stay as they are (counted as `remoteImages`);
 * `data:`, `blob:`, `file:`, `cid:` sources cannot be stored from here and
 * are dropped (counted as `droppedImages`) — the admin JS uploads `data:` /
 * `blob:` images before it sends the HTML and replaces them with the stored
 * filename, which passes through as a page-local reference.
 *
 * Segments (`segments()`, "paste as blocks"): the same blocks split into
 * runs of text and runs of images — a paragraph that holds only images (and
 * line breaks), or a `figure` with images and a `figcaption` (its plain text
 * = the first image's caption), is an images segment; consecutive ones merge.
 *
 * Whitespace: `&nbsp;` runs and nbsp next to a space become one space, a
 * lone nbsp between two words is kept (Czech typography), soft hyphens and
 * zero-width spaces are dropped. Links lose Google redirect wrappers and
 * tracking parameters (`utm_*`, `fbclid`, `gclid` …); `javascript:` /
 * `data:` links keep only their text.
 */
final class PasteMarkdown
{
    /** Largest clipboard HTML accepted (bytes). */
    public const MAX_BYTES = 4_000_000;

    /** Elements dropped with their content. */
    private const DROP = ['script', 'style', 'noscript', 'template', 'iframe', 'frame', 'object', 'embed',
        'applet', 'form', 'input', 'button', 'select', 'option', 'textarea', 'svg', 'math', 'canvas', 'video',
        'audio', 'source', 'track', 'picture-source', 'head', 'title', 'meta', 'link', 'base', 'map', 'area',
        'dialog', 'xml'];

    /** Block-level elements (everything else is inline). */
    private const BLOCKS = ['p', 'div', 'section', 'article', 'header', 'footer', 'main', 'aside', 'nav',
        'figure', 'figcaption', 'address', 'details', 'summary', 'dl', 'dt', 'dd', 'center', 'fieldset',
        'legend', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tfoot',
        'tr', 'td', 'th', 'caption', 'blockquote', 'pre', 'hr', 'body', 'html', 'hgroup', 'menu'];

    /** Formatting elements merged when adjacent, by their canonical name. */
    private const RUNS = ['strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em',
        's' => 's', 'strike' => 's', 'del' => 's'];

    /** Query parameters that only track the click. */
    private const TRACKING = '/^(utm_[a-z_]+|fbclid|gclid|dclid|gbraid|wbraid|msclkid|mc_cid|mc_eid|_hsenc|_hsmi|igshid|yclid|_ga|_gl)$/i';

    private const MONOSPACE = '/monospace|courier|consolas|menlo|monaco|source code|roboto mono|sfmono|lucida console/i';

    /** Hard line break marker inside inline text. */
    private const BR = "\u{E000}";

    /** `FIG<plain caption>FIG` before the images of a captioned figure (segments). */
    private const FIG = "\u{E001}";

    /** Before each block of a figure's caption (left out of an images segment). */
    private const CAP = "\u{E002}";

    /** A Markdown image as this converter writes it: alt (escaped), target (no spaces / parens). */
    private const IMAGE = '/!\[((?:[^\]\\\\]|\\\\.)*)\]\(([^()\s]+)\)/u';

    private int $remote  = 0;
    private int $dropped = 0;

    private function __construct(private readonly HTMLDocument $doc) {}

    /**
     * @return array{markdown: string, remoteImages: int, droppedImages: int, segments?: list<array<string, mixed>>}
     *         `segments` only with $segments (see segments())
     */
    public static function convert(string $html, bool $segments = false): array
    {
        [$blocks, $remote, $dropped] = self::run($html);
        $out = [
            'markdown'      => self::plain(implode("\n\n", $blocks)),
            'remoteImages'  => $remote,
            'droppedImages' => $dropped,
        ];
        if ($segments) {
            $out['segments'] = self::split($blocks);
        }
        return $out;
    }

    /**
     * The converted paste as runs of text and images, for "paste as blocks":
     * `{kind: 'text', markdown}` | `{kind: 'images', items: [{src, alt, caption}]}`.
     * An images segment is a paragraph of images only (line breaks between
     * them allowed) or a figure with images; consecutive ones merge. Images
     * inside text (or a link) stay in the text segment.
     *
     * @return list<array{kind: string, markdown?: string, items?: list<array{src: string, alt: string, caption: string}>}>
     */
    public static function segments(string $html): array
    {
        return self::split(self::run($html)[0]);
    }

    /** @return array{0: list<string>, 1: int, 2: int} blocks (with figure markers), remote, dropped */
    private static function run(string $html): array
    {
        if (trim($html) === '') {
            return [[], 0, 0];
        }
        $doc  = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $self = new self($doc);
        $body = $doc->body;
        if ($body === null) {
            return [[], 0, 0];
        }
        $self->normalize($body);
        $blocks = $self->blocks($body, []);
        // A rule at either end separates nothing (and `---` first would read as front matter).
        self::trimRules($blocks);
        return [$blocks, $self->remote, $self->dropped];
    }

    /** @param list<string> $blocks */
    private static function trimRules(array &$blocks): void
    {
        while ($blocks !== [] && self::plain($blocks[0]) === '---') {
            array_shift($blocks);
        }
        while ($blocks !== [] && self::plain((string) end($blocks)) === '---') {
            array_pop($blocks);
        }
    }

    /** Markdown without the figure markers. */
    private static function plain(string $markdown): string
    {
        $markdown = preg_replace('/' . self::FIG . '[^' . self::FIG . ']*' . self::FIG . '/u', '', $markdown) ?? $markdown;
        return str_replace(self::CAP, '', $markdown);
    }

    /**
     * @param list<string> $blocks
     * @return list<array<string, mixed>>
     */
    private static function split(array $blocks): array
    {
        $segments = [];
        $text     = [];
        $captioned = false;
        $flush = static function () use (&$segments, &$text): void {
            self::trimRules($text);
            if ($text !== []) {
                $segments[] = ['kind' => 'text', 'markdown' => implode("\n\n", $text)];
            }
            $text = [];
        };
        foreach ($blocks as $block) {
            if (str_starts_with($block, self::CAP)) {
                if ($captioned) {
                    continue;          // the caption went into the image
                }
            } else {
                $captioned = false;
            }
            $caption = null;
            if (preg_match('/^' . self::FIG . '([^' . self::FIG . ']*)' . self::FIG . '/u', $block, $m)) {
                $caption = $m[1];
                $block   = substr($block, strlen($m[0]));
            }
            $block = self::plain($block);
            $items = self::imagesOnly($block);
            if ($items === null) {
                $text[] = $block;
                continue;
            }
            if ($caption !== null && $caption !== '') {
                $items[0]['caption'] = $caption;
                $captioned = true;
            }
            $flush();
            $last = array_key_last($segments);
            if ($last !== null && $segments[$last]['kind'] === 'images') {
                array_push($segments[$last]['items'], ...$items);
            } else {
                $segments[] = ['kind' => 'images', 'items' => $items];
            }
        }
        $flush();
        return $segments;
    }

    /**
     * The images of a block that holds nothing else (images, spaces, hard
     * breaks), null otherwise.
     *
     * @return list<array{src: string, alt: string, caption: string}>|null
     */
    private static function imagesOnly(string $block): ?array
    {
        if (!preg_match_all(self::IMAGE, $block, $m, PREG_SET_ORDER)) {
            return null;
        }
        $rest = preg_replace(self::IMAGE, '', $block) ?? $block;
        if (trim(str_replace("\\\n", '', $rest)) !== '') {
            return null;
        }
        return array_map(static fn (array $img): array => [
            'src'     => $img[2],
            'alt'     => preg_replace('/\\\\(.)/u', '$1', $img[1]) ?? $img[1],
            'caption' => '',
        ], $m);
    }

    // ── Pass 1: normalize ────────────────────────────────────────────────────

    private function normalize(Element $body): void
    {
        $this->prune($body);
        $this->wordLists($body);
        foreach ($this->all($body, 'span') as $span) {
            if ($this->isListMarker($span)) {
                $span->remove();
            }
        }
        foreach ($this->all($body, '*') as $el) {
            if ($el->parentNode !== null) {
                $this->semantic($el);
            }
        }
        $this->mergeRuns($body);
    }

    /** Comments, dropped elements, hidden content. */
    private function prune(Node $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $child->remove();
                continue;
            }
            if (!$child instanceof Element) {
                continue;
            }
            $name  = $child->localName;
            $style = self::style($child);
            if (in_array($name, self::DROP, true)
                || $child->hasAttribute('hidden')
                || ($style['display'] ?? '') === 'none'
                || ($style['visibility'] ?? '') === 'hidden'
                || ($style['mso-hide'] ?? '') === 'all'
                || ($name === 'br' && str_contains(' ' . $child->getAttribute('class') . ' ', ' Apple-interchange-newline '))) {
                $child->remove();
                continue;
            }
            $this->prune($child);
        }
    }

    /**
     * Word writes list items as paragraphs with `mso-list:l0 level2 lfo1` and
     * the bullet / number as text in a `mso-list:Ignore` span. Consecutive
     * such paragraphs become one nested `ul` / `ol` tree.
     */
    private function wordLists(Element $body): void
    {
        $done = new \WeakMap();
        foreach ($this->all($body, 'p') as $p) {
            if (isset($done[$p]) || $p->parentNode === null || self::listLevel($p) === null) {
                continue;
            }
            /** @var list<array{list: Element, level: int, ordered: bool, li: ?Element}> $stack */
            $stack = [];
            for ($cur = $p; $cur !== null; $cur = $next) {
                $next  = $this->nextListParagraph($cur);
                $level = (int) self::listLevel($cur);
                $done[$cur] = true;

                $marker = '';
                foreach ($this->all($cur, 'span') as $span) {
                    if ($this->isListMarker($span)) {
                        $marker = trim(str_replace("\u{A0}", ' ', $span->textContent ?? ''));
                        $span->remove();
                        break;
                    }
                }
                $ordered = (bool) preg_match('/^\(?([0-9]+|[a-z]{1,3})[.)]$/i', $marker);

                while ($stack !== [] && end($stack)['level'] > $level) {
                    array_pop($stack);
                }
                if ($stack !== [] && end($stack)['level'] === $level && end($stack)['ordered'] !== $ordered) {
                    array_pop($stack);
                }
                if ($stack === [] || end($stack)['level'] < $level) {
                    $list = $this->doc->createElement($ordered ? 'ol' : 'ul');
                    if ($ordered && preg_match('/^\(?(\d+)/', $marker, $m) && (int) $m[1] > 1) {
                        $list->setAttribute('start', $m[1]);
                    }
                    if ($stack === []) {
                        $cur->before($list);
                    } else {
                        $top = array_key_last($stack);
                        if ($stack[$top]['li'] === null) {
                            $stack[$top]['li'] = $this->doc->createElement('li');
                            $stack[$top]['list']->append($stack[$top]['li']);
                        }
                        $stack[$top]['li']->append($list);
                    }
                    $stack[] = ['list' => $list, 'level' => $level, 'ordered' => $ordered, 'li' => null];
                }
                $top = array_key_last($stack);
                $li  = $this->doc->createElement('li');
                $li->append(...iterator_to_array($cur->childNodes));
                $stack[$top]['list']->append($li);
                $stack[$top]['li'] = $li;
                $cur->remove();
            }
        }
    }

    private function nextListParagraph(Element $p): ?Element
    {
        for ($n = $p->nextSibling; $n !== null; $n = $n->nextSibling) {
            if ($n instanceof Text && trim(str_replace("\u{A0}", ' ', $n->data)) === '') {
                continue;
            }
            return $n instanceof Element && $n->localName === 'p' && self::listLevel($n) !== null ? $n : null;
        }
        return null;
    }

    private static function listLevel(Element $el): ?int
    {
        $style = strtolower(str_replace([' ', "\n", "\r", "\t"], '', $el->getAttribute('style') ?? ''));
        if (!str_contains($style, 'mso-list:l') || !preg_match('/level(\d+)/', $style, $m)) {
            return null;
        }
        return (int) $m[1];
    }

    private function isListMarker(Element $span): bool
    {
        $style = strtolower(str_replace([' ', "\n", "\r", "\t"], '', $span->getAttribute('style') ?? ''));
        return str_contains($style, 'mso-list:ignore');
    }

    /** Styles that mean something → elements; wrappers without meaning go. */
    private function semantic(Element $el): void
    {
        $name  = $el->localName;
        $style = self::style($el);

        $ws = $style['white-space'] ?? '';
        if ($name !== 'pre' && str_starts_with($ws, 'pre') && preg_match(self::MONOSPACE, $style['font-family'] ?? '')
            && in_array($name, ['div', 'p', 'td'], true)) {
            $pre = $this->doc->createElement('pre');
            $pre->textContent = self::preText($el);
            $el->replaceWith($pre);
            return;
        }

        $weight  = strtolower($style['font-weight'] ?? '');
        $bold    = $weight === 'bold' || $weight === 'bolder' || (ctype_digit($weight) && (int) $weight >= 600);
        $notBold = $weight === 'normal' || $weight === 'lighter' || (ctype_digit($weight) && (int) $weight < 600);
        $fontStyle = strtolower($style['font-style'] ?? '');
        $italic  = $fontStyle === 'italic' || $fontStyle === 'oblique';
        $deco    = strtolower(($style['text-decoration'] ?? '') . ' ' . ($style['text-decoration-line'] ?? ''));
        $strike  = str_contains($deco, 'line-through');

        if (in_array($name, ['b', 'strong'], true) && $notBold) {
            $this->unwrap($el);
            return;
        }
        if (in_array($name, ['i', 'em'], true) && $fontStyle === 'normal') {
            $this->unwrap($el);
            return;
        }
        if ($name === 'p' && str_contains(' ' . strtolower($el->getAttribute('class') ?? '') . ' ', ' msotitle ')) {
            $h1 = $this->doc->createElement('h1');
            $h1->append(...iterator_to_array($el->childNodes));
            $el->replaceWith($h1);
            return;
        }
        if (!in_array($name, ['span', 'font'], true)) {
            return;
        }
        $code = (bool) preg_match(self::MONOSPACE, $style['font-family'] ?? ($el->getAttribute('face') ?? ''));
        $children = iterator_to_array($el->childNodes);
        $inner    = null;
        foreach (['strong' => $bold, 'em' => $italic, 's' => $strike, 'code' => $code] as $tag => $on) {
            if (!$on) {
                continue;
            }
            $wrap = $this->doc->createElement($tag);
            if ($inner === null) {
                $wrap->append(...$children);
                $children = [$wrap];
            } else {
                $wrap->append(...iterator_to_array($inner->childNodes));
                $inner->append($wrap);
            }
            $inner = $wrap;
        }
        $el->replaceWith(...$children);
    }

    /** Adjacent `<strong>a</strong> <strong>b</strong>` → one run. */
    private function mergeRuns(Node $parent): void
    {
        $node = $parent->firstChild;
        while ($node !== null) {
            if ($node instanceof Element && isset(self::RUNS[$node->localName])) {
                $ws   = [];
                $next = $node->nextSibling;
                while ($next instanceof Text && trim($next->data) === '' && $next->nextSibling !== null) {
                    $ws[] = $next;
                    $next = $next->nextSibling;
                }
                if ($next instanceof Element && (self::RUNS[$next->localName] ?? null) === self::RUNS[$node->localName]) {
                    $node->append(...$ws, ...iterator_to_array($next->childNodes));
                    $next->remove();
                    continue;
                }
            }
            if ($node instanceof Element) {
                $this->mergeRuns($node);
            }
            $node = $node->nextSibling;
        }
    }

    // ── Pass 2: render ───────────────────────────────────────────────────────

    /**
     * Markdown blocks of a container.
     *
     * @param array{bold?: bool, italic?: bool, strike?: bool, link?: bool, wrap?: list<string>} $ctx
     * @return list<string>
     */
    private function blocks(Node $parent, array $ctx): array
    {
        $out    = [];
        $inline = '';
        $this->walk($parent, $ctx, $out, $inline);
        $this->flush($out, $inline, $ctx);
        return $out;
    }

    /**
     * @param list<string> $out
     */
    private function walk(Node $parent, array $ctx, array &$out, string &$inline): void
    {
        foreach (iterator_to_array($parent->childNodes) as $child) {
            if ($child instanceof Text) {
                $inline .= $this->text($child->data, $ctx);
                continue;
            }
            if (!$child instanceof Element) {
                continue;
            }
            $name = $child->localName;
            if (in_array($name, self::BLOCKS, true)) {
                $this->flush($out, $inline, $ctx);
                array_push($out, ...$this->block($child, $name, $ctx));
                continue;
            }
            if ($this->hasBlock($child)) {
                // An inline wrapper around blocks (<b><p>…</p></b>): its marks
                // go onto each paragraph inside.
                $this->flush($out, $inline, $ctx);
                $inner = $this->marked($name, $ctx);
                $this->walk($child, $inner, $out, $inline);
                $this->flush($out, $inline, $inner);
                continue;
            }
            $inline .= $this->inline($child, $ctx);
        }
    }

    /** @param list<string> $out */
    private function flush(array &$out, string &$inline, array $ctx): void
    {
        foreach ($this->paragraphs($inline) as $p) {
            foreach (array_reverse($ctx['wrap'] ?? []) as $mark) {
                $p = $mark . $p . $mark;
            }
            $out[] = $p;
        }
        $inline = '';
    }

    /** @return list<string> */
    private function paragraphs(string $inline): array
    {
        $inline = preg_replace('/[ \t\n]+/', ' ', $inline) ?? $inline;
        $out    = [];
        foreach (preg_split('/\s*(?:' . self::BR . '\s*){2,}/u', $inline) ?: [] as $p) {
            $p = preg_replace('/^[\s' . self::BR . ']+|[\s' . self::BR . ']+$/u', '', $p) ?? $p;
            if ($p === '') {
                continue;
            }
            $p     = preg_replace('/ *' . self::BR . ' */u', "\\\n", $p) ?? $p;
            $out[] = self::escapeLineStarts($p);
        }
        return $out;
    }

    /** @return list<string> */
    private function block(Element $el, string $name, array $ctx): array
    {
        switch ($name) {
            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                $text = $this->line($this->inlineChildren($el, ['bold' => true] + $ctx));
                if ($text === '') {
                    return [];
                }
                if (str_ends_with($text, '#')) {
                    $text = substr($text, 0, -1) . '\#';
                }
                return [str_repeat('#', (int) $name[1]) . ' ' . $text];
            case 'ul': case 'ol':
                $list = $this->list($el, $name === 'ol', $ctx);
                return $list === '' ? [] : [$list];
            case 'table':
                return $this->table($el, $ctx);
            case 'blockquote':
                $inner = implode("\n\n", $this->blocks($el, $ctx));
                return $inner === '' ? [] : [implode("\n", array_map(static fn (string $l): string => $l === '' ? '>' : '> ' . $l, explode("\n", $inner)))];
            case 'pre':
                return $this->codeBlock($el);
            case 'hr':
                return ['---'];
            case 'figure':
                return $this->figure($el, $ctx);
        }
        return $this->blocks($el, $ctx);
    }

    /**
     * A figure with images and a caption: its blocks, the first marked with
     * the caption's plain text and the caption's blocks marked as such (for
     * segments(); convert() strips the marks, so the caption stays a paragraph).
     *
     * @return list<string>
     */
    private function figure(Element $figure, array $ctx): array
    {
        $caption = null;
        foreach ($figure->childNodes as $child) {
            if ($child instanceof Element && $child->localName === 'figcaption') {
                $caption = $child;
                break;
            }
        }
        if ($caption === null || $figure->querySelector('img') === null) {
            return $this->blocks($figure, $ctx);
        }
        $caption->remove();
        $plain = trim(preg_replace('/\s+/u', ' ', str_replace(["\u{A0}", self::FIG, self::CAP], ' ', $caption->textContent ?? '')) ?? '');
        $out   = $this->blocks($figure, $ctx);
        $text  = array_map(static fn (string $b): string => self::CAP . $b, $this->blocks($caption, $ctx));
        if ($out === []) {
            return $text;
        }
        $out[0] = self::FIG . $plain . self::FIG . $out[0];
        return [...$out, ...$text];
    }

    private function list(Element $list, bool $ordered, array $ctx): string
    {
        /** @var list<list<string>> $items */
        $items = [];
        foreach ($list->childNodes as $child) {
            if (!$child instanceof Element) {
                if ($child instanceof Text && trim($this->text($child->data, $ctx)) !== '') {
                    $items[] = $this->paragraphs($this->text($child->data, $ctx));
                }
                continue;
            }
            $name = $child->localName;
            if (($name === 'ul' || $name === 'ol') && $items !== []) {
                // Google Docs nests a list directly in its parent list.
                $nested = $this->list($child, $name === 'ol', $ctx);
                if ($nested !== '') {
                    $items[array_key_last($items)][] = $nested;
                }
                continue;
            }
            $items[] = $name === 'li' ? $this->blocks($child, $ctx) : $this->block($child, $name, $ctx);
        }

        $start = $ordered ? max(0, (int) ($list->getAttribute('start') ?: 1)) : 0;
        $lines = [];
        $loose = false;
        foreach ($items as $blocks) {
            $blocks = array_values(array_filter($blocks, static fn (string $b): bool => trim($b) !== ''));
            if ($blocks === []) {
                continue;
            }
            $marker = $ordered ? ($start++) . '. ' : '- ';
            $tight  = true;
            foreach (array_slice($blocks, 1) as $b) {
                $tight = $tight && (bool) preg_match('/^(?:- |\d+\. )/', $b);
            }
            $body  = implode($tight ? "\n" : "\n\n", $blocks);
            $loose = $loose || str_contains($body, "\n\n");
            $lines[] = $marker . (preg_replace('/\n(?=[^\n])/', "\n" . str_repeat(' ', strlen($marker)), $body) ?? $body);
        }
        return implode($loose ? "\n\n" : "\n", $lines);
    }

    /** @return list<string> */
    private function table(Element $table, array $ctx): array
    {
        $rows = [];
        foreach ($table->childNodes as $child) {
            if (!$child instanceof Element) {
                continue;
            }
            if ($child->localName === 'tr') {
                $rows[] = $child;
            } elseif (in_array($child->localName, ['thead', 'tbody', 'tfoot'], true)) {
                foreach ($child->childNodes as $tr) {
                    if ($tr instanceof Element && $tr->localName === 'tr') {
                        $rows[] = $tr;
                    }
                }
            }
        }
        $cells = [];
        $cols  = 0;
        foreach ($rows as $tr) {
            $row = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof Element && ($cell->localName === 'td' || $cell->localName === 'th')) {
                    $row[] = $cell;
                }
            }
            if ($row !== []) {
                $cells[] = $row;
                $cols    = max($cols, count($row));
            }
        }
        if ($cells === []) {
            return $this->blocks($table, $ctx);
        }
        if ($cols === 1) {
            // A layout table (one column): its content, not a grid.
            $out = [];
            foreach ($cells as $row) {
                array_push($out, ...$this->blocks($row[0], $ctx));
            }
            return $out;
        }
        $lines = [];
        foreach ($cells as $i => $row) {
            $texts = [];
            foreach ($row as $cell) {
                $md = implode(' ', $this->blocks($cell, $i === 0 ? ['bold' => true] + $ctx : $ctx));
                $md = preg_replace('/\\\\?\n+/', ' ', $md) ?? $md;
                $texts[] = str_replace('|', '\|', trim($md));
            }
            $texts   = array_pad($texts, $cols, '');
            $lines[] = '| ' . implode(' | ', $texts) . ' |';
            if ($i === 0) {
                $lines[] = '|' . str_repeat(' --- |', $cols);
            }
        }
        return [implode("\n", $lines)];
    }

    /** @return list<string> */
    private function codeBlock(Element $pre): array
    {
        $code = trim(self::preText($pre), "\n");
        if (trim($code) === '') {
            return [];
        }
        $lang  = '';
        $class = $pre->getAttribute('class') ?? '';
        $first = $pre->firstElementChild;
        if ($first !== null && $first->localName === 'code') {
            $class .= ' ' . ($first->getAttribute('class') ?? '');
        }
        if (preg_match('/(?:^|\s)(?:language|lang)-([\w+#-]+)/', $class, $m)) {
            $lang = $m[1];
        }
        preg_match_all('/`{3,}/', $code, $runs);
        $fence = str_repeat('`', max(3, 1 + max([0, ...array_map('strlen', $runs[0])])));
        return [$fence . $lang . "\n" . $code . "\n" . $fence];
    }

    /** Inline Markdown of an element. */
    private function inline(Element $el, array $ctx): string
    {
        switch ($el->localName) {
            case 'br':
                return self::BR;
            case 'wbr':
                return '';
            case 'img':
                return $this->image($el);
            case 'strong': case 'b':
                return !empty($ctx['bold']) ? $this->inlineChildren($el, $ctx)
                    : self::wrap('**', $this->inlineChildren($el, ['bold' => true] + $ctx));
            case 'em': case 'i':
                return !empty($ctx['italic']) ? $this->inlineChildren($el, $ctx)
                    : self::wrap('*', $this->inlineChildren($el, ['italic' => true] + $ctx));
            case 's': case 'strike': case 'del':
                return !empty($ctx['strike']) ? $this->inlineChildren($el, $ctx)
                    : self::wrap('~~', $this->inlineChildren($el, ['strike' => true] + $ctx));
            case 'code': case 'kbd': case 'samp': case 'tt':
                return self::codeSpan($el->textContent ?? '');
            case 'a':
                return $this->link($el, $ctx);
        }
        if (in_array($el->localName, self::BLOCKS, true)) {
            // A block inside inline content (a table cell, a heading): flattened.
            return ' ' . $this->inlineChildren($el, $ctx) . ' ';
        }
        return $this->inlineChildren($el, $ctx);
    }

    private function inlineChildren(Element $el, array $ctx): string
    {
        $out = '';
        foreach ($el->childNodes as $child) {
            if ($child instanceof Text) {
                $out .= $this->text($child->data, $ctx);
            } elseif ($child instanceof Element) {
                $out .= $this->inline($child, $ctx);
            }
        }
        return $out;
    }

    private function link(Element $a, array $ctx): string
    {
        $inner = $this->inlineChildren($a, ['link' => true] + $ctx);
        $href  = self::cleanHref($a->getAttribute('href') ?? '');
        if ($href === null || !empty($ctx['link']) || trim(str_replace(self::BR, '', $inner)) === '') {
            return $inner;
        }
        preg_match('/^(\s*)(.*?)(\s*)$/us', $inner, $m);
        return $m[1] . '[' . $m[2] . '](' . self::target($href) . ')' . $m[3];
    }

    private function image(Element $img): string
    {
        $src = trim($img->getAttribute('src') ?? '');
        if ($src === '' || $img->getAttribute('width') === '1' || $img->getAttribute('height') === '1') {
            return '';
        }
        if (preg_match('/^(data|blob|file|cid|webkit-fake-url|x-apple-[a-z-]+|filesystem):/i', $src)) {
            $this->dropped++;
            return '';
        }
        if (preg_match('/^(javascript|vbscript):/i', $src)) {
            return '';
        }
        if (preg_match('#^(https?:)?//#i', $src)) {
            $this->remote++;
        }
        $alt = trim(preg_replace('/\s+/u', ' ', $img->getAttribute('alt') ?: ($img->getAttribute('title') ?? '')) ?? '');
        $alt = str_replace(['\\', '[', ']'], ['\\\\', '\[', '\]'], $alt);
        return '![' . $alt . '](' . self::target($src) . ')';
    }

    /** Text node → escaped Markdown text. */
    private function text(string $s, array $ctx): string
    {
        $s = str_replace(["\u{AD}", "\u{200B}", "\u{FEFF}", "\u{2060}"], '', $s);
        $s = preg_replace('/[ \t\r\n\f]+/', ' ', $s) ?? $s;
        // nbsp runs / nbsp next to a space → one space; a lone nbsp stays.
        $s = preg_replace_callback('/[ \x{A0}]*\x{A0}[ \x{A0}]*/u',
            static fn (array $m): string => $m[0] === "\u{A0}" ? $m[0] : ' ', $s) ?? $s;
        return self::escape($s);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private static function escape(string $s): string
    {
        $s = str_replace('\\', '\\\\', $s);
        $s = preg_replace('/([*`\[\]])/', '\\\\$1', $s) ?? $s;
        $s = preg_replace('/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u', '\\_', $s) ?? $s;
        $s = preg_replace_callback('/~{2,}/', static fn (array $m): string => str_repeat('\~', strlen($m[0])), $s) ?? $s;
        $s = preg_replace('/&(?=#?[a-zA-Z0-9]+;)/', '\\&', $s) ?? $s;
        return preg_replace('/<(?=[a-zA-Z\/!?])/', '\\<', $s) ?? $s;
    }

    /** Escape what would start a heading, quote, list, rule or setext underline. */
    private static function escapeLineStarts(string $p): string
    {
        return preg_replace([
            '/^(#{1,6})(?=\s|$)/m',
            '/^>/m',
            '/^([+-])(?=\s|$)/m',
            '/^(\d{1,9})([.)])(?=\s|$)/m',
            '/^(=+|-{2,})(?=\s*$)/m',
        ], ['\\\\$1', '\\>', '\\\\$1', '$1\\\\$2', '\\\\$1'], $p) ?? $p;
    }

    private static function wrap(string $mark, string $inner): string
    {
        if (!preg_match('/^([\s' . self::BR . ']*)(.*?)([\s' . self::BR . ']*)$/us', $inner, $m) || $m[2] === '') {
            return $inner;
        }
        return $m[1] . $mark . $m[2] . $mark . $m[3];
    }

    private static function codeSpan(string $code): string
    {
        $code = trim(preg_replace('/\s+/u', ' ', str_replace("\u{A0}", ' ', $code)) ?? $code);
        if ($code === '') {
            return '';
        }
        preg_match_all('/`+/', $code, $runs);
        $fence = str_repeat('`', max([0, ...array_map('strlen', $runs[0])]) + 1);
        $pad   = str_starts_with($code, '`') || str_ends_with($code, '`') ? ' ' : '';
        return $fence . $pad . $code . $pad . $fence;
    }

    /** Text of a code container: `<br>` and block children are line breaks. */
    private static function preText(Node $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof Text) {
                $out .= str_replace(["\u{A0}", "\r\n", "\r"], [' ', "\n", "\n"], $child->data);
            } elseif ($child instanceof Element) {
                if ($child->localName === 'br') {
                    $out .= "\n";
                } elseif (in_array($child->localName, ['div', 'p', 'li', 'tr'], true)) {
                    $inner = self::preText($child);
                    $out  .= ($out === '' || str_ends_with($out, "\n") ? '' : "\n") . $inner . (str_ends_with($inner, "\n") ? '' : "\n");
                } else {
                    $out .= self::preText($child);
                }
            }
        }
        return $out;
    }

    /** Link target without redirect wrappers and tracking parameters; null = no link. */
    private static function cleanHref(string $href): ?string
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, '#')
            || preg_match('/^(javascript|vbscript|data|file|blob):/i', preg_replace('/[\s\x00-\x1f]+/', '', $href) ?? $href)) {
            return null;
        }
        // https://www.google.com/url?q=<target>&sa=D… (Google Docs, search results)
        if (preg_match('#^https?://(?:www\.)?google\.[a-z.]+/url\?(.*)$#i', $href, $m)) {
            parse_str(html_entity_decode($m[1]), $q);
            $target = $q['q'] ?? $q['url'] ?? null;
            if (is_string($target) && preg_match('#^https?://#i', $target)) {
                $href = $target;
            }
        }
        $hashAt = strpos($href, '#');
        $hash   = $hashAt === false ? '' : substr($href, $hashAt);
        $base   = $hashAt === false ? $href : substr($href, 0, $hashAt);
        $qAt    = strpos($base, '?');
        if ($qAt !== false) {
            $kept = array_filter(explode('&', substr($base, $qAt + 1)), static function (string $pair): bool {
                $key = urldecode(explode('=', $pair, 2)[0]);
                return $pair !== '' && !preg_match(self::TRACKING, $key);
            });
            $base = substr($base, 0, $qAt) . ($kept === [] ? '' : '?' . implode('&', $kept));
        }
        return $base . $hash;
    }

    private static function target(string $url): string
    {
        return str_replace([' ', '(', ')', '<', '>'], ['%20', '%28', '%29', '%3C', '%3E'], $url);
    }

    private function line(string $s): string
    {
        return trim(preg_replace('/[\s' . self::BR . ']+/u', ' ', $s) ?? $s);
    }

    private function marked(string $name, array $ctx): array
    {
        $mark = match ($name) {
            'strong', 'b' => empty($ctx['bold']) ? ['bold', '**'] : null,
            'em', 'i'     => empty($ctx['italic']) ? ['italic', '*'] : null,
            's', 'strike', 'del' => empty($ctx['strike']) ? ['strike', '~~'] : null,
            default       => null,
        };
        if ($mark === null) {
            return $ctx;
        }
        $ctx[$mark[0]] = true;
        $ctx['wrap']   = [...($ctx['wrap'] ?? []), $mark[1]];
        return $ctx;
    }

    private function hasBlock(Element $el): bool
    {
        static $selector = null;
        $selector ??= implode(',', self::BLOCKS);
        return $el->querySelector($selector) !== null;
    }

    private function unwrap(Element $el): void
    {
        $el->replaceWith(...iterator_to_array($el->childNodes));
    }

    /** @return list<Element> */
    private function all(Element $root, string $selector): array
    {
        return iterator_to_array($root->querySelectorAll($selector), false);
    }

    /** @return array<string, string> lower-cased property ⇒ value */
    private static function style(Element $el): array
    {
        $css = $el->getAttribute('style') ?? '';
        if ($css === '') {
            return [];
        }
        preg_match_all('/([a-z-]+)\s*:\s*([^;]+)/i', $css, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $decl) {
            $out[strtolower($decl[1])] = trim(strtolower(str_replace('!important', '', $decl[2])), " \t\n\r'\"");
        }
        return $out;
    }
}
