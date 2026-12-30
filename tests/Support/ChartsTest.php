<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\Charts;
use Station0\Support\LocalFormat;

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
        self::assertMatchesRegularExpression('~<title>Dec\x{A0}19,\x{A0}2026 — 2 open, 1 closed, 1 new</title><rect [^>]+class="ch-hit"/><rect [^>]+class="ch-bar r404-closed"/><rect [^>]+class="ch-bar r404-open"/>~u', $html);
        self::assertStringContainsString('<span class="ch-max">4</span>', $html);
        self::assertStringContainsString('>19. 12.</span>', $html);
        self::assertSame('', \Station0\Plugin\Redirects\Charts::trend(
            [['day' => '2026-12-19', 'open' => 0, 'closed' => 0, 'new' => 0]],
            ['open' => '', 'closed' => '', 'new' => '']));
    }

    public function testNumbersFollowTheGivenFormat(): void
    {
        $points = [['label' => 'a', 'value' => 1234.5]];
        self::assertStringContainsString('<span class="ch-max">1234.5</span>', Charts::bars($points), 'plain without one');
        $cs   = new LocalFormat(require dirname(__DIR__, 2) . '/admin/lang/cs.php');
        $html = Charts::bars($points, format: $cs);
        self::assertStringContainsString("<span class=\"ch-max\">1\u{A0}234,5</span>", $html);
        self::assertStringContainsString("<title>a: 1\u{A0}234,5</title>", $html);
        // Geometry stays machine-readable.
        self::assertStringContainsString('height="128.00"', $html);
    }

    public function testBarsAreEmptyWithoutValues(): void
    {
        self::assertSame('', Charts::bars([['label' => 'a', 'value' => 0]]));
        self::assertSame('', Charts::bars([]));
    }

    /** Stacked bars scale by their sum and keep the comparison line (the Traffic chart has one). */
    public function testStackedBarsWithAComparisonLine(): void
    {
        $html = \Station0\Support\Charts::bars([
            ['label' => 'a', 'parts' => [['value' => 3, 'class' => 'one'], ['value' => 1, 'class' => 'two']], 'prev' => 8],
            ['label' => 'b', 'parts' => [['value' => 0, 'class' => 'one'], ['value' => 2, 'class' => 'two']], 'prev' => 4],
        ], 'Visitors', 100, 132, 'an-chart');

        self::assertStringContainsString('<span class="ch-max">8</span>', $html);
        self::assertStringContainsString('<title>a: 4</title>', $html);
        // plot 100 px = 8: 3 ⇒ 37.5 from the base (114), 1 ⇒ 12.5 on top of it
        self::assertStringContainsString('y="76.50" width="36.00" height="37.50" class="ch-bar one"', $html);
        self::assertStringContainsString('y="64.00" width="36.00" height="12.50" class="ch-bar two"', $html);
        self::assertSame(1, substr_count($html, 'class="ch-bar one"'), 'an empty part has no bar');
        self::assertStringContainsString('<polyline class="ch-prev" points="25.0,14.0 75.0,64.0"/>', $html);
    }
}
