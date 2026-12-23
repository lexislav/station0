<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;
use Station0\Controller\AssetController;
use Station0\Service\UploadChunks;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Per-field upload limits (`max_size`, `accept` — UploadRules), chunked
 * uploads (UploadChunks via UploadController) and Range requests on /media.
 * Sizes are in kB so the tests stay fast; the code paths are the same.
 */
final class LargeUploadsAppTest extends TestCase
{
    use BootsApp;

    private string $csrfName = '';
    private string $csrfValue = '';

    private function app(?\Closure $more = null, int $role = Role::EDITOR): App
    {
        $app = $this->boot([], $role, null, function (TestSite $site) use ($more): void {
            $site->configure(['media' => ['maxSize' => '2KB', 'maxImageSize' => '1KB']]);
            $site->write('site/templates/page.blocks.yaml', <<<'YAML'
                allowedBlocks: [video, text]
                fields:
                  clip: { type: file, label: Clip, max_size: 3KB, accept: [mp4, webm] }
                  logo: { type: image, label: Logo }
                  downloads:
                    type: list
                    label: Downloads
                    item:
                      file: { type: file, label: File, max_size: 5KB }
                YAML);
            @mkdir($site->dir . '/site/templates/blocks/video', 0775, true);
            $site->write('site/templates/blocks/video/schema.yaml', "label: Video\nfields:\n  src: { type: file, label: Video, max_size: 4KB }\n");
            $site->write('site/templates/blocks/video/template.twig', '<video src="{{ block.src }}"></video>');
            @mkdir($site->dir . '/site/templates/blocks/big', 0775, true);
            $site->write('site/templates/blocks/big/schema.yaml', "label: Big\nfields:\n  src: { type: file, label: Big, max_size: 100KB }\n");
            $site->write('site/templates/blocks/big/template.twig', '{{ block.src }}');
            $site->write('site/content/collections/products/_collection.yaml', <<<'YAML'
                label: Products
                fields:
                  photo: { type: image, label: Photo, max_size: 3KB }
                  manual: { type: file, label: Manual, max_size: 4KB, accept: pdf }
                YAML);
            if ($more !== null) {
                $more($site);
            }
        });
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        preg_match('/name="csrf_name" value="([^"]+)"/', $html, $n);
        preg_match('/name="csrf_value" value="([^"]+)"/', $html, $v);
        $this->csrfName  = $n[1] ?? '';
        $this->csrfValue = $v[1] ?? '';
        return $app;
    }

