<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\RichText;

final class RichTextTest extends TestCase
{
    public function testHtmlTextAndSource(): void
    {
        $r = new RichText("**A** &\n\n- b", "<p><strong>A</strong> &amp;</p>\n<ul><li>b</li></ul>");
        self::assertSame("<p><strong>A</strong> &amp;</p>\n<ul><li>b</li></ul>", (string) $r);
        self::assertSame('A & b', $r->text());
        self::assertSame("**A** &\n\n- b", $r->markdown);
        self::assertSame(json_encode((string) $r), json_encode($r));
        self::assertGreaterThan(0, count($r));
    }
}
