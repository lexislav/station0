<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\ContentDiff;
use Station0\Support\Revision;

final class ContentDiffTest extends TestCase
{
    public function testRowsKeepOnlyChangedKeysWithAWordDiff(): void
    {
        $rows = ContentDiff::rows(
            ['title' => ['Title', 'Old title'], 'same' => ['Same', 'x'], 'gone' => ['Gone', 'bye']],
            ['title' => ['Title', 'New title'], 'same' => ['Same', 'x'], 'tags' => ['Tags', ['a', 'b']]],
        );
        self::assertSame(['title', 'tags', 'gone'], array_column($rows, 'key'));
        self::assertSame('<del>Old</del><ins>New</ins> title', $rows[0]['html']);
        self::assertSame('added', $rows[1]['kind']);
        self::assertSame('a, b', $rows[1]['after']);
        self::assertSame('removed', $rows[2]['kind']);
    }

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

    public function testMarkdownRowsThatRenderTheSameAreNoChange(): void
    {
        $before = ['b:0' => ['Text', "- a\n- b\n\n|x|y|\n|-|-|\n|1|2|", 'markdown']];
        $same   = ['b:0' => ['Text', "* a\n* b\n\n| x | y |\n| --- | --- |\n| 1 | 2 |", 'markdown']];
        $this->assertSame([], ContentDiff::rows($before, $same));
        $changed = ['b:0' => ['Text', "* a\n* c", 'markdown']];
        $this->assertCount(1, ContentDiff::rows($before, $changed));
        // Without the flag the text is compared as it is.
        $this->assertCount(1, ContentDiff::rows(['k' => ['T', '- a']], ['k' => ['T', '* a']]));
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

    public function testFilledDropsWhatSaysNothing(): void
    {
        self::assertSame(
            ['text' => 'Hi', 'n' => 0, 'rows' => [['a' => 'x'], []]],
            ContentDiff::filled(['text' => "Hi\n", 'author' => '', 'on' => false, 'n' => 0, 'none' => [], 'rows' => [['a' => 'x', 'b' => ''], ['a' => '']]]),
        );
    }
}
