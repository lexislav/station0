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

    public function testToolsNarrowThePaste(): void
    {
        $app  = $this->boot([], Role::EDITOR, null, self::prepare(...));
        $html = '<h2>Hi</h2><p><b>bold</b> <i>it</i> <s>gone</s> <code>c</code> <a href="https://example.com/">link</a>'
            . '<img src="https://cdn.example.com/a.jpg"></p><table><tr><td>A</td><td>B</td></tr></table>';

        $perex = json_decode((string) $this->post($app, '/admin/paste',
            ['html' => $html, 'format' => 'inline', 'images' => '0', 'tools' => 'bold italic link'],
            '/admin/pages/about/edit')->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame("Hi\n\n**bold** *it* gone c [link](https://example.com/)\n\nA B", $perex['markdown']);
        self::assertSame(1, $perex['skippedImages']);

        // A text block with tools and images: images stay, the rest narrows.
        $text = json_decode((string) $this->post($this->reboot(), '/admin/paste',
            ['html' => $html, 'format' => 'full', 'images' => '1', 'tools' => 'heading bold image'],
            '/admin/pages/about/edit')->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringStartsWith("## Hi\n\n**bold** it gone c link![](https://cdn.example.com/a.jpg)", $text['markdown']);
        self::assertSame(0, $text['skippedImages']);
        self::assertSame(1, $text['remoteImages']);
        self::assertStringEndsWith("A B", $text['markdown']);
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
        // Text blocks and markdown fields: the shared editor (markdown-field.js) wires paste.
        self::assertStringContainsString('paste: pasteOpts,', $page);
        self::assertStringContainsString('/admin/assets/markdown-field.js?v=', $page);
        self::assertStringContainsString('Station0Paste.editor(', (string) $this->get($app, '/admin/assets/markdown-field.js')->getBody());

        $item = (string) $this->get($app, '/admin/collections/news/chair/edit')->getBody();
        self::assertStringContainsString('Station0Paste.textarea(', $item);
        self::assertStringContainsString('"itemSlug":"chair"', $item);

        $new = (string) $this->get($app, '/admin/collections/news/new')->getBody();
        self::assertStringContainsString('upload: null', $new);

        $js = $this->get($app, '/admin/assets/paste.js');
        self::assertSame(200, $js->getStatusCode());
        self::assertStringContainsString('window.Station0Paste', (string) $js->getBody());
    }

    private static function blocks(TestSite $site): void
    {
        self::prepare($site);
        $site->write('site/templates/blocks/text/schema.yaml', "label: Text\nfields:\n  body: { type: textarea }\n");
        $site->write('site/templates/blocks/gallery/schema.yaml', "label: Gallery\npaste: images\nfields:\n"
            . "  columns: { type: number }\n  images:\n    type: list\n    item:\n      src: { type: image }\n"
            . "      caption: { type: text }\n      alt: { type: text }\n");
        $site->write('site/templates/blocks/figure/schema.yaml', "label: Figure\npaste: { images: photo, caption: note }\nfields:\n"
            . "  photo: { type: image }\n  note: { type: text }\n");
        $site->write('site/templates/blocks/quote/schema.yaml', "label: Quote\nfields:\n  text: { type: text }\n");
    }

    /** @return list<array<string, mixed>> the `pasteTargets` of an edit form */
    private static function targets(string $html): array
    {
        self::assertMatchesRegularExpression('/const pasteTargets = (\[.*?\]);/', $html);
        preg_match('/const pasteTargets = (\[.*?\]);/', $html, $m);
        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function testPasteTargetsFollowThePalette(): void
    {
        $app = $this->boot([], Role::EDITOR, null, self::blocks(...));
        self::assertSame([
            ['type' => 'figure', 'list' => null, 'src' => 'photo', 'alt' => null, 'caption' => 'note'],
            ['type' => 'gallery', 'list' => 'images', 'src' => 'src', 'alt' => 'alt', 'caption' => 'caption'],
        ], self::targets((string) $this->get($app, '/admin/pages/about/edit')->getBody()));

        $site = $this->site;
        $site->write('site/templates/page.blocks.yaml', "allowedBlocks: [text, gallery, quote]\n");
        self::assertSame(['gallery'], array_column(self::targets((string) $this->get($this->reboot(Role::EDITOR), '/admin/pages/about/edit')->getBody()), 'type'),
            'only allowed blocks');

        $site->write('site/templates/page.blocks.yaml', "allowedBlocks: [gallery, quote]\n");
        self::assertSame([], self::targets((string) $this->get($this->reboot(Role::EDITOR), '/admin/pages/about/edit')->getBody()),
            'no text block in the palette, no split');
    }

    public function testPasteTargetsOffOnALockedTranslation(): void
    {
        $app = $this->boot([], Role::EDITOR, null, function (TestSite $site): void {
            self::blocks($site);
            $site->configure(['languages' => ['cs' => ['label' => 'Čeština'], 'en' => ['label' => 'English']]]);
            $site->write('site/templates/blocks/gallery/schema.yaml', "label: Gallery\npaste: images\nfields:\n"
                . "  images:\n    type: list\n    item:\n      src: { type: image, translate: false }\n      alt: { type: text }\n");
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n- type: gallery\n  images:\n    - src: a.jpg\n      alt: A\n");
        });
        self::assertNotSame([], self::targets((string) $this->get($app, '/admin/pages/about/edit')->getBody()));
        self::assertSame([], self::targets((string) $this->get($app, '/admin/pages/about/edit?lang=en')->getBody()), 'structure locked');
    }

    public function testSegmentsKeepImagesForATextBlockWithoutImages(): void
    {
        $app  = $this->boot([], Role::EDITOR, null, self::prepare(...));
        $html = '<h2>Title</h2><p>Text <img src="https://cdn.example.com/in.jpg"></p>'
            . '<p><img src="https://cdn.example.com/a.jpg" alt="A"></p><p>More</p>';
        $data = json_decode((string) $this->post($app, '/admin/paste', ['html' => $html, 'format' => 'full', 'images' => '0', 'segments' => '1'],
            '/admin/pages/about/edit')->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame("## Title\n\nText\n\nMore", $data['markdown']);
        self::assertSame([
            ['kind' => 'text', 'markdown' => "## Title\n\nText"],
            ['kind' => 'images', 'items' => [['src' => 'https://cdn.example.com/a.jpg', 'alt' => 'A', 'caption' => '']]],
            ['kind' => 'text', 'markdown' => 'More'],
        ], $data['segments']);
        self::assertArrayNotHasKey('segments', json_decode((string) $this->post($this->reboot(Role::EDITOR), '/admin/paste', ['html' => $html],
            '/admin/pages/about/edit')->getBody(), true, flags: JSON_THROW_ON_ERROR));
    }

    private const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1f\x15\xc4\x89\0\0\0\rIDATx\x9cc\xf8\x0f\0\0\x01\x01\0\x05\x18\xd8N\0\0\0\0IEND\xaeB`\x82";

    /** A fetcher on fake DNS + HTTP for the app's import route. */
    private function fakeFetcher(): void
    {
        $responses = [
            'https://lh3.googleusercontent.com/docsz/abc' => ['status' => 200, 'headers' => [], 'body' => self::PNG],
            'https://cdn.example/redirect'                => ['status' => 302, 'headers' => ['location' => 'http://10.0.0.1/x.png'], 'body' => ''],
            'https://cdn.example/page'                    => ['status' => 200, 'headers' => [], 'body' => '<html>no</html>'],
        ];
        $this->container->set('paste.fetcher', \DI\value(fn (int $max): \Station0\Service\RemoteImageFetcher => new \Station0\Service\RemoteImageFetcher(
            $max,
            fn (string $host): array => ['lh3.googleusercontent.com' => ['142.250.1.1'], 'cdn.example' => ['93.184.216.34']][$host] ?? [],
            fn (string $url): array => $responses[$url] ?? ['status' => 404, 'headers' => [], 'body' => ''],
        )));
    }

    public function testImportStoresRemoteImagesNextToThePage(): void
    {
        $app = $this->boot([], Role::EDITOR, null, self::prepare(...));
        $this->fakeFetcher();
        $res = $this->post($app, '/admin/paste/import', ['pagePath' => '/about', 'urls' => [
            'https://lh3.googleusercontent.com/docsz/abc', 'https://cdn.example/redirect', 'https://cdn.example/page', 'http://127.0.0.1/a.png',
        ]], '/admin/pages/about/edit');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $images = json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR)['images'];
        self::assertSame('pasted-image.png', $images[0]['filename']);
        self::assertSame('/media/about/pasted-image.png', $images[0]['src']);
        self::assertFileExists($this->site->config()['paths']['content'] . '/pages/about/pasted-image.png');
        self::assertStringContainsString('Address not allowed', $images[1]['error'], 'redirect to a private address');
        self::assertSame('Not an image', $images[2]['error']);
        self::assertStringContainsString('Address not allowed', $images[3]['error']);
        self::assertCount(1, glob($this->site->config()['paths']['content'] . '/pages/about/*.png'));
    }

    public function testImportOfACollectionItemAndRefusals(): void
    {
        $app = $this->boot([], Role::EDITOR, null, self::prepare(...));
        $this->fakeFetcher();
        $res = $this->post($app, '/admin/paste/import', ['collectionName' => 'news', 'itemSlug' => 'chair',
            'urls' => ['https://lh3.googleusercontent.com/docsz/abc']], '/admin/collections/news/chair/edit');
        $images = json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR)['images'];
        self::assertSame('/media/_collections/news/chair/pasted-image.png', $images[0]['src']);

        self::assertSame(422, $this->post($this->reboot(Role::EDITOR), '/admin/paste/import', ['urls' => ['https://a.example/x.png']],
            '/admin/pages/about/edit')->getStatusCode(), 'no target (unsaved page)');
        self::assertSame(422, $this->post($this->reboot(Role::EDITOR), '/admin/paste/import', ['pagePath' => '/about'],
            '/admin/pages/about/edit')->getStatusCode(), 'no URLs');
    }

    public function testImportAnswersForAUrlThatIsNotUtf8(): void
    {
        $app = $this->boot([], Role::EDITOR, null, self::prepare(...));
        $this->fakeFetcher();
        $res = $this->post($app, '/admin/paste/import', ['pagePath' => '/about', 'urls' => ["ftp://a.example/caf\xe9.png"]],
            '/admin/pages/about/edit');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('application/json', $res->getHeaderLine('Content-Type'));
        $data = json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame("ftp://a.example/caf\u{FFFD}.png", $data['images'][0]['url']);
        self::assertNotSame('', $data['images'][0]['error']);
    }

    public function testImportCanBeTurnedOff(): void
    {
        $app = $this->boot([], Role::EDITOR, null, function (TestSite $site): void {
            self::prepare($site);
            $site->configure(['admin' => ['pasteImport' => false]]);
        });
        self::assertStringContainsString('import: false', (string) $this->get($app, '/admin/pages/about/edit')->getBody());
        self::assertSame(404, $this->post($this->reboot(Role::EDITOR), '/admin/paste/import', ['pagePath' => '/about', 'urls' => ['https://a.example/x.png']],
            '/admin/pages/about/edit')->getStatusCode());
        self::assertStringContainsString('import: true', (string) $this->get($this->boot([], Role::EDITOR, null, self::prepare(...)), '/admin/pages/about/edit')->getBody());
    }
}
