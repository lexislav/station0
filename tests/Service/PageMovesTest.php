<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\TestCase;
use Station0\Service\PageMoves;

final class PageMovesTest extends TestCase
{
    private string $dir;
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-moves-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        @rmdir($this->dir);
    }

    private function moves(): PageMoves
    {
        return new PageMoves($this->dir . '/' . PageMoves::FILE, fn (): int => $this->now);
    }

    public function testResolvesMovesSubpagesAndChains(): void
    {
        $m = $this->moves();
        self::assertNull($m->resolve('/about'));
        $m->record('/about', '/blog/about');
        self::assertSame('/blog/about', $m->resolve('/about'));
        self::assertSame('/blog/about/team', $m->resolve('/about/team'), 'the subtree travels along');
        self::assertNull($m->resolve('/aboutus'), 'a prefix only at a segment');

        $this->now += 5;
        $m->record('/blog', '/news');
        self::assertSame('/news/about', $m->resolve('/about'), 'later moves are followed');
    }

    public function testCycleAndAge(): void
    {
        $m = $this->moves();
        $m->record('/a', '/b');
        $this->now += 1;
        $m->record('/b', '/a');
        self::assertSame('/a', $m->resolve('/b'));
        self::assertSame('/a', $m->resolve('/a'), 'moved away and back: where it is now');

        $this->now += PageMoves::MAX_AGE + 10;
        self::assertNull($m->resolve('/b'));
        $m->record('/c', '/d');
        self::assertCount(1, json_decode((string) file_get_contents($this->dir . '/' . PageMoves::FILE), true), 'old entries pruned');
    }

    public function testBrokenFileReadsAsEmpty(): void
    {
        mkdir($this->dir);
        file_put_contents($this->dir . '/' . PageMoves::FILE, '{not json');
        $m = $this->moves();
        self::assertNull($m->resolve('/x'));
        $m->record('/x', '/y');
        self::assertSame('/y', $m->resolve('/x'));
        $m->record('/', '/z');
        $m->record('/q', '/q');
        self::assertNull($m->resolve('/q'));
    }
}
