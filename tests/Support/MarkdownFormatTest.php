<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;
use PHPUnit\Framework\TestCase;
use Station0\Support\MarkdownFormat;

final class MarkdownFormatTest extends TestCase
{
    private const ALL = <<<'MD'
        # Heading *one*

        Text with **bold**, _italic_, ~~gone~~, [a link](https://example.com), `code` and ![pic](pic.jpg).

        [![only](a.jpg)](https://example.com)

        ![alone](b.jpg)

        - item **one**
        - item two
          1. nested

        > quoted

        - [ ] task

        ```
        line 1
        line 2
        ```

        | A | B |
        |---|---|
        | 1 | 2 |

        ---

        <div>raw</div>
        MD;

    private static function html(string $markdown, string $format): string
    {
        $env = new Environment(['html_input' => 'escape', 'allow_unsafe_links' => false]);
        $env->addExtension(new CommonMarkCoreExtension());
        $env->addExtension(new GithubFlavoredMarkdownExtension());
        $doc = (new MarkdownParser($env))->parse($markdown);
        MarkdownFormat::restrict($doc, $format);
        return (string) (new HtmlRenderer($env))->renderDocument($doc);
    }

    public function testNormalize(): void
    {
        self::assertSame('full', MarkdownFormat::normalize(null));
        self::assertSame('full', MarkdownFormat::normalize('nonsense'));
        self::assertSame('full', MarkdownFormat::normalize(['inline']));
        self::assertSame('inline', MarkdownFormat::normalize(' Inline '));
        self::assertSame('basic', MarkdownFormat::of(['type' => 'markdown', 'format' => 'basic']));
        self::assertSame('full', MarkdownFormat::of(['type' => 'markdown']));
        self::assertFalse(MarkdownFormat::allowsImages(['type' => 'markdown']), 'no images by default');
        self::assertTrue(MarkdownFormat::allowsImages(['type' => 'markdown', 'images' => true]));
        self::assertTrue(MarkdownFormat::allowsImages(['type' => 'markdown', 'format' => 'full', 'images' => 'yes']));
        self::assertFalse(MarkdownFormat::allowsImages(['type' => 'markdown', 'format' => 'basic', 'images' => true]));
    }

    public function testFullChangesNothing(): void
    {
        $html = self::html(self::ALL, 'full');
        foreach (['<h1>', '<img', '<ul>', '<ol>', '<blockquote>', '<pre>', '<table>', '<hr', 'type="checkbox"', '<code>'] as $tag) {
            self::assertStringContainsString($tag, $html, $tag);
        }
    }

    public function testFullWithoutImagesDropsOnlyImages(): void
    {
        $doc = self::html(self::ALL, 'full-noimg');
        self::assertStringContainsString('<img', $doc, 'an unknown format renders everything');

        $env = new Environment(['html_input' => 'escape', 'allow_unsafe_links' => false]);
        $env->addExtension(new CommonMarkCoreExtension());
        $env->addExtension(new GithubFlavoredMarkdownExtension());
        $d = (new MarkdownParser($env))->parse(self::ALL);
        MarkdownFormat::restrict($d, 'full', false);
        $html = (string) (new HtmlRenderer($env))->renderDocument($d);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<a href="https://example.com"></a>', $html);
        foreach (['<h1>', '<ul>', '<blockquote>', '<pre>', '<table>', '<hr'] as $tag) {
            self::assertStringContainsString($tag, $html, $tag);
        }
    }

    public function testInlineKeepsTheTextOnly(): void
    {
        $html = self::html(self::ALL, 'inline');
        foreach (['<h1', '<img', '<ul', '<ol', '<li', '<blockquote', '<pre', '<table', '<hr', 'checkbox'] as $tag) {
            self::assertStringNotContainsString($tag, $html, $tag);
        }
        self::assertStringContainsString('<p>Heading <em>one</em></p>', $html);
        self::assertStringContainsString('Text with <strong>bold</strong>, <em>italic</em>, <del>gone</del>, <a href="https://example.com">a link</a>, <code>code</code> and .</p>', $html);
        self::assertSame(1, substr_count($html, '<code'), 'inline code stays (0.43.1), a code block does not');
        self::assertStringNotContainsString('<a href="https://example.com"></a>', $html, 'a link around an image only goes');
        self::assertStringNotContainsString('<p></p>', $html, 'a paragraph with an image only goes');
        self::assertStringContainsString('<p>item <strong>one</strong></p>', $html);
        self::assertStringContainsString('<p>item two</p>', $html);
        self::assertStringContainsString('<p>nested</p>', $html);
        self::assertStringContainsString('<p>quoted</p>', $html);
        self::assertStringContainsString('<p>task</p>', $html);
        self::assertStringContainsString("<p>line 1<br />\nline 2</p>", $html);
        self::assertStringContainsString('<p>A B</p>', $html);
        self::assertStringContainsString('<p>1 2</p>', $html);
        self::assertStringContainsString('<p>&lt;div&gt;raw&lt;/div&gt;</p>', $html, 'raw HTML stays escaped text');
    }

    public function testBasicKeepsListsAndQuotes(): void
    {
        $html = self::html(self::ALL, 'basic');
        foreach (['<h1', '<img', '<pre', '<table', '<hr', 'checkbox'] as $tag) {
            self::assertStringNotContainsString($tag, $html, $tag);
        }
        self::assertStringContainsString('<code>code</code>', $html, 'inline code stays (0.43.1)');
        self::assertSame(1, substr_count($html, '<code'), 'a code block does not');
        self::assertStringContainsString('<p>Heading <em>one</em></p>', $html);
        self::assertStringContainsString("<ul>\n<li>item <strong>one</strong></li>", $html, 'tight list stays tight');
        self::assertStringContainsString("<ol>\n<li>nested</li>", $html);
        self::assertStringContainsString("<blockquote>\n<p>quoted</p>", $html);
        self::assertStringContainsString('<li>task</li>', $html);
    }

    public function testHeadingInsideAListItemInBasic(): void
    {
        self::assertSame("<ul>\n<li>Title</li>\n</ul>\n", self::html("- # Title", 'basic'));
        self::assertSame("<ul>\n<li>\n<p>Title</p>\n<p>text</p>\n</li>\n</ul>\n", self::html("- # Title\n\n  text", 'basic'));
    }
}
