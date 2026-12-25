<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Copy, cut and paste with real key presses in a real Firefox (skipped without
 * one): texts of tests/js/browser/paste-keys.html, the real ToastUI bundle, the
 * app's own answers of `POST /admin/paste`. Firefox empties the clipboard of a
 * `new ClipboardEvent('paste', …)`, so scripted events prove nothing here.
 */
final class PasteKeysFirefoxTest extends TestCase
{
    use BootsApp;
    use HeadlessFirefox;

    private const RICH = "## Head\n\nfirst **bold**\\\nsecond [link](https://example.com)\n\n* a\n* b\n\n| a | b |\n| --- | --- |\n| x | y |\n\nend";
    private const WEB  = '<h2>Hi</h2><p>one <b>two</b><br>three <a href="https://example.com/?utm_source=x">link</a></p><ul><li>x<ul><li>y</li></ul></li></ul>'
        . '<table><tr><th>a</th><th>b</th></tr><tr><td>1</td><td>2</td></tr></table><p>end</p>';

    private function open(): void
    {
        $this->boot([], Role::ADMIN, null, static function (TestSite $site): void {
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\nHi\n");
        });
        $this->firefox();
        $this->fox('WebDriver:Navigate', ['url' => 'file://' . dirname(__DIR__) . '/js/browser/paste-keys.html']);
    }

    /** A text called $name; $opts of make() in the page. */
    private function make(string $name, string $md, array $opts = []): void
    {
        $this->foxScript('make(...arguments)', [$name, $md, (object) $opts]);
    }

    private function press(string $name, string ...$keys): void
    {
        $this->foxScript('into(arguments[0])', [$name]);
        foreach ($keys as $key) {
            $this->foxShortcut($key);
        }
    }

    /** Pastes into $name, answers what it asks the server; its Markdown and notice. */
    private function paste(string $name, bool $shift = false): array
    {
        $this->foxScript('into(arguments[0])', [$name]);
        $this->foxShortcut('v', $shift);
        return $this->settled($name);
    }

    private function settled(string $name): array
    {
        do {
            // Browsers finish a paste after the event; a request is out as soon as .is-pasting is there.
            $asked = $this->foxScript('await wait(30); if (ASKED.length) return { url: ASKED[0].url, fields: ASKED[0].fields };'
                . 'return document.querySelector(".is-pasting") ? "busy" : null');
            if (is_array($asked)) {
                $this->foxScript('ASKED.shift().answer(arguments[0])', [$this->answer($asked['url'], $asked['fields'])]);
            }
        } while ($asked !== null);
        return $this->foxScript('return state(arguments[0])', [$name]);
    }

