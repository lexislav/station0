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

    public function testBarsAreEmptyWithoutValues(): void
    {
        self::assertSame('', Charts::bars([['label' => 'a', 'value' => 0]]));
        self::assertSame('', Charts::bars([]));
    }
}
