<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Clean paste through the app: `POST /admin/paste` (clipboard HTML → Markdown
 * + safe HTML for ToastUI's WYSIWYG mode) and the editors loading paste.js.
 */
final class PasteAppTest extends TestCase
{
    use BootsApp;

    private static function prepare(TestSite $site): void
    {
        $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\nHello.\n");
        $site->write('site/content/collections/news/chair/item.txt', "Title: Chair\nStatus: published\n---\nBody.\n");
    }

    public function testConvertsClipboardHtml(): void
    {
        $app = $this->boot([], Role::EDITOR, null, self::prepare(...));
        $res = $this->post($app, '/admin/paste', [
            'html' => '<b style="font-weight:normal" id="docs-internal-guid-1"><h2><span style="font-weight:700">Hi</span></h2>'
                . '<p><span style="font-weight:700">bold</span> <a href="javascript:alert(1)" onclick="x()">x</a>'
                . '<img src="https://cdn.example.com/a.jpg" onerror="alert(1)"></p><script>alert(1)</script></b>',
        ], '/admin/pages/about/edit');

        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        $data = json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame("## Hi\n\n**bold** x![](https://cdn.example.com/a.jpg)", $data['markdown']);
        self::assertSame(1, $data['remoteImages']);
        self::assertSame(0, $data['droppedImages']);
        self::assertStringContainsString('<h2>Hi</h2>', $data['html']);
        self::assertStringContainsString('<strong>bold</strong>', $data['html']);
        foreach (['script', 'onclick', 'onerror', 'javascript:', 'style='] as $bad) {
            self::assertStringNotContainsString($bad, $data['html']);
        }
    }

    public function testAFieldFormatDropsWhatItDoesNotAllow(): void
    {
        $app  = $this->boot([], Role::EDITOR, null, self::prepare(...));
        $html = '<h2>Hi <em>there</em></h2><p><b>bold</b> <a href="https://example.com/">link</a> <code>c</code>'
            . '<img src="https://cdn.example.com/a.jpg"><img src="team.jpg"></p><ul><li>one</li><li>two</li></ul>'
            . '<table><tr><td>A</td><td>B</td></tr></table><hr>' . "<pre>x\ny</pre>";

        $inline = json_decode((string) $this->post($app, '/admin/paste', ['html' => $html, 'format' => 'inline'],
            '/admin/pages/about/edit')->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame("Hi *there*\n\n**bold** [link](https://example.com/) `c`\n\none\n\ntwo\n\nA B\n\nx\\\ny", $inline['markdown']);
        self::assertSame(2, $inline['skippedImages']);
        self::assertSame(0, $inline['remoteImages']);
        self::assertStringNotContainsString('<h2', $inline['html']);
        self::assertStringNotContainsString('<img', $inline['html']);

        $basic = json_decode((string) $this->post($this->reboot(), '/admin/paste', ['html' => $html, 'format' => 'basic'],
            '/admin/pages/about/edit')->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString("- one\n- two", $basic['markdown']);
        self::assertStringStartsWith('Hi *there*', $basic['markdown']);

        $full = json_decode((string) $this->post($this->reboot(), '/admin/paste', ['html' => $html, 'format' => 'nonsense'],
            '/admin/pages/about/edit')->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('## Hi', $full['markdown'], 'unknown format = full');
        self::assertSame(0, $full['skippedImages'], 'no `images: 0` = a text block, images kept');
        self::assertSame(1, $full['remoteImages']);

        $noImages = json_decode((string) $this->post($this->reboot(), '/admin/paste', ['html' => $html, 'format' => 'full', 'images' => '0'],
            '/admin/pages/about/edit')->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('## Hi', $noImages['markdown'], 'full keeps headings');
        self::assertStringContainsString('| A | B |', $noImages['markdown']);
        self::assertStringNotContainsString('![', $noImages['markdown']);
        self::assertSame(2, $noImages['skippedImages']);
        self::assertSame(0, $noImages['remoteImages']);
    }

    public function testNeedsAdminSignInAndCsrf(): void
    {
        $app = $this->boot([], null, null, self::prepare(...));
        $res = $this->post($app, '/admin/paste', ['html' => '<p>x</p>'], '/admin/login');
        self::assertSame(302, $res->getStatusCode());

        $app = $this->boot([], Role::ADMIN, null, self::prepare(...));
        $req = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/paste')
            ->withParsedBody(['html' => '<p>x</p>']);
        self::assertNotSame(200, $app->handle($req)->getStatusCode(), 'no CSRF token');
    }

    public function testEditorsLoadPasteScript(): void
    {
        $app  = $this->boot([], Role::ADMIN, null, self::prepare(...));
        $page = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        self::assertMatchesRegularExpression('#/admin/assets/paste\.js\?v=#', $page);
        self::assertStringContainsString('Station0Paste.editor(', $page);

        $item = (string) $this->get($app, '/admin/collections/news/chair/edit')->getBody();
        self::assertStringContainsString('Station0Paste.textarea(', $item);
        self::assertStringContainsString('"itemSlug":"chair"', $item);

        $new = (string) $this->get($app, '/admin/collections/news/new')->getBody();
        self::assertStringContainsString('upload: null', $new);

        $js = $this->get($app, '/admin/assets/paste.js');
        self::assertSame(200, $js->getStatusCode());
        self::assertStringContainsString('window.Station0Paste', (string) $js->getBody());
    }
}
