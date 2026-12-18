<?php

declare(strict_types=1);

namespace Station0\Support;

use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\Strikethrough\Strikethrough;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Extension\Table\TableRow;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;

/**
 * The formatting a `type: markdown` field allows — its `format:` option:
 *
 * - `full` (default): everything a text block has — images only with
 *   `images: true` (0.43: no image button by default; images belong in an
 *   image field or a gallery block).
 * - `basic`: paragraphs, bold, italic, strikethrough, inline code, links,
 *   bullet and numbered lists, quotes.
 * - `inline`: paragraphs, bold, italic, strikethrough, inline code, links
 *   (inline code since 0.43.1).
 *
 * The admin editor shows only the matching toolbar (admin/assets/markdown-field.js)
 * and clean paste drops the rest. Images already in a `full` field's
 * Markdown are still rendered. Stored Markdown is never changed: content
 * written by hand, by a task or before the option was set is rendered with
 * what the format does not allow taken down to text — headings, list items,
 * quotes, code blocks and table rows become paragraphs;
 * images, rules and task-list boxes are left out. No text is lost.
 *
 * `tools: [bold, italic, link]` (0.48) narrows the format's set to the
 * listed toolbar buttons (TOOLS; never widens it, unknown names ignored, an
 * empty or all-unknown list = no option). Rendering and clean paste follow
 * the narrowed set the same way: a dropped `bold` / `italic` / `strike` /
 * `link` keeps its text, dropped `code` its literal, a dropped list kind or
 * `quote` is unwrapped, `heading` / `codeblock` / `table` become
 * paragraphs, `hr`, `task` boxes and `image` are left out. `image` still
 * needs `images: true` in the editor; with `tools` stored images render only
 * when `image` is listed.
 */
final class MarkdownFormat
{
    public const FULL   = 'full';
    public const BASIC  = 'basic';
    public const INLINE = 'inline';

    public const FORMATS = [self::FULL, self::BASIC, self::INLINE];

    /** Toolbar button names (`tools:`), in the full toolbar's order. */
    public const TOOLS = [
        'heading', 'bold', 'italic', 'strike', 'hr', 'quote', 'ul', 'ol', 'task',
        'indent', 'outdent', 'table', 'image', 'link', 'code', 'codeblock',
    ];

    /** What each format allows (full: every tool; `image` only with images in the editor). */
    private const FORMAT_TOOLS = [
        self::FULL   => self::TOOLS,
        self::BASIC  => ['bold', 'italic', 'strike', 'code', 'quote', 'ul', 'ol', 'indent', 'outdent', 'link'],
        self::INLINE => ['bold', 'italic', 'strike', 'code', 'link'],
    ];

    /** The format of a field definition; unknown or missing ⇒ full. */
    public static function of(array $field): string
    {
        return self::normalize($field['format'] ?? null);
    }

    public static function normalize(mixed $format): string
    {
        $format = is_string($format) ? strtolower(trim($format)) : '';
        return in_array($format, self::FORMATS, true) ? $format : self::FULL;
    }

    /**
     * The `tools:` option of a field definition: the listed button names
     * (lower-cased, known, once each, in TOOLS order); null when the field
     * has none, or nothing valid in it.
     *
     * @return list<string>|null
     */
    public static function tools(array $field): ?array
    {
        return self::normalizeTools($field['tools'] ?? null);
    }

