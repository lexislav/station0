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
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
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
 * - `basic`: paragraphs, bold, italic, strikethrough, links, bullet and
 *   numbered lists, quotes.
 * - `inline`: paragraphs, bold, italic, strikethrough, links.
 *
 * The admin editor shows only the matching toolbar (admin/assets/markdown-field.js)
 * and clean paste drops the rest. Images already in a `full` field's
 * Markdown are still rendered. Stored Markdown is never changed: content
 * written by hand, by a task or before the option was set is rendered with
 * what the format does not allow taken down to text — headings, list items,
 * quotes, code and table rows become paragraphs, inline code plain text;
 * images, rules and task-list boxes are left out. No text is lost.
 */
final class MarkdownFormat
{
    public const FULL   = 'full';
    public const BASIC  = 'basic';
    public const INLINE = 'inline';

    public const FORMATS = [self::FULL, self::BASIC, self::INLINE];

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
     * May the editor add images to this field (button, upload, drop, paste)?
     * Only `format: full` with `images: true`.
     */
    public static function allowsImages(array $field): bool
    {
        $images = $field['images'] ?? false;
        return self::of($field) === self::FULL
            && ($images === true || (is_scalar($images) && filter_var($images, FILTER_VALIDATE_BOOLEAN)));
    }

    /**
     * Take what $format does not allow down to text, in place. $images =
     * false also drops images from a `full` document (clean paste into a
     * field without images); rendering keeps them there.
     */
    public static function restrict(Document $document, string $format, bool $images = true): void
    {
        $format = self::normalize($format);
        if ($format === self::FULL) {
            if (!$images) {
                self::dropImages($document);
            }
            return;
        }
        $lists = $format === self::BASIC;

        // Reverse document order: children before their parents, so an
        // unwrapped container's content is already restricted.
        $nodes = iterator_to_array($document->iterator(), false);
        foreach (array_reverse($nodes) as $node) {
            match (true) {
                $node instanceof Image, $node instanceof ThematicBreak => $node->detach(),
                $node instanceof TaskListItemMarker      => self::dropMarker($node),
                $node instanceof Code                    => $node->replaceWith(new Text($node->getLiteral())),
                $node instanceof Heading                 => self::toParagraph($node),
                $node instanceof FencedCode, $node instanceof IndentedCode,
                $node instanceof HtmlBlock               => self::literalParagraph($node, $node->getLiteral()),
                $node instanceof Table                   => self::tableParagraphs($node),
                !$lists && ($node instanceof ListBlock || $node instanceof ListItem
                    || $node instanceof BlockQuote)      => self::unwrap($node),
                default                                  => null,
            };
        }

        self::dropEmpty($document);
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
