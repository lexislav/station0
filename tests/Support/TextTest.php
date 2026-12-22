<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\Text;

final class TextTest extends TestCase
{
    public function testPlain(): void
    {
        self::assertSame('Hello world and more…', Text::plain('<p>Hello <b>world</b></p> and more text here', 21));
        self::assertSame('Built on Twig 3. Every page', Text::plain('Built on **Twig 3.** Every page'));
        self::assertSame('Intro One Two', Text::plain("## Intro\n\n- One\n2. Two"));
    }

    public function testFromMarkdownDropsRawHtml(): void
    {
        self::assertSame('One two three', Text::fromMarkdown("One **two**<br>three"));
        self::assertSame('', Text::fromMarkdown(" \n"));
    }

    /** Third-party plugins may still use the name from the SEO plugin. */
    public function testOldNameStillWorks(): void
    {
        self::assertSame('One two', \Station0\Plugin\Seo\Text::plain('<p>One</p>two'));
        self::assertSame('One two', \Station0\Plugin\Seo\Text::fromMarkdown('One *two*'));
        self::assertSame('&quot;a&quot;', \Station0\Plugin\Seo\Text::attr('"a"'));
    }
}
