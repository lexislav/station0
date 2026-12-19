<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;
use Station0\Service\ImageShrink;
use Station0\Support\AfterResponse;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Image shrinking through the real upload route (0.51): off by default; on,
 * the original is stored and answered at once, shrunk after the response;
 * a field's `shrink: false` keeps originals; a broken queue never fails the
 * upload; `console assets:shrink` for stored files.
 */
final class ImageShrinkAppTest extends TestCase
{
    use BootsApp;

    private string $csrfName = '';
    private string $csrfValue = '';
    private AfterResponse $after;

    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD needed');
        }
    }

    private function app(array $media = []): App
    {
        $app = $this->boot([], Role::EDITOR, null, function (TestSite $site) use ($media): void {
            if ($media !== []) {
                $site->configure(['media' => $media]);
            }
            $site->write('site/templates/page.blocks.yaml', <<<'YAML'
                fields:
                  hero: { type: image, label: Hero }
                  print: { type: image, label: Print version, shrink: false }
                  poster: { type: image, label: Poster, shrink: { maxWidth: 1500 } }
                YAML);
        });
        $this->after = new AfterResponse(null, manual: true);
        $this->container->set(AfterResponse::class, $this->after);
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        preg_match('/name="csrf_name" value="([^"]+)"/', $html, $n);
        preg_match('/name="csrf_value" value="([^"]+)"/', $html, $v);
        $this->csrfName  = $n[1] ?? '';
        $this->csrfValue = $v[1] ?? '';
        return $app;
    }

    private function upload(App $app, string $name, array $data = []): ResponseInterface
    {
        $img = imagecreatetruecolor(3000, 2000);
        for ($i = 0; $i < 300; $i++) {
            imageline($img, random_int(0, 3000), random_int(0, 2000), random_int(0, 3000), random_int(0, 2000), imagecolorallocate($img, random_int(0, 255), 120, 40));
        }
        $tmp = tempnam(sys_get_temp_dir(), 's0up');
        imagejpeg($img, $tmp, 92);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/upload')
            ->withParsedBody($data + ['pagePath' => '/about', 'csrf_name' => $this->csrfName, 'csrf_value' => $this->csrfValue])
            ->withUploadedFiles(['file' => new UploadedFile($tmp, $name, 'image/jpeg', (int) filesize($tmp), UPLOAD_ERR_OK)]);
        return $app->handle($request);
    }

    private function stored(string $name): string
    {
        return $this->site->dir . '/site/content/pages/about/' . $name;
    }

    private function width(string $name): int
    {
        clearstatcache();
        return getimagesize($this->stored($name))[0];
    }

    public function testOffByDefaultNothingChanges(): void
    {
        $app = $this->app();
        $res = $this->upload($app, 'photo.jpg');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(0, $this->after->pending());
        self::assertSame(3000, $this->width('photo.jpg'));
        self::assertSame([], glob($this->site->config()['paths']['cache'] . '/media-shrink/*.json') ?: []);
    }

    public function testOnTheOriginalIsAnsweredAndShrunkAfterTheResponse(): void
    {
        $app = $this->app(['shrink' => ['maxWidth' => 1200, 'maxHeight' => 1200]]);
        $res = $this->upload($app, 'photo.jpg', ['field' => 'page.hero']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $json = (array) json_decode((string) $res->getBody(), true);
        self::assertSame('photo.jpg', $json['filename']);
        self::assertSame(3000, $json['width'], 'the answer describes the stored original');
        self::assertSame(3000, $this->width('photo.jpg'), 'nothing done before the response');
        $thumb = $json['preview'];

        self::assertSame(1, $this->after->pending());
        $this->after->run();
        self::assertSame(1200, $this->width('photo.jpg'));
        self::assertSame(800, getimagesize($this->stored('photo.jpg'))[1]);
        // The preview URL handed out before still resolves (same mtime ⇒ same signature).
        $thumbRes = $this->get($app, $thumb);
        self::assertSame(200, $thumbRes->getStatusCode());
    }

    public function testFieldShrinkOverrides(): void
    {
        $app = $this->app(['shrink' => ['maxWidth' => 1200, 'maxHeight' => 1200]]);
        $this->upload($app, 'print.jpg', ['field' => 'page.print']);
        $this->upload($app, 'poster.jpg', ['field' => 'page.poster']);
        $this->after->run();
        self::assertSame(3000, $this->width('print.jpg'), 'shrink: false keeps the original');
        self::assertSame(1500, $this->width('poster.jpg'), 'the field box wins');
    }

    public function testABrokenQueueNeverFailsTheUpload(): void
    {
        $app = $this->app(['shrink' => true]);
        // The queue directory cannot be created: a file is in the way.
        $queue = $this->site->config()['paths']['cache'] . '/media-shrink';
        @mkdir(dirname($queue), 0775, true);
        file_put_contents($queue, 'not a directory');

        $res = $this->upload($app, 'photo.jpg');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertFileExists($this->stored('photo.jpg'));
        self::assertTrue($this->log->hasWarningThatContains('Image shrink: not queued'));
    }

    public function testUploadCapRisesWhenOn(): void
    {
        $this->app(['shrink' => true]);
        self::assertSame(ImageShrink::UPLOAD_CAP, $this->container->get(\Station0\Service\UploadRules::class)->maxImage);
    }

    public function testConsoleShrinksStoredFiles(): void
    {
        $app = $this->app();
        $this->upload($app, 'old.jpg');
        self::assertSame(3000, $this->width('old.jpg'));

        [$code, $out] = $this->console('assets:shrink');
        self::assertSame(1, $code, 'off ⇒ refused');
        self::assertStringContainsString('není zapnuté', $out);

        $this->site->configure(['media' => ['shrink' => ['maxWidth' => 1000, 'maxHeight' => 1000]]]);
        [$code, $out] = $this->console('assets:shrink', '--dry-run');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('pages/about/old.jpg: 3000×2000 → 1000×667', $out);
        self::assertSame(3000, $this->width('old.jpg'));

        [$code, $out] = $this->console('assets:shrink');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('zmenšeno 1', $out);
        self::assertSame(1000, $this->width('old.jpg'));
    }

    /** @return array{int, string} */
    private function console(string ...$args): array
    {
        $root = dirname(__DIR__, 2);
        $cmd  = 'SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' ' . escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg($root . '/bin/console') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        $out = [];
        exec('cd ' . escapeshellarg($root) . ' && ' . $cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }
}
