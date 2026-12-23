<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * The admin image field (0.46, @admin/_image_field.twig + image-field.js):
 * markup per context (page field, list row, collection item), uncropped
 * preview + size / pixel dimensions from MediaService::imageInfo(), and the
 * upload JSON that feeds the widget after an upload.
 */
final class ImageFieldAppTest extends TestCase
{
    use BootsApp;

    private function app(): App
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD not available');
        }
        return $this->boot([], Role::EDITOR, null, function (TestSite $site): void {
            $site->write('site/templates/page.blocks.yaml', <<<'YAML'
                fields:
                  hero: { type: image, label: Hero, required: true }
                  logo: { type: image, label: Logo, max_size: 2MB, accept: [png, svg] }
                  shots:
                    type: list
                    label: Shots
                    item:
                      src: { type: image, label: Image }
                      caption: { type: text, label: Caption }
                YAML);
            $site->write('site/content/pages/about/page.txt', <<<'TXT'
                Title: About
                Status: published
                Hero: hero.png
                Shots:
                  - src: hero.png
                    caption: One
                ---
                About
                TXT);
            file_put_contents($site->dir . '/site/content/pages/about/hero.png', self::png(640, 400));
            $site->write('site/content/collections/products/_collection.yaml', <<<'YAML'
                label: Products
                fields:
                  photo: { type: image, label: Photo }
                YAML);
            $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\nPhoto: chair.png\n---\n");
            file_put_contents($site->dir . '/site/content/collections/products/chair/chair.png', self::png(300, 200));
        });
    }

    private static function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, (int) imagecolorallocate($im, 40, 120, 80));
        ob_start();
        imagepng($im);
        return (string) ob_get_clean();
    }

    /** The `.img-field` block whose value input carries `$attr`. */
    private static function widget(string $html, string $attr): string
    {
        $at    = strpos($html, $attr);
        self::assertNotFalse($at, $attr);
        $start = max((int) strrpos(substr($html, 0, $at), '<div class="img-field"'), (int) strrpos(substr($html, 0, $at), '<div class="img-field is-empty"'));
        $end   = strpos($html, 'class="img-field-file"', $at);
        self::assertGreaterThan(0, $start);
        self::assertNotFalse($end);
        return substr($html, $start, $end - $start + 400);
    }

    public function testPageFieldShowsPreviewSizeAndDimensions(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/about/edit')->getBody();

        $hero = self::widget($html, 'data-field="hero"');
        self::assertStringStartsWith('<div class="img-field" data-media-base="/media/about">', $hero);
        self::assertMatchesRegularExpression('#class="img-field-img" alt="" src="/thumb/480x480/[0-9a-f]+/about/hero\.png" data-full="/media/about/hero\.png"#', $hero);
        self::assertMatchesRegularExpression('#class="img-field-meta" data-size="\d+">640 × 400 px · \d+\x{A0}kB</small>#u', $hero);
        self::assertMatchesRegularExpression('#data-field="hero" value="hero\.png"[^>]*data-required#', $hero);
        self::assertStringContainsString('data-upload-field="page.hero"', $hero);
        self::assertStringContainsString('data-label-filled="Replace"', $hero);

        // Empty field: drop zone state, Upload label, the field's own rule on the file input.
        $logo = self::widget($html, 'data-field="logo"');
        self::assertStringStartsWith('<div class="img-field is-empty"', $logo);
        self::assertMatchesRegularExpression('#class="img-field-img" alt="" src="" data-full="" hidden#', $logo);
        self::assertStringContainsString('>Upload</button>', $logo);
        self::assertStringContainsString('data-upload-field="page.logo"', $logo);
        self::assertStringContainsString('data-upload-own="1" data-upload-accept="png,svg"', $logo);

        // List rows: the list knows its media folder (lightbox), each thumb has an Enlarge button.
        self::assertMatchesRegularExpression('#class="list-field list-field--images"\s+data-field="shots" data-media-base="/media/about"#', $html);
        self::assertStringContainsString('class="img-thumb-zoom" title="Enlarge"', $html);

        // Script + strings, no old single-field upload button.
        self::assertMatchesRegularExpression('#<script src="/admin/assets/image-field\.js\?v=[0-9a-f]+"></script>#', $html);
        self::assertDoesNotMatchRegularExpression('#["\s]upload-trigger["\s]#', $html);
    }

    public function testUnsavedPageHasNoMediaFolder(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/new?template=page&parent=/')->getBody();
        $hero = self::widget($html, 'data-field="hero"');
        self::assertStringStartsWith('<div class="img-field is-empty" data-media-base="">', $hero);
    }

    public function testCollectionItemField(): void
    {
        $html = (string) $this->get($this->app(), '/admin/collections/products/chair/edit')->getBody();
        $photo = self::widget($html, 'name="photo"');
        self::assertStringStartsWith('<div class="img-field" data-media-base="/media/_collections/products/chair">', $photo);
        self::assertStringContainsString('id="f-photo" name="photo" value="chair.png"', $photo);
        self::assertStringContainsString('data-full="/media/_collections/products/chair/chair.png"', $photo);
        self::assertStringContainsString('300 × 200 px', $photo);
        self::assertStringContainsString('data-upload-field="item.photo"', $photo);
        self::assertStringContainsString('Station0ImageField.init({', $html);
    }

    public function testUploadAnswersPreviewAndDimensions(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        preg_match('/name="csrf_name" value="([^"]+)"/', $html, $n);
        preg_match('/name="csrf_value" value="([^"]+)"/', $html, $v);

        $tmp = tempnam(sys_get_temp_dir(), 's0img');
        file_put_contents($tmp, self::png(1000, 500));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/upload')
            ->withParsedBody(['pagePath' => '/about', 'field' => 'page.hero', 'csrf_name' => $n[1] ?? '', 'csrf_value' => $v[1] ?? ''])
            ->withUploadedFiles(['file' => new UploadedFile($tmp, 'wide.png', 'image/png', (int) filesize($tmp), UPLOAD_ERR_OK)]);
        $res  = $app->handle($request);
        $json = (array) json_decode((string) $res->getBody(), true);

        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('wide.png', $json['filename']);
        self::assertSame(1000, $json['width']);
        self::assertSame(500, $json['height']);
        self::assertSame(filesize($this->site->dir . '/site/content/pages/about/wide.png'), $json['size']);
        self::assertMatchesRegularExpression('/^\d+\x{A0}kB$/u', $json['sizeLabel']);
        self::assertMatchesRegularExpression('#^/thumb/480x480/[0-9a-f]+/about/wide\.png$#', $json['preview']);
        self::assertMatchesRegularExpression('#^/thumb/160x160-c/#', $json['thumb']);
    }
}
