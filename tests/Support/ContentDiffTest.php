<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\ContentDiff;
use Station0\Support\Revision;

final class ContentDiffTest extends TestCase
{
    public function testWordsEscapeAndKeepWhitespace(): void
    {
        self::assertSame('a <del>&lt;b&gt;</del><ins>&lt;i&gt;</ins>' . "\n" . 'c', ContentDiff::words("a <b>\nc", "a <i>\nc"));
        self::assertSame('<ins>new</ins>', ContentDiff::words('', 'new'));
    }

    public function testStructuresAreShownAsYaml(): void
    {
        self::assertSame("-\n  src: a.jpg\n  alt: A", ContentDiff::text([['src' => 'a.jpg', 'alt' => 'A']]));
        self::assertSame('true', ContentDiff::text(true));
        self::assertSame('', ContentDiff::text([]));
    }

    public function testListsAreComparedEntryByEntry(): void
    {
        self::assertSame('<del>a b</del>, c, <ins>&lt;d&gt;</ins>', ContentDiff::items(['a b', 'c'], ['c', '<d>']));
        self::assertSame('<ins>x</ins>', ContentDiff::items([], ['x']));
    }

    public function testMarkdownThatRendersTheSame(): void
    {
        self::assertTrue(ContentDiff::sameMarkdown("- a\n- b\n\n|x|y|\n|-|-|\n|1|2|", "* a\n* b\n\n| x | y |\n| --- | --- |\n| 1 | 2 |"));
        self::assertFalse(ContentDiff::sameMarkdown("- a\n- b", "* a\n* c"));
        // The indentation of code is part of it.
        self::assertFalse(ContentDiff::sameMarkdown("```\nif a:\n  b\n```", "```\nif a:\n b\n```"));
    }

    public function testRevisionFileNames(): void
    {
        self::assertSame('/p/page.pending.txt', Revision::fileFor('/p/page.txt'));
        self::assertSame('/p/article.pending.en.txt', Revision::fileFor('/p/article.txt', 'en'));
        self::assertTrue(Revision::isRevisionFile('/p/page.pending.txt'));
        self::assertTrue(Revision::isRevisionFile('ITEM.PENDING.EN.TXT'));
        self::assertFalse(Revision::isRevisionFile('page.en.txt'));
        self::assertFalse(Revision::isRevisionFile('pending.txt'));
    }
}