    /**
     * A tools list from config / a manifest / a request: a list or a
     * comma / space separated string. null = no option.
     *
     * @return list<string>|null
     */
    public static function normalizeTools(mixed $tools): ?array
    {
        if (is_string($tools)) {
            $tools = preg_split('/[\s,]+/', $tools, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (!is_array($tools)) {
            return null;
        }
        $names = [];
        foreach ($tools as $name) {
            if (is_string($name)) {
                $names[strtolower(trim($name))] = true;
            }
        }
        $out = array_values(array_filter(self::TOOLS, static fn (string $t): bool => isset($names[$t])));
        return $out === [] ? null : $out;
    }

    /**
     * What $format with $tools allows: the format's set narrowed by the
     * tools list; `image` only with $images.
     *
     * @param list<string>|null $tools
     * @return list<string>
     */
    public static function allowed(string $format, ?array $tools = null, bool $images = true): array
    {
        $set = self::FORMAT_TOOLS[self::normalize($format)];
        if ($tools !== null) {
            $set = array_values(array_intersect($set, $tools));
        }
        if (!$images) {
            $set = array_values(array_diff($set, ['image']));
        }
        return $set;
    }

    /**
     * May the editor add images to this field (button, upload, drop, paste)?
     * Only `format: full` with `images: true` (and `image` in `tools:`, when set).
     */
    public static function allowsImages(array $field): bool
    {
        $images = $field['images'] ?? false;
        $tools  = self::tools($field);
        return self::of($field) === self::FULL
            && ($images === true || (is_scalar($images) && filter_var($images, FILTER_VALIDATE_BOOLEAN)))
            && ($tools === null || in_array('image', $tools, true));
    }

    /**
     * The `.md-field` attributes of a field (admin forms): data-format,
     * data-tools (when set), data-images.
     */
    public static function attributes(array $field): string
    {
        $tools = self::tools($field);
        return 'data-format="' . self::of($field) . '"'
            . ($tools !== null ? ' data-tools="' . implode(' ', $tools) . '"' : '')
            . (self::allowsImages($field) ? ' data-images' : '');
    }

    /**
     * Take what $format (narrowed by $tools) does not allow down to text, in
     * place. $images = false also drops images from a `full` document (clean
     * paste into a field without images); rendering keeps them there.
     *
     * @param list<string>|null $tools
     */
    public static function restrict(Document $document, string $format, bool $images = true, ?array $tools = null): void
    {
        $format = self::normalize($format);
        if ($format === self::FULL && $tools === null) {
            if (!$images) {
                self::dropImages($document);
            }
            return;
        }
        $ok   = array_flip(self::allowed($format, $tools, $images));
        $has  = static fn (string $tool): bool => isset($ok[$tool]);
        $full = $format === self::FULL;

        // Reverse document order: children before their parents, so an
        // unwrapped container's content is already restricted.
        $nodes = iterator_to_array($document->iterator(), false);
        foreach (array_reverse($nodes) as $node) {
            match (true) {
                $node instanceof Image                   => $has('image') ? null : $node->detach(),
                $node instanceof ThematicBreak           => $has('hr') ? null : $node->detach(),
                $node instanceof TaskListItemMarker      => $has('task') ? null : self::dropMarker($node),
                $node instanceof Heading                 => $has('heading') ? null : self::toParagraph($node),
                $node instanceof FencedCode, $node instanceof IndentedCode
                                                         => $has('codeblock') ? null : self::literalParagraph($node, $node->getLiteral()),
                $node instanceof HtmlBlock               => $full ? null : self::literalParagraph($node, $node->getLiteral()),
                $node instanceof Table                   => $has('table') ? null : self::tableParagraphs($node),
                $node instanceof ListItem                => $has(self::listTool($node->parent())) ? null : self::unwrap($node),
                $node instanceof ListBlock               => $has(self::listTool($node)) ? null : self::unwrap($node),
                $node instanceof BlockQuote              => $has('quote') ? null : self::unwrap($node),
                $node instanceof Strong                  => $has('bold') ? null : self::unwrap($node),
                $node instanceof Emphasis                => $has('italic') ? null : self::unwrap($node),
                $node instanceof Strikethrough           => $has('strike') ? null : self::unwrap($node),
                $node instanceof Code                    => $has('code') ? null : $node->replaceWith(new Text($node->getLiteral())),
                $node instanceof Link                    => $has('link') ? null : self::unwrap($node),
                default                                  => null,
            };
        }

        self::dropEmpty($document);
    }

    /** `ul` / `ol` for a list block ('' for anything else). */
    private static function listTool(?Node $list): string
    {
        if (!$list instanceof ListBlock) {
            return '';
        }
        return $list->getListData()->type === ListBlock::TYPE_ORDERED ? 'ol' : 'ul';
    }

    private static function dropImages(Document $document): void
    {
        foreach (iterator_to_array($document->iterator(), false) as $node) {
            if ($node instanceof Image) {
                $node->detach();
            }
        }
        self::dropEmpty($document);
    }

    /** An image alone in a link or a paragraph leaves it empty. */
    private static function dropEmpty(Document $document): void
    {
        foreach (array_reverse(iterator_to_array($document->iterator(), false)) as $node) {
            if (($node instanceof Link || $node instanceof Paragraph) && self::isEmpty($node)) {
                $node->detach();
            }
        }
    }

    /** A task-list box, with the space after it. */
    private static function dropMarker(TaskListItemMarker $marker): void
    {
        $next = $marker->next();
        if ($next instanceof Text) {
            $next->setLiteral(ltrim($next->getLiteral()));
        }
        $marker->detach();
    }

    private static function toParagraph(Node $node): void
    {
        $p = new Paragraph();
        foreach ($node->children() as $child) {
            $p->appendChild($child);
        }
        $node->replaceWith($p);
    }

    private static function literalParagraph(Node $node, string $literal): void
    {
        $lines = explode("\n", rtrim(str_replace("\r", '', $literal), "\n"));
        $p     = new Paragraph();
        foreach ($lines as $i => $line) {
            if ($i > 0) {
                $p->appendChild(new Newline(Newline::HARDBREAK));
            }
            $p->appendChild(new Text($line));
        }
        $node->replaceWith($p);
    }

    /** One paragraph per row, the cells separated by a space. */
    private static function tableParagraphs(Table $table): void
    {
        foreach ($table->iterator() as $row) {
            if (!$row instanceof TableRow) {
                continue;
            }
            $p = new Paragraph();
            foreach ($row->children() as $cell) {
                if (!$cell instanceof TableCell) {
                    continue;
                }
                if ($p->hasChildren()) {
                    $p->appendChild(new Text(' '));
                }
                foreach ($cell->children() as $child) {
                    $p->appendChild($child);
                }
            }
            $table->insertBefore($p);
        }
        $table->detach();
    }

    private static function unwrap(Node $node): void
    {
        foreach ($node->children() as $child) {
            $node->insertBefore($child);
        }
        $node->detach();
    }

    private static function isEmpty(Node $node): bool
    {
        foreach ($node->children() as $child) {
            if (!$child instanceof Text || trim($child->getLiteral()) !== '') {
                if (!$child instanceof Newline) {
                    return false;
                }
            }
        }
        return true;
    }
}