    private function upload(App $app, array $data, array $files = [], string $url = '/admin/upload'): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', $url)
            ->withParsedBody($data + ['csrf_name' => $this->csrfName, 'csrf_value' => $this->csrfValue])
            ->withUploadedFiles($files);
        return $app->handle($request);
    }

    private function file(string $name, string $bytes): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 's0up');
        file_put_contents($tmp, $bytes);
        return new UploadedFile($tmp, $name, null, strlen($bytes), UPLOAD_ERR_OK);
    }

    private static function mp4(int $size): string
    {
        // ftyp box — enough for mime_content_type() to say video/mp4.
        $head = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom";
        return $head . str_repeat("\x00", $size - strlen($head));
    }

    private function json(ResponseInterface $res): array
    {
        return (array) json_decode((string) $res->getBody(), true);
    }

    private function pageFile(string $name): string
    {
        return $this->site->dir . '/site/content/pages/about/' . $name;
    }

    public function testAFieldsOwnLimitAppliesOnlyToUploadsNamingIt(): void
    {
        $app = $this->app();

        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'page.clip'], ['file' => $this->file('clip.mp4', self::mp4(2500))]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('clip.mp4', $this->json($res)['filename']);
        self::assertFileExists($this->pageFile('clip.mp4'));

        // Without the field the site-wide 2 kB cap applies.
        $res = $this->upload($app, ['pagePath' => '/about'], ['file' => $this->file('other.mp4', self::mp4(2500))]);
        self::assertSame(413, $res->getStatusCode());
        self::assertStringContainsString('max 2 kB for documents', $this->json($res)['error']);

        // Above the field's own 3 kB.
        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'page.clip'], ['file' => $this->file('long.mp4', self::mp4(3500))]);
        self::assertSame(413, $res->getStatusCode());
        self::assertStringContainsString('max 3 kB for this field', $this->json($res)['error']);
    }

    public function testARefusalNamingInvalidUtf8IsStillJson(): void
    {
        $res = $this->upload($this->app(), ['pagePath' => '/about'], ["caf\xe9" => $this->file('a.png', 'x')]);
        self::assertSame(400, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('application/json', $res->getHeaderLine('Content-Type'));
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        self::assertSame("No file field in request (got: caf\u{FFFD})", $this->json($res)['error']);
    }

    public function testAcceptAndKindOfTheFieldAreEnforced(): void
    {
        $app = $this->app();

        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'page.clip'], ['file' => $this->file('a.zip', "PK\x03\x04" . str_repeat("\0", 100))]);
        self::assertSame(415, $res->getStatusCode());
        self::assertStringContainsString('allowed: .mp4, .webm', $this->json($res)['error']);

        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'page.logo'], ['file' => $this->file('a.pdf', "%PDF-1.4\n%%EOF\n")]);
        self::assertSame(415, $res->getStatusCode());
        self::assertStringContainsString('takes images', $this->json($res)['error']);
        self::assertFileDoesNotExist($this->pageFile('a.pdf'));
    }

    public function testListSubFieldsAndBlockFieldsResolve(): void
    {
        $app = $this->app();

        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'page.downloads.file'], ['file' => $this->file('big.zip', "PK\x03\x04" . str_repeat("\0", 4500))]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());

        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'block.video.src'], ['file' => $this->file('v.mp4', self::mp4(3500))]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());

        // A block type the template does not allow gives no own limit.
        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'block.big.src'], ['file' => $this->file('b.mp4', self::mp4(3500))]);
        self::assertSame(413, $res->getStatusCode());

        // Unknown field ⇒ defaults, never more.
        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'page.nope'], ['file' => $this->file('c.mp4', self::mp4(2500))]);
        self::assertSame(413, $res->getStatusCode());
    }

    public function testChunkedUploadIsAssembledCheckedAndCleanedUp(): void
    {
        $app   = $this->app();
        $bytes = self::mp4(2900);
        $base  = ['pagePath' => '/about', 'field' => 'page.clip', 'total' => strlen($bytes), 'name' => 'Big Clip.mp4'];

        $res = $this->upload($app, $base + ['upload' => '', 'offset' => 0], ['chunk' => $this->file('blob', substr($bytes, 0, 1000))]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $first = $this->json($res);
        self::assertSame(1000, $first['received']);
        $id = $first['upload'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $id);

        // Out of order (a lost request): the server says where it stands.
        $res = $this->upload($app, $base + ['upload' => $id, 'offset' => 2000], ['chunk' => $this->file('blob', substr($bytes, 2000))]);
        self::assertSame(409, $res->getStatusCode());
        self::assertSame(1000, $this->json($res)['received']);

        // Same upload id for another target: unknown.
        $res = $this->upload($app, ['field' => 'page.logo'] + $base + ['upload' => $id, 'offset' => 1000], ['chunk' => $this->file('blob', substr($bytes, 1000, 1000))]);
        self::assertSame(404, $res->getStatusCode());

        $res = $this->upload($app, $base + ['upload' => $id, 'offset' => 1000], ['chunk' => $this->file('blob', substr($bytes, 1000, 1000))]);
        self::assertSame(2000, $this->json($res)['received']);
        $res = $this->upload($app, $base + ['upload' => $id, 'offset' => 2000], ['chunk' => $this->file('blob', substr($bytes, 2000))]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $done = $this->json($res);
        self::assertSame('big-clip.mp4', $done['filename']);
        self::assertSame('/media/about/big-clip.mp4', $done['url']);
        self::assertSame($bytes, file_get_contents($this->pageFile('big-clip.mp4')));
        self::assertDirectoryDoesNotExist($this->site->dir . '/writable/cache/upload-chunks/' . $id);
    }

    public function testChunkedUploadRefusedUpFrontAndAfterAssembly(): void
    {
        $app = $this->app();

        // Announced size above the field's limit: refused on the first chunk.
        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'page.clip', 'upload' => '', 'offset' => 0, 'total' => 5000, 'name' => 'x.mp4'],
            ['chunk' => $this->file('blob', str_repeat('a', 1000))]);
        self::assertSame(413, $res->getStatusCode());
        self::assertSame(3 * 1024, $this->json($res)['max']);

        // Assembled but the wrong type: the usual checks, then nothing is left behind.
        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'page.clip', 'upload' => '', 'offset' => 0, 'total' => 1500, 'name' => 'x.zip'],
            ['chunk' => $this->file('blob', "PK\x03\x04" . str_repeat("\0", 1496))]);
        self::assertSame(415, $res->getStatusCode());
        self::assertSame([], glob($this->site->dir . '/writable/cache/upload-chunks/*'));
    }

    public function testCancelDropsTheStartedUpload(): void
    {
        $app = $this->app();
        $res = $this->upload($app, ['pagePath' => '/about', 'field' => 'page.clip', 'upload' => '', 'offset' => 0, 'total' => 2500, 'name' => 'x.mp4'],
            ['chunk' => $this->file('blob', substr(self::mp4(2500), 0, 1000))]);
        $id = $this->json($res)['upload'];
        self::assertDirectoryExists($this->site->dir . '/writable/cache/upload-chunks/' . $id);

        $res = $this->upload($app, ['pagePath' => '/about', 'cancel' => '1', 'upload' => $id]);
        self::assertSame(200, $res->getStatusCode());
        self::assertDirectoryDoesNotExist($this->site->dir . '/writable/cache/upload-chunks/' . $id);
    }

    public function testEveryChunkChecksPageAccess(): void
    {
        $app = $this->app(function (TestSite $site): void {
            $site->write('site/content/pages/quiet/page.txt', "Title: Quiet\nStatus: published\nRoles: chief-editor\n---\nQuiet\n");
        });
        $res = $this->upload($app, ['pagePath' => '/quiet', 'upload' => '', 'offset' => 0, 'total' => 1500, 'name' => 'x.mp4'],
            ['chunk' => $this->file('blob', str_repeat('a', 1000))]);
        self::assertSame(403, $res->getStatusCode());
        self::assertSame([], glob($this->site->dir . '/writable/cache/upload-chunks/*') ?: []);
    }

    public function testCollectionFieldsHaveTheirOwnLimits(): void
    {
        $app = $this->app();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        $big = $png . str_repeat("\0", 2000); // still sniffed as PNG, above the 1 kB image default

        $res = $this->upload($app, ['collectionName' => 'products', 'itemSlug' => 'chair'], ['file' => $this->file('p.png', $big)], '/admin/upload-collection');
        self::assertSame(413, $res->getStatusCode());

        $res = $this->upload($app, ['collectionName' => 'products', 'itemSlug' => 'chair', 'field' => 'item.photo'], ['file' => $this->file('p.png', $big)], '/admin/upload-collection');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());

        $res = $this->upload($app, ['collectionName' => 'products', 'itemSlug' => 'chair', 'field' => 'item.manual'], ['file' => $this->file('m.zip', "PK\x03\x04")], '/admin/upload-collection');
        self::assertSame(415, $res->getStatusCode());

        $res = $this->upload($app, ['collectionName' => 'products', 'itemSlug' => 'chair', 'field' => 'item.manual'],
            ['file' => $this->file('manual.pdf', "%PDF-1.4\n" . str_repeat('x', 3000))], '/admin/upload-collection');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertFileExists($this->site->dir . '/site/content/collections/products/chair/manual.pdf');
    }

    public function testFormsShowTheLimitAndNameTheField(): void
    {
        $app  = $this->app(function (TestSite $site): void {
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n- type: video\n  src: ''\n");
        });
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        self::assertStringContainsString('data-upload-field="page.clip"', $html);
        self::assertStringContainsString('accept=".mp4,.webm"', $html);
        self::assertStringContainsString("Max. 3\u{A0}kB · .mp4, .webm", $html);
        // The empty field's placeholder names the first accepted type, not a PDF.
        self::assertMatchesRegularExpression('/data-field="clip"\s+value=""\s+placeholder="file\.mp4"/', $html);
        self::assertStringContainsString('data-upload-field="page.logo"', $html);
        self::assertStringContainsString("Max. 1\u{A0}kB", $html);
        self::assertStringContainsString('data-upload-field="page.downloads"', $html);
        self::assertStringContainsString('data-upload-field="block.video.src"', $html);
        self::assertStringContainsString('/assets/upload.js', $html);
        self::assertStringContainsString('"chunkSize":', $html);
        // The list's JSON carries the sub-field's limit for rows built in the browser.
        self::assertStringContainsString('&quot;maxLabel&quot;&#x3A;&quot;5&#x5C;u00a0kB&quot;', $html);

        $html = (string) $this->get($app, '/admin/collections/products/chair/edit')->getBody();
        self::assertStringContainsString('data-upload-field="item.photo"', $html);
        self::assertStringContainsString('data-upload-field="item.manual"', $html);
        self::assertStringContainsString("Max. 4\u{A0}kB · .pdf", $html);
        self::assertStringContainsString('placeholder="file.pdf"', $html);
    }

    public function testMediaAnswersRangeRequests(): void
    {
        $app = $this->app();
        $bytes = self::mp4(2000);
        file_put_contents($this->pageFile('v.mp4'), $bytes);

        $full = $this->get($app, '/media/about/v.mp4');
        self::assertSame(200, $full->getStatusCode());
        self::assertSame('bytes', $full->getHeaderLine('Accept-Ranges'));
        self::assertSame('2000', $full->getHeaderLine('Content-Length'));
        self::assertSame('', $full->getHeaderLine('Content-Disposition'), 'video plays inline');
        self::assertSame($bytes, (string) $full->getBody());

        $part = $this->get($app, '/media/about/v.mp4', ['Range' => 'bytes=100-199']);
        self::assertSame(206, $part->getStatusCode());
        self::assertSame('bytes 100-199/2000', $part->getHeaderLine('Content-Range'));
        self::assertSame('100', $part->getHeaderLine('Content-Length'));
        self::assertSame(substr($bytes, 100, 100), (string) $part->getBody());

        $tail = $this->get($app, '/media/about/v.mp4', ['Range' => 'bytes=-10']);
        self::assertSame(substr($bytes, -10), (string) $tail->getBody());

        $none = $this->get($app, '/media/about/v.mp4', ['Range' => 'bytes=5000-']);
        self::assertSame(416, $none->getStatusCode());
        self::assertSame('bytes */2000', $none->getHeaderLine('Content-Range'));

        // Stale If-Range ⇒ the whole file.
        $stale = $this->get($app, '/media/about/v.mp4', ['Range' => 'bytes=0-9', 'If-Range' => '"old"']);
        self::assertSame(200, $stale->getStatusCode());

        file_put_contents($this->pageFile('doc.pdf'), "%PDF-1.4\n");
        self::assertStringStartsWith('attachment', $this->get($app, '/media/about/doc.pdf')->getHeaderLine('Content-Disposition'));
    }

    public function testParseRange(): void
    {
        self::assertSame([0, 9], AssetController::parseRange('bytes=0-9', 100));
        self::assertSame([90, 99], AssetController::parseRange('bytes=90-', 100));
        self::assertSame([90, 99], AssetController::parseRange('bytes=90-500', 100));
        self::assertSame([95, 99], AssetController::parseRange('bytes=-5', 100));
        self::assertSame([0, 99], AssetController::parseRange('bytes=-500', 100));
        self::assertFalse(AssetController::parseRange('bytes=100-', 100));
        self::assertFalse(AssetController::parseRange('bytes=-0', 100));
        self::assertNull(AssetController::parseRange('bytes=0-1,5-6', 100));
        self::assertNull(AssetController::parseRange('bytes=9-1', 100));
        self::assertNull(AssetController::parseRange('items=0-1', 100));
    }

    public function testAbandonedUploadsArePruned(): void
    {
        $dir = sys_get_temp_dir() . '/s0-chunks-' . bin2hex(random_bytes(4));
        mkdir($dir . '/' . str_repeat('a', 32), 0775, true);
        mkdir($dir . '/' . str_repeat('b', 32), 0775, true);
        file_put_contents($dir . '/' . str_repeat('a', 32) . '/data', 'x');
        touch($dir . '/' . str_repeat('a', 32) . '/data', time() - UploadChunks::TTL - 10);
        touch($dir . '/' . str_repeat('a', 32), time() - UploadChunks::TTL - 10);
        mkdir($dir . '/keep-me');
        touch($dir . '/keep-me', time() - UploadChunks::TTL - 10);

        self::assertSame(1, (new UploadChunks($dir))->prune());
        self::assertDirectoryDoesNotExist($dir . '/' . str_repeat('a', 32));
        self::assertDirectoryExists($dir . '/' . str_repeat('b', 32));
        self::assertDirectoryExists($dir . '/keep-me');
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
