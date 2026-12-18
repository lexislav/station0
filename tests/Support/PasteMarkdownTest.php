<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Station0\Support\PasteMarkdown;

final class PasteMarkdownTest extends TestCase
{
    private static function md(string $html): string
    {
        return PasteMarkdown::convert($html)['markdown'];
    }

    /** @return iterable<string, array{string}> */
    public static function fixtures(): iterable
    {
        foreach (['word', 'gdocs', 'web', 'vscode'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('fixtures')]
    public function testClipboardSamples(string $name): void
    {
        $dir = __DIR__ . '/fixtures/paste/';
        $this->assertSame(
            rtrim((string) file_get_contents($dir . $name . '.md'), "\n"),
            self::md((string) file_get_contents($dir . $name . '.html')),
        );
    }

    public function testImageCounts(): void
    {
        $dir = __DIR__ . '/fixtures/paste/';
        $word = PasteMarkdown::convert((string) file_get_contents($dir . 'word.html'));
        $this->assertSame(1, $word['droppedImages'], 'file:// image from Word');
        $this->assertSame(0, $word['remoteImages']);

        $web = PasteMarkdown::convert((string) file_get_contents($dir . 'web.html'));
        $this->assertSame(1, $web['droppedImages'], 'data: image left in the HTML');
        $this->assertSame(1, $web['remoteImages'], 'tracking pixel is not counted');

        $docs = PasteMarkdown::convert((string) file_get_contents($dir . 'gdocs.html'));
        $this->assertSame(1, $docs['remoteImages']);
    }

    public function testStoredFilenameStaysPageLocal(): void
    {
        $r = PasteMarkdown::convert('<p>Look: <img src="pasted-image.png" alt="Chart"></p>');
        $this->assertSame('Look: ![Chart](pasted-image.png)', $r['markdown']);
        $this->assertSame(0, $r['remoteImages'] + $r['droppedImages']);
    }

    public function testEmptyAndPlain(): void
    {
        $this->assertSame('', self::md(''));
        $this->assertSame('', self::md('<p>&nbsp;</p><p><br></p><!-- x -->'));
        $this->assertSame('just text', self::md('just text'));
        $this->assertSame("one\\\ntwo", self::md('one<br>two<br>'));
    }

    public function testNoMarkupOrScriptSurvives(): void
    {
        $md = self::md('<p onclick="x()" style="color:red">Hi <span class="c1" data-x="1">there</span>'
            . '<script>alert(1)</script><img src="x.png" onerror="alert(1)"><a href=" JaVaScRiPt:alert(1)">click</a>'
            . '<a href="data:text/html;base64,PHNjcmlwdD4=">data</a><svg onload="alert(1)"><text>svg</text></svg></p>'
            . '<style>p{}</style><iframe src="https://x"></iframe><object data="x"></object>');
        $this->assertSame('Hi there![](x.png)clickdata', $md);
    }

    public function testEmphasisRunsAndWhitespace(): void
    {
        $this->assertSame('**a b** c', self::md('<b>a </b><strong>b</strong> c'));
        $this->assertSame('**bold *and italic***', self::md('<b>bold <i>and italic</i></b>'));
        $this->assertSame('**no double**', self::md('<b><b>no double</b></b>'));
        $this->assertSame('plain', self::md('<b style="font-weight: normal">plain</b>'));
        $this->assertSame('x **y** z', self::md('x<strong> y </strong>z'));
        $this->assertSame("a\u{A0}b c d", self::md("a&nbsp;b&nbsp;&nbsp;c &nbsp;d\u{AD}\u{200B}"));
    }

    public function testInlineWrapperAroundBlocks(): void
    {
        $this->assertSame("**One**\n\n**Two**", self::md('<b><p>One</p><p>Two</p></b>'));
    }

    public function testHeadingsDropRedundantBold(): void
    {
        $this->assertSame('### A *b* C\#', self::md('<h3><b>A <i>b</i> C#</b></h3>'));
    }

    public function testLinks(): void
    {
        $this->assertSame('[x](https://a.example/?b=2)', self::md('<a href="https://a.example/?utm_source=n&amp;b=2&amp;gclid=1">x</a>'));
        $this->assertSame('[mail](mailto:a@b.cz)', self::md('<a href="mailto:a@b.cz">mail</a>'));
        $this->assertSame('note [1]', str_replace('\\', '', self::md('note <a href="#_ftn1" name="_ftnref1">[1]</a>')));
        $this->assertSame('[a (b)](https://x.example/a%28b%29)', self::md('<a href="https://x.example/a(b)">a (b)</a>'));
    }

    public function testTables(): void
    {
        $this->assertSame("Only cell\n\nSecond", self::md('<table><tr><td><p>Only cell</p></td></tr><tr><td>Second</td></tr></table>'));
        $this->assertSame("| a | b |\n| --- | --- |\n| c |  |", self::md('<table><tr><th>a</th><th>b</th></tr><tr><td>c</td></tr></table>'));
    }

    public function testCodeFences(): void
    {
        $this->assertSame("````\na\n```\nb\n````", self::md("<pre>a\n```\nb</pre>"));
        $this->assertSame('`x`', self::md('<span style="font-family: Consolas">x</span>'));
    }

    public function testOrderedWordListWithStart(): void
    {
        $p = static fn (string $n, string $t): string => '<p style="mso-list:l0 level1 lfo1"><span style="mso-list:Ignore">'
            . $n . '<span>&nbsp;&nbsp;</span></span>' . $t . '</p>';
        $this->assertSame("4. d\n5. e", self::md($p('4.', 'd') . "\n" . $p('5.', 'e')));
    }

    public function testSegmentsSplitTextAndImageRuns(): void
    {
        $html = '<p>Intro <b>bold</b></p>'
            . '<p><span><img src="https://lh3.googleusercontent.com/docsz/a" alt="A [x]"></span></p>'
            . '<p><img src="b.jpg"><br><img src="https://x.example/c.png" alt="C"></p>'
            . '<figure><img src="d.png" alt="D"><figcaption>Cap <i>it</i></figcaption></figure>'
            . '<p>Mid text <img src="e.png"></p><hr>'
            . '<figure><img src="f.png"></figure><p>End</p>';
        $this->assertSame([
            ['kind' => 'text', 'markdown' => 'Intro **bold**'],
            ['kind' => 'images', 'items' => [
                ['src' => 'https://lh3.googleusercontent.com/docsz/a', 'alt' => 'A [x]', 'caption' => ''],
                ['src' => 'b.jpg', 'alt' => '', 'caption' => ''],
                ['src' => 'https://x.example/c.png', 'alt' => 'C', 'caption' => ''],
                ['src' => 'd.png', 'alt' => 'D', 'caption' => 'Cap it'],
            ]],
            // An image inside text stays there; the rule before the next images goes.
            ['kind' => 'text', 'markdown' => 'Mid text ![](e.png)'],
            ['kind' => 'images', 'items' => [['src' => 'f.png', 'alt' => '', 'caption' => '']]],
            ['kind' => 'text', 'markdown' => 'End'],
        ], PasteMarkdown::segments($html));
    }

    public function testFigureCaptionStaysAParagraphInPlainConvert(): void
    {
        $this->assertSame("![D](d.png)\n\nCap *it*", self::md('<figure><img src="d.png" alt="D"><figcaption>Cap <i>it</i></figcaption></figure>'));
        // A figure without images, or one inside a list: text as before, no markers left.
        $this->assertSame("Quote\n\nWho", self::md('<figure><p>Quote</p><figcaption>Who</figcaption></figure>'));
        $this->assertSame("- ![](a.png)\n\n  Cap", self::md('<ul><li><figure><img src="a.png"><figcaption>Cap</figcaption></figure></li></ul>'));
    }

    public function testSegmentsOfTextOnlyOrLinkedImages(): void
    {
        $this->assertSame([['kind' => 'text', 'markdown' => "# T\n\nx"]], PasteMarkdown::segments('<h1>T</h1><p>x</p>'));
        $this->assertSame([['kind' => 'text', 'markdown' => '[![](a.png)](https://x.example/)']],
            PasteMarkdown::segments('<p><a href="https://x.example/"><img src="a.png"></a></p>'), 'a linked image is not split off');
        $this->assertSame([], PasteMarkdown::segments(''));
        $result = PasteMarkdown::convert('<p>a</p><p><img src="x.png"></p>', true);
        $this->assertSame("a\n\n![](x.png)", $result['markdown']);
        $this->assertCount(2, $result['segments']);
        $this->assertArrayNotHasKey('segments', PasteMarkdown::convert('<p>a</p>'));
    }
}
