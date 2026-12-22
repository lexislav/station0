<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentIndex;
use Station0\Service\ContentRepository;
use Station0\Service\FileCache;
use Station0\Service\ImageShrink;
use Station0\Service\Languages;
use Station0\Service\MediaMeta;
use Station0\Service\MediaService;
use Station0\Service\PageMoves;
use Station0\Service\TaskRuns;
use Station0\Service\ThumbService;
use Station0\Support\Revision;
use Station0\Tests\FullDisk;

/**
 * A disk that fills up during a write: content writers throw, the rest gives
 * up quietly; either way the stored file is byte for byte what it was and
 * no temp file stays.
 */
final class FullDiskWritersTest extends TestCase
{
    private const TEXT = "Title: Old\nStatus: published\n---\nThe text that must survive.\n";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-full-' . bin2hex(random_bytes(5));
        foreach (['pages/a', 'collections/c/i', 'cache', 'runs'] as $d) {
            mkdir($this->dir . '/' . $d, 0775, true);
        }
        foreach (['pages/a/page.txt', 'pages/a/page.en.txt', 'collections/c/i/item.txt', 'collections/c/i/item.en.txt'] as $f) {
            file_put_contents($this->dir . '/' . $f, self::TEXT);
        }
        file_put_contents($this->dir . '/collections/c/_collection.yaml', "label: C\nfields: {}\n");
        Revision::write($this->dir . '/pages/a/page.pending.txt', Revision::PENDING, 1, 'x', null, ['Title' => 'T'], 'Body');
    }

    protected function tearDown(): void
    {
        FullDisk::off();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function languages(): Languages
    {
        return new Languages(['cs' => ['label' => 'CS'], 'en' => ['label' => 'EN']]);
    }

    private function pages(): ContentRepository
    {
        return new ContentRepository($this->dir . '/pages', languages: $this->languages());
    }

    private function items(): CollectionRepository
    {
        return new CollectionRepository($this->dir . '/collections', languages: $this->languages());
    }

    /** @return array<string, string> every file ⇒ content */
    private function snapshot(): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if (!str_ends_with($f->getPathname(), '.lock')) {
                $out[substr($f->getPathname(), strlen($this->dir))] = (string) file_get_contents($f->getPathname());
            }
        }
        ksort($out);
        return $out;
    }

    /** @return array<string, array{\Closure(self): \Closure}> the inner closure runs on the full disk */
    public static function contentWriters(): array
    {
        return [
            'page' => [function (self $t): \Closure {
                $repo = $t->pages();
                $page = $repo->in('')->find('/a');
                $page->title = 'New';
                return fn () => $repo->save($page);
            }],
            'page translation' => [function (self $t): \Closure {
                $repo = $t->pages();
                $page = $repo->in('en', true)->find('/a');
                $page->title = 'New';
                return fn () => $repo->save($page);
            }],
            'item' => [function (self $t): \Closure {
                $repo = $t->items();
                $item = $repo->in('')->find('c', 'i');
                $item->title = 'New';
                return fn () => $repo->save($item);
            }],
            'item translation' => [function (self $t): \Closure {
                $repo = $t->items();
                $item = $repo->in('en', true)->find('c', 'i');
                $item->title = 'New';
                return fn () => $repo->save($item);
            }],
            'collection schema' => [function (self $t): \Closure {
                $repo = $t->items();
                return fn () => $repo->saveSchema('c', ['label' => 'A new label for it']);
            }],
            'revision' => [fn (self $t): \Closure => fn () => Revision::write(
                $t->dir . '/pages/a/page.pending.txt', Revision::DRAFT, 1, 'y', null, ['Title' => 'New'], 'New body')],
            'revision state' => [fn (self $t): \Closure => fn () => Revision::mark(
                $t->dir . '/pages/a/page.pending.txt', Revision::DRAFT, 'A note')],
        ];
    }

    #[DataProvider('contentWriters')]
    public function testContentWritersThrowAndKeepTheOldFile(\Closure $prepare): void
    {
        $write  = $prepare($this);
        $before = $this->snapshot();
        FullDisk::on($this->dir);
        try {
            @$write();
            $error = null;
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        FullDisk::off();
        self::assertSame($before, $this->snapshot());
        self::assertNotNull($error, 'a failed save must not report success');
        $write();
        self::assertNotSame($before, $this->snapshot(), 'the same write works once there is space');
    }

    public function testCachesAndRecordsGiveUpQuietly(): void
    {
        $cache = new FileCache($this->dir . '/cache');
        $cache->set('k', 'the first value');
        $runs = new TaskRuns($this->dir . '/runs');
        $id   = $runs->create('job', 'cli', null);
        $moves = new PageMoves($this->dir . '/page-moves.json');
        $moves->record('/x', '/y');
        ContentIndex::bumpVersion($this->dir . '/cache');
        $before = $this->snapshot();

        FullDisk::on($this->dir);
        @$cache->set('k', 'the second value');
        @$runs->update($id, ['status' => 'running']);
        $moves->record('/p', '/q');
        ContentIndex::bumpVersion($this->dir . '/cache');
        FullDisk::off();

        self::assertNull($cache->get('k'), 'a miss, neither a truncated nor an outdated value');
        self::assertSame('queued', $runs->get($id)['status'] ?? null);
        self::assertSame('/y', $moves->resolve('/x'));
        $after = $this->snapshot();
        unset($before['/cache/' . sha1('k') . '.cache']);
        self::assertSame($before, $after);
    }

    public function testAnUnwritableIndexStillAnswers(): void
    {
        FullDisk::on($this->dir);
        $index = new ContentIndex($this->dir . '/pages', $this->dir . '/collections', cacheDir: $this->dir . '/cache');
        $title = (new ContentRepository($this->dir . '/pages', index: $index))->find('/a')?->title;
        FullDisk::off();
        self::assertSame('Old', $title);
        self::assertSame([], glob($this->dir . '/cache/{,.}*{tmp,php}', GLOB_BRACE));
    }

    public function testImageDefaults(): void
    {
        $meta = new MediaMeta(new MediaService($this->pages(), $this->dir . '/pages', $this->dir . '/collections'), null);
        $meta->save($this->dir . '/pages/a', 'x.jpg', ['alt' => 'Old alt'], '');
        $before = $this->snapshot();
        FullDisk::on($this->dir);
        try {
            $meta->save($this->dir . '/pages/a', 'x.jpg', ['alt' => 'New alt'], '');
            $failed = false;
        } catch (\RuntimeException) {
            $failed = true;
        }
        FullDisk::off();
        self::assertTrue($failed);
        self::assertSame($before, $this->snapshot());
    }

    /** GD reports success for a file cut short by a full disk. */
    public function testImagesAreNeverReplacedByTruncatedOnes(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD needed');
        }
        $img = imagecreatetruecolor(300, 200);
        for ($i = 0; $i < 4000; $i++) {
            imagesetpixel($img, random_int(0, 299), random_int(0, 199), random_int(0, 0xffffff));
        }
        $photo = $this->dir . '/pages/a/photo.png';
        imagepng($img, $photo);
        $media  = new MediaService($this->pages(), $this->dir . '/pages', $this->dir . '/collections');
        $thumbs = new ThumbService($media, $this->dir . '/cache', 'secret');
        $url    = $thumbs->url('/media/a/photo.png', 100);
        self::assertSame(1, preg_match('#^/thumb/([^/]+)/([^/]+)/(.+)$#', $url, $m));
        $shrink = new ImageShrink(ImageShrink::settings(['maxWidth' => 150, 'maxHeight' => 150]), $this->dir . '/queue', $this->dir . '/pages');
        $before = $this->snapshot();

        FullDisk::on($this->dir, 500);
        $result = $shrink->process($photo, ImageShrink::settings(['maxWidth' => 150, 'maxHeight' => 150]));
        try {
            $thumbs->resolve($m[1], $m[2], $m[3]);
        } catch (\Throwable) {
        }
        FullDisk::off();

        self::assertSame('failed', $result['status']);
        self::assertSame($before, $this->snapshot());
        self::assertSame('shrunk', $shrink->process($photo, ImageShrink::settings(['maxWidth' => 150, 'maxHeight' => 150]))['status']);
    }

    /** A job whose attempt cannot be counted waits; it is neither run uncounted nor lost. */
    public function testShrinkJobsWaitForSpace(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD needed');
        }
        imagejpeg(imagecreatetruecolor(300, 200), $this->dir . '/pages/a/photo.jpg');
        $settings = ImageShrink::settings(['maxWidth' => 150, 'maxHeight' => 150, 'onlySmaller' => false]);
        $shrink   = new ImageShrink($settings, $this->dir . '/queue', $this->dir . '/pages', new \Station0\Support\AfterResponse(manual: true));
        $shrink->queue($this->dir . '/pages/a/photo.jpg');
        $before = $this->snapshot();
        FullDisk::on($this->dir);
        $done = $shrink->drain();
        FullDisk::off();
        self::assertSame(0, $done);
        self::assertSame($before, $this->snapshot());
        self::assertSame(1, $shrink->drain());
        self::assertSame(0, $shrink->pending());
    }
}
