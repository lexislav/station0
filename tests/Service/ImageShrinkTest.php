<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Station0\Service\ImageShrink;
use Station0\Service\UploadRules;
use Station0\Support\AfterResponse;

/**
 * Image shrinking (0.51): settings, the in-place shrink (box, orientation,
 * alpha, mtime, only-smaller, left alone), the job queue (deferred,
 * serialized under one lock, resumed, given up after MAX_ATTEMPTS).
 */
final class ImageShrinkTest extends TestCase
{
    private string $dir;
    private TestHandler $log;

    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD needed');
        }
        $this->dir = sys_get_temp_dir() . '/s0-shrink-' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/content/pages/album', 0775, true);
        $this->log = new TestHandler();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function service(?array $site = ImageShrink::DEFAULTS, ?AfterResponse $after = null): ImageShrink
    {
        return new ImageShrink(
            ImageShrink::settings($site),
            $this->dir . '/queue',
            $this->dir . '/content',
            $after,
            new Logger('t', [$this->log]),
        );
    }

    private function path(string $name): string
    {
        return $this->dir . '/content/pages/album/' . $name;
    }

    /** A JPEG whose top-left quarter is red, the rest blue; optional EXIF orientation. */
    private function jpeg(string $name, int $w, int $h, int $orientation = 1, int $quality = 95): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 0, 0, 255));
        imagefilledrectangle($img, 0, 0, intdiv($w, 2) - 1, intdiv($h, 2) - 1, imagecolorallocate($img, 255, 0, 0));
        // Some texture, so the encoder has work and sizes are realistic.
        for ($i = 0; $i < 400; $i++) {
            imageline($img, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), imagecolorallocate($img, 255, 255, 0));
        }
        ob_start();
        imagejpeg($img, null, $quality);
        $data = (string) ob_get_clean();
        if ($orientation !== 1) {
            $data = self::withOrientation($data, $orientation);
        }
        file_put_contents($this->path($name), $data);
        return $this->path($name);
    }

    /** Insert an APP1 Exif segment with one IFD0 entry (0x0112 Orientation) after SOI. */
    private static function withOrientation(string $jpeg, int $orientation): string
    {
        $tiff = "MM\x00\x2A\x00\x00\x00\x08"          // big-endian, IFD0 at 8
            . "\x00\x01"                                 // one entry
            . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $orientation) . "\x00\x00"
            . "\x00\x00\x00\x00";                        // no next IFD
        $payload = "Exif\x00\x00" . $tiff;
        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    // ─── Settings ───

    public function testSettingsOffByDefault(): void
    {
        self::assertNull(ImageShrink::settings(null));
        self::assertNull(ImageShrink::settings(false));
        self::assertNull(ImageShrink::settings(['enabled' => false, 'maxWidth' => 100]));
        self::assertSame(ImageShrink::DEFAULTS, ImageShrink::settings(true));
        $s = ImageShrink::settings(['maxWidth' => '3000', 'quality' => 500]);
        self::assertSame(3000, $s['maxWidth']);
        self::assertSame(2560, $s['maxHeight']);
        self::assertSame(100, $s['quality']);
        self::assertNull(ImageShrink::settings(['maxWidth' => 0, 'maxHeight' => 0]));
    }

    public function testFieldOverrides(): void
    {
        self::assertNull(ImageShrink::settings(true, false), 'a field opts out');
        self::assertSame(ImageShrink::DEFAULTS, ImageShrink::settings(null, true), 'a field opts in');
        self::assertSame(4000, ImageShrink::settings(true, ['maxWidth' => 4000])['maxWidth']);
        self::assertSame(1200, ImageShrink::settings(['maxWidth' => 1200], null)['maxWidth']);
        self::assertNull(ImageShrink::settings(true, ['enabled' => false]));
    }

    public function testUploadCapRisesOnlyWhenOnAndNotSet(): void
    {
        self::assertSame(UploadRules::DEFAULT_IMAGE, UploadRules::fromConfig([])->maxImage);
        self::assertSame(ImageShrink::UPLOAD_CAP, UploadRules::fromConfig(['media' => ['shrink' => true]])->maxImage);
        self::assertSame(5 * 1024 * 1024, UploadRules::fromConfig(['media' => ['shrink' => true, 'maxImageSize' => '5MB']])->maxImage);
        self::assertSame(UploadRules::DEFAULT_IMAGE, UploadRules::fromConfig(['media' => ['shrink' => false]])->maxImage);
    }

    public function testRuleCarriesTheFieldsShrink(): void
    {
        self::assertFalse(UploadRules::ruleOf(['type' => 'image', 'shrink' => false])['shrink']);
        self::assertArrayNotHasKey('shrink', UploadRules::ruleOf(['type' => 'image']));
        self::assertArrayNotHasKey('shrink', UploadRules::ruleOf(['type' => 'file', 'shrink' => true]));
    }

    // ─── Processing ───

    public function testLargeJpegIsShrunkWithOrientationAppliedAndMtimeKept(): void
    {
        $old = ini_get('memory_limit');
        ini_set('memory_limit', '512M');
        try {
            // Stored 6000×4000 landscape, EXIF 6 = displayed rotated 90° clockwise (portrait).
            $path = $this->jpeg('big.jpg', 6000, 4000, 6);
            touch($path, 1_700_000_000);
            $before = filesize($path);

            $r = $this->service()->process($path, ImageShrink::DEFAULTS);

            self::assertSame('shrunk', $r['status'], $r['reason']);
            clearstatcache();
            $info = getimagesize($path);
            self::assertSame([1707, 2560], [$info[0], $info[1]], 'displayed size within 2560, upright');
            self::assertSame('image/jpeg', $info['mime']);
            self::assertLessThan($before, filesize($path));
            self::assertSame(1_700_000_000, filemtime($path), 'mtime kept for |thumb signatures');
            $exif = @exif_read_data($path);
            self::assertSame(1, (int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1), 'no orientation left to apply');

            // The red quarter (stored top-left) is now top-right.
            $img = imagecreatefromjpeg($path);
            $rgb = static fn (int $x, int $y): array => [(imagecolorat($img, $x, $y) >> 16) & 255, imagecolorat($img, $x, $y) & 255];
            [$red, $blue] = $rgb(1707 - 100, 100);
            self::assertGreaterThan(200, $red);
            self::assertLessThan(60, $blue);
            [$red, $blue] = $rgb(100, 100);
            self::assertLessThan(60, $red);
            self::assertSame([], glob($this->dir . '/content/pages/album/.*shrink*') ?: [], 'no tmp file left');
        } finally {
            ini_set('memory_limit', (string) $old);
        }
    }

    public function testImageWithinTheBoxIsLeftByteIdentical(): void
    {
        $path = $this->jpeg('small.jpg', 800, 600);
        touch($path, 1_600_000_000);
        $hash = md5_file($path);

        $r = $this->service()->process($path, ImageShrink::DEFAULTS);

        self::assertSame('kept', $r['status']);
        self::assertSame('within', $r['reason']);
        clearstatcache();
        self::assertSame($hash, md5_file($path));
        self::assertSame(1_600_000_000, filemtime($path));
    }

    public function testPngAlphaIsKept(): void
    {
        $img = imagecreatetruecolor(3000, 2000);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagefilledrectangle($img, 0, 0, 1499, 999, imagecolorallocatealpha($img, 0, 200, 0, 60));
        imagepng($img, $this->path('logo.png'));

        $r = $this->service()->process($this->path('logo.png'), ['onlySmaller' => false] + ImageShrink::DEFAULTS);

        self::assertSame('shrunk', $r['status'], $r['reason']);
        clearstatcache();
        $out = imagecreatefrompng($this->path('logo.png'));
        self::assertSame([2560, 1707], [imagesx($out), imagesy($out)]);
        self::assertSame(127, (imagecolorat($out, 2500, 1600) >> 24) & 0x7F, 'transparent stays transparent');
        $alpha = (imagecolorat($out, 100, 100) >> 24) & 0x7F;
        self::assertGreaterThan(40, $alpha);
        self::assertLessThan(80, $alpha, 'half-transparent stays half-transparent');
    }

    public function testGifSvgAndAnimatedPngAreNeverTouched(): void
    {
        $gif = imagecreatetruecolor(4000, 3000);
        imagegif($gif, $this->path('a.gif'));
        file_put_contents($this->path('b.svg'), '<svg xmlns="http://www.w3.org/2000/svg" width="9000" height="9000"/>');
        // An APNG: acTL before IDAT.
        $png = imagecreatetruecolor(4000, 3000);
        ob_start();
        imagepng($png);
        $data = (string) ob_get_clean();
        $actl = "acTL\x00\x00\x00\x02\x00\x00\x00\x00";
        $chunk = pack('N', 8) . $actl . pack('N', crc32($actl));
        file_put_contents($this->path('c.png'), substr($data, 0, 33) . $chunk . substr($data, 33));

        $s = $this->service();
        foreach (['a.gif', 'b.svg', 'c.png'] as $name) {
            $hash = md5_file($this->path($name));
            $r    = $s->process($this->path($name), ImageShrink::DEFAULTS);
            self::assertSame('skipped', $r['status'], $name);
            self::assertSame($hash, md5_file($this->path($name)), $name);
        }
        self::assertSame('animated', $s->process($this->path('c.png'), ImageShrink::DEFAULTS)['reason']);
    }

    public function testResultNotSmallerKeepsTheOriginal(): void
    {
        // Low-quality source, high-quality re-encode: bigger ⇒ kept.
        $path = $this->jpeg('low.jpg', 3000, 2000, 1, 10);
        $hash = md5_file($path);

        $r = $this->service()->process($path, ['maxWidth' => 2900, 'quality' => 100] + ImageShrink::DEFAULTS);

        self::assertSame('kept', $r['status']);
        self::assertSame('not-smaller', $r['reason']);
        self::assertSame($hash, md5_file($path));
    }

    public function testFailuresLeaveTheOriginalAndAreLogged(): void
    {
        // Too many pixels for the settings ⇒ left alone with a log line.
        $path = $this->jpeg('huge.jpg', 3000, 2000);
        $hash = md5_file($path);
        $r = $this->service()->process($path, ['maxPixels' => 1_000_000] + ImageShrink::DEFAULTS);
        self::assertSame('too-large', $r['reason']);
        self::assertSame($hash, md5_file($path));
        self::assertTrue($this->log->hasWarningThatContains('above maxPixels'));

        // Valid header, broken image data ⇒ decode fails, original intact.
        $img = imagecreatetruecolor(3000, 2000);
        ob_start();
        imagepng($img);
        $data = (string) ob_get_clean();
        $broken = substr($data, 0, 33) . pack('N', 20) . 'IDAT' . str_repeat("\x07", 24) . "\x00\x00\x00\x00IEND\xAE\x42\x60\x82";
        file_put_contents($this->path('broken.png'), $broken);
        $r = $this->service()->process($this->path('broken.png'), ImageShrink::DEFAULTS);
        self::assertSame('failed', $r['status']);
        self::assertSame($broken, file_get_contents($this->path('broken.png')));
        self::assertTrue($this->log->hasWarningThatContains('failed'));
    }

    public function testDryRunChangesNothing(): void
    {
        $path = $this->jpeg('dry.jpg', 3000, 2000);
        $hash = md5_file($path);
        $r = $this->service()->process($path, ImageShrink::DEFAULTS, true);
        self::assertSame(['shrunk', 'dry', 2560, 1707], [$r['status'], $r['reason'], $r['newWidth'], $r['newHeight']]);
        self::assertSame($hash, md5_file($path));
    }

    // ─── Queue ───

    public function testOffQueuesNothing(): void
    {
        $after = new AfterResponse(null, manual: true);
        $path  = $this->jpeg('x.jpg', 3000, 2000);
        $s     = $this->service(null, $after);
        $s->queue($path);
        self::assertSame(0, $s->pending());
        self::assertSame(0, $after->pending());

        // The field turns it on for itself; a `file` field never.
        $s->queue($path, ['kind' => 'file', 'max' => null, 'accept' => null, 'shrink' => true]);
        self::assertSame(0, $s->pending());
        $s->queue($path, ['kind' => 'image', 'max' => null, 'accept' => null, 'shrink' => true]);
        self::assertSame(1, $s->pending());
    }

    public function testQueueRunsAfterTheResponseOneAtATime(): void
    {
        $after = new AfterResponse(null, manual: true);
        $s     = $this->service(['maxWidth' => 1000, 'maxHeight' => 1000], $after);
        $hashes = [];
        foreach (['p1.jpg', 'p2.jpg', 'p3.jpg'] as $name) {
            $hashes[$name] = md5_file($this->jpeg($name, 2000, 1500));
            $s->queue($this->path($name));
        }
        self::assertSame(3, $s->pending());
        self::assertSame(1, $after->pending(), 'one deferred drain per request');
        foreach ($hashes as $name => $hash) {
            self::assertSame($hash, md5_file($this->path($name)), 'nothing done before the response');
        }

        // Another process holds the lock: this drain leaves the jobs.
        $other = $this->service(['maxWidth' => 1000, 'maxHeight' => 1000]);
        $other->withLock(function () use ($after, $s): void {
            $after->run();
            self::assertSame(3, $s->pending());
        });

        // A later request (resume) picks them up.
        $later = new AfterResponse(null, manual: true);
        $next  = $this->service(['maxWidth' => 1000, 'maxHeight' => 1000], $later);
        $next->resume();
        self::assertSame(1, $later->pending());
        $later->run();
        self::assertSame(0, $next->pending());
        foreach (array_keys($hashes) as $name) {
            clearstatcache();
            self::assertSame(1000, getimagesize($this->path($name))[0], $name);
        }
    }

    public function testJobsAreSerializedUnderTheLock(): void
    {
        $s = $this->service(['maxWidth' => 500]);
        $s->queue($this->jpeg('q.jpg', 1000, 800), null); // no AfterResponse ⇒ drained at once
        clearstatcache();
        self::assertSame(500, getimagesize($this->path('q.jpg'))[0]);

        // While the lock is held, a non-blocking drain does nothing.
        $s2 = $this->service(['maxWidth' => 400], new AfterResponse(null, manual: true));
        $s2->queue($this->jpeg('r.jpg', 1000, 800));
        $handled = $s->withLock(fn (): int => $s2->drain());
        self::assertSame(0, $handled);
        self::assertSame(1, $s2->pending());
        self::assertSame(1, $s2->drain());
    }

    public function testAJobThatKeepsFailingIsDroppedAfterMaxAttempts(): void
    {
        $after = new AfterResponse(null, manual: true);
        $s     = $this->service(ImageShrink::DEFAULTS, $after);
        $path  = $this->jpeg('crash.jpg', 3000, 2000);
        $hash  = md5_file($path);
        $s->queue($path);
        // Simulate earlier attempts that killed their process.
        $job = glob($this->dir . '/queue/*.json')[0];
        $data = json_decode((string) file_get_contents($job), true);
        $data['attempts'] = ImageShrink::MAX_ATTEMPTS;
        file_put_contents($job, json_encode($data));

        self::assertSame(0, $s->drain());
        self::assertSame(0, $s->pending());
        self::assertSame($hash, md5_file($path));
        self::assertTrue($this->log->hasWarningThatContains('gave up'));
    }
}
