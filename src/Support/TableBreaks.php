<?php

declare(strict_types=1);

namespace Station0\Support;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Node\Inline\Newline;

/**
 * `<br>` in a table cell is a line break: Markdown has no other way to write
 * one there, and the editor stores Enter in a cell like that. Any other raw
 * HTML (and `<br>` outside tables) keeps the environment's `html_input` rule.
 */
final class TableBreaks
{
    /** Adds the rule to an environment, before its first use. */
    public static function register(EnvironmentBuilderInterface $environment): void
    {
        $environment->addEventListener(DocumentParsedEvent::class, self::apply(...));
    }

    private static function apply(DocumentParsedEvent $event): void
    {
        $breaks = [];
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof HtmlInline && preg_match('~^<br\s*/?>$~i', $node->getLiteral()) && self::inCell($node)) {
                $breaks[] = $node;
            }
        }
        foreach ($breaks as $node) {
            $node->replaceWith(new Newline(Newline::HARDBREAK));
        }
    }

    private static function inCell(HtmlInline $node): bool
    {
        for ($parent = $node->parent(); $parent !== null; $parent = $parent->parent()) {
            if ($parent instanceof TableCell) {
                return true;
            }
        }
        return false;
    }
}
