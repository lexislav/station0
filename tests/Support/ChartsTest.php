<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\Charts;

final class ChartsTest extends TestCase
{
    public function testBarsKeepTextOutOfTheStretchedSvg(): void
    {
        $html = Charts::bars([
            ['label' => '21. 11.', 'value' => 3, 'prev' => 1],
            ['label' => '<b>', 'value' => 5, 'prev' => 2],
        ], 'Visitors', 760, 170, 'an-chart', '%');

        self::assertStringStartsWith('<div class="s0-chart an-chart" style="height: 170px">', $html);
        self::assertStringContainsString('preserveAspectRatio="none"', $html);
        // The svg is stretched to the width: no text inside it, or glyphs would stretch too.
        $svg = substr($html, strpos($html, '<svg'), strpos($html, '</svg>') - strpos($html, '<svg'));
        self::assertStringNotContainsString('<text', $svg);
        self::assertStringContainsString('<span class="ch-max">5%</span>', $html);
        self::assertStringContainsString('<span class="ch-label" style="left: 7.00%">21. 11.</span>', $html);
        self::assertStringContainsString('&lt;b&gt;', $html);
        self::assertStringContainsString('class="ch-prev"', $html);
    }

    public function testRedirectsTrendKeepsTextOutOfTheStretchedSvg(): void
    {
        $html = \Station0\Plugin\Redirects\Charts::trend([
            ['day' => '2026-12-19', 'open' => 2, 'closed' => 1, 'new' => 1],
            ['day' => '2026-12-20', 'open' => 4, 'closed' => 0, 'new' => 2],
        ], ['open' => '{n} open', 'closed' => '{n} closed', 'new' => '{n} new', 'day' => 'j. n.']);

        self::assertStringStartsWith('<div class="s0-chart r404-chart" style="height: 140px">', $html);
        $svg = substr($html, strpos($html, '<svg'), strpos($html, '</svg>') - strpos($html, '<svg'));
        self::assertStringNotContainsString('<text', $svg);
        // One component: stacked parts, answered at the bottom.
        self::assertMatchesRegularExpression('~<title>2026-12-19 — 2 open, 1 closed, 1 new</title><rect [^>]+class="ch-hit"/><rect [^>]+class="ch-bar r404-closed"/><rect [^>]+class="ch-bar r404-open"/>~', $html);
        self::assertStringContainsString('<span class="ch-max">4</span>', $html);
        self::assertStringContainsString('>19. 12.</span>', $html);
        self::assertSame('', \Station0\Plugin\Redirects\Charts::trend(
            [['day' => '2026-12-19', 'open' => 0, 'closed' => 0, 'new' => 0]],
            ['open' => '', 'closed' => '', 'new' => '']));
    }

    public function testBarsAreEmptyWithoutValues(): void
    {
        self::assertSame('', Charts::bars([['label' => 'a', 'value' => 0]]));
        self::assertSame('', Charts::bars([]));
    }
}