    private function answer(string $url, array $fields): array
    {
        if ($url === '/admin/upload') {
            return ['filename' => 'pasted-image.png'];
        }
        if ($url === '/admin/paste/import') {
            return ['images' => [['url' => 'https://cdn.example/a.jpg', 'filename' => 'a.jpg', 'src' => '/media/blog/trip/a.jpg']]];
        }
        self::assertSame('/admin/paste', $url);
        unset($fields['n'], $fields['v']);
        $res = $this->post($this->reboot(), $url, $fields, '/admin/pages/about/edit');
        self::assertSame(200, $res->getStatusCode());
        return json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Selects and copies $html as from a web page. */
    private function copyWeb(string $html): void
    {
        $this->foxScript('web(arguments[0])', [$html]);
        $this->foxShortcut('a');
        $this->foxShortcut('c');
    }

    /** The modes write lists differently: `* ` and four spaces (ToastUI), `- ` and two (the server). */
    private static function lists(string $md): string
    {
        return (string) preg_replace(['/^( *)- /m', '/ +$/m', '/^ {4}(?=\* )/m'], ['$1* ', '', '  '], $md);
    }

    public function testAWebPage(): void
    {
        $this->open();
        $this->copyWeb(self::WEB);
        $md   = "## Hi\n\none **two**\\\nthree [link](https://example.com/)\n\n* x\n  * y\n\n| a | b |\n| --- | --- |\n| 1 | 2 |\n\nend";
        $some = "Hi\n\none **two**\\\nthree [link](https://example.com/)\n\n* x\n  * y\n\na b\n\n1 2\n\nend";
        foreach ([[[], $md], [['images' => true], $md], [['base' => ''], $md], [['format' => 'basic'], $some]] as [$opts, $want]) {
            foreach (['ww', 'md'] as $mode) {
                $this->make('to', '', ['mode' => $mode] + $opts);
                $got = $this->paste('to');
                self::assertSame([$want, ''], [self::lists($got['md']), $got['notice']], $mode . json_encode($opts));
            }
        }
        $this->make('to', '', ['mode' => 'ta']);
        self::assertSame($md, self::lists($this->paste('to')['md']));

        // Without formatting; and one undo takes a paste back.
        $this->make('to', 'Before');
        self::assertStringNotContainsString('**', $this->paste('to', true)['md']);
        foreach (['ww', 'md', 'ta'] as $mode) {
            $this->make('to', 'Before', ['mode' => $mode]);
            $this->foxScript('await wait(600)');   // ToastUI undoes what happens within half a second in one step
            self::assertStringContainsString('**two**', $this->paste('to')['md'], $mode);
            $this->press('to', 'z');
            self::assertSame('Before', $this->settled('to')['md'], $mode);
        }

        // Over a selection, and into a list and a table.
        $this->copyWeb('one <b>two</b>');
        $this->make('to', 'Before');
        $this->press('to', 'a');
        $this->foxShortcut('v');
        self::assertSame('one **two**', $this->settled('to')['md']);
        $this->make('to', "* a\n* b");
        self::assertStringContainsString('one **two**', $this->paste('to')['md']);
        $this->make('to', "| a | b |\n| --- | --- |\n| x | y |");
        self::assertStringContainsString('one **two**', $this->paste('to')['md']);
        self::assertSame([], $this->foxScript('return errors'));
    }

    public function testBetweenTheTexts(): void
    {
        $this->open();
        $picture = "one **b** ![Lake](<my lake.jpg> \"T\") two\n\n![x](x.jpg)";
        foreach ([[self::RICH, []], [$picture, []], [self::RICH, ['images' => true]], [$picture, ['tools' => ['bold', 'image', 'link']]]] as [$md, $opts]) {
            $this->make('from', $md, $opts);
            $this->press('from', 'a', 'x');
            self::assertSame('', $this->settled('from')['md']);
            self::assertSame(['md' => $md, 'notice' => ''], $this->paste('from'), 'back into the same text');
            $this->make('to', '', $opts);
            self::assertSame(['md' => $md, 'notice' => ''], $this->paste('to'), 'into another text');
        }

        // Into a field that allows less.
        $this->make('from', self::RICH);
        $this->press('from', 'a', 'c');
        $this->make('to', '', ['format' => 'inline']);
        self::assertStringContainsString("Head\n\nfirst **bold**", $this->paste('to')['md']);

        // Markdown source with a picture of the page becomes one.
        $this->make('from', 'one ![Lake](lake.jpg "T") two', ['mode' => 'md']);
        $this->press('from', 'a', 'c');
        $this->make('to', '');
        self::assertSame(['md' => 'one ![Lake](lake.jpg "T") two', 'notice' => ''], $this->paste('to'));

        // From another page: its address, or left out.
        foreach (['ww', 'md', 'ta'] as $mode) {
            $this->make('from', 'one ![Lake](lake.jpg) two', ['mode' => $mode, 'base' => '/media/blog/other']);
            $this->press('from', 'a', 'c');
            $this->make('to', '', ['images' => true, 'mode' => $mode]);
            self::assertSame('one ![Lake](/media/blog/other/lake.jpg) two', $this->paste('to')['md'], $mode);
            $this->make('to', '', ['mode' => $mode === 'ta' ? 'md' : $mode]);
            $got = $this->paste('to');
            self::assertSame(['one two', 'skipped 1'], [preg_replace('/ +/', ' ', $got['md']), $got['notice']], $mode);
        }
        self::assertSame([], $this->foxScript('return errors'));
    }

    public function testPicturesOfAPaste(): void
    {
        $this->open();
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $this->copyWeb('<p>one</p><p><img alt="P" src="' . $png . '"></p><p>two</p>');
        $this->make('to', '', ['images' => true]);
        self::assertSame(['md' => "one\n\n![P](pasted-image.png)\n\ntwo", 'notice' => 'stored 1'], $this->paste('to'));

        $this->copyWeb('<p>one</p><p><img alt="A" src="https://cdn.example/a.jpg"></p><p>two</p>');
        $this->make('to', '', ['images' => true]);
        self::assertSame(['md' => "one\n\n![A](https://cdn.example/a.jpg)\n\ntwo", 'notice' => 'remote 1'], $this->paste('to'));
        $this->foxScript('act("to")');
        self::assertSame(['md' => "one\n\n![A](a.jpg)\n\ntwo", 'notice' => 'imported 1'], $this->settled('to'));

        // "Split into blocks" of an empty text block.
        $this->foxScript('make("to", "", { split: true })');
        self::assertSame(['md' => "one\n\ntwo", 'notice' => 'skipped 1'], $this->paste('to'));
        $this->foxScript('act("to")');
        self::assertSame('split 3', $this->settled('to')['notice']);
        self::assertSame(['text', 'images', 'text'], $this->foxScript('return SPLIT.map(s => s.kind)'));
        self::assertSame([], $this->foxScript('return errors'));
    }
}
