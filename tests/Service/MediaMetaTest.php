<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\TestCase;
use Station0\Service\Languages;
use Station0\Service\MediaMeta;
use Station0\Service\MediaService;
use Symfony\Component\Yaml\Yaml;

/** Per-file image defaults in `_media.yaml` (0.49): storage and language rules. */
final class MediaMetaTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-media-meta-' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{*,.*}', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        @rmdir($this->dir);
    }

    private function meta(?Languages $languages = null): MediaMeta
    {
        $media = (new \ReflectionClass(MediaService::class))->newInstanceWithoutConstructor();
        return new MediaMeta($media, $languages);
    }

    private function stored(): array
    {
        return Yaml::parseFile($this->dir . '/' . MediaMeta::FILE);
    }

    public function testSingleLanguageStoresPlainValues(): void
    {
        $meta = $this->meta();
        $meta->save($this->dir, 'team.jpg', ['alt' => "  The  team\n", 'copyright' => 'Jan Novák', 'bogus' => 'x']);

        self::assertSame(['team.jpg' => ['alt' => 'The team', 'copyright' => 'Jan Novák']], $this->stored());
        self::assertSame(
            ['alt' => 'The team', 'title' => '', 'caption' => '', 'copyright' => 'Jan Novák'],
            $meta->forFile($this->dir, 'team.jpg'),
        );
        self::assertSame(MediaMeta::blank(), $meta->forFile($this->dir, 'other.jpg'));
    }

    public function testEmptyValueRemovesKeyEntryAndFile(): void
    {
        $meta = $this->meta();
        $meta->save($this->dir, 'a.jpg', ['alt' => 'A', 'title' => 'T']);
        $meta->save($this->dir, 'a.jpg', ['alt' => '']);
        self::assertSame(['a.jpg' => ['title' => 'T']], $this->stored());

        $meta->save($this->dir, 'a.jpg', ['title' => '']);
        self::assertFileDoesNotExist($this->dir . '/' . MediaMeta::FILE);
    }

    public function testLanguagesKeepTheirOwnValuesAndCopyrightIsShared(): void
    {
        $langs = new Languages(['cs' => [], 'en' => []]);
        $meta  = $this->meta($langs);
        $meta->save($this->dir, 'team.jpg', ['alt' => 'Tým', 'copyright' => 'Foto JN'], 'cs');
        $meta->save($this->dir, 'team.jpg', ['alt' => 'Team', 'copyright' => 'Photo JN'], 'en');

        self::assertSame(['team.jpg' => ['alt' => ['cs' => 'Tým', 'en' => 'Team'], 'copyright' => 'Photo JN']], $this->stored());
        self::assertSame('Tým', $meta->forFile($this->dir, 'team.jpg', 'cs')['alt']);
        self::assertSame('Team', $meta->forFile($this->dir, 'team.jpg', 'en')['alt']);
        self::assertSame('Photo JN', $meta->forFile($this->dir, 'team.jpg', 'cs')['copyright']);

        // The current language when none is given.
        $langs->setCurrent('en');
        self::assertSame('Team', $meta->forFile($this->dir, 'team.jpg')['alt']);

        self::assertSame(
            ['cs' => 'Tým', 'en' => 'Team'],
            $meta->allLanguages($this->dir, 'team.jpg')['alt'],
        );
    }

    public function testNoFallbackToAnotherLanguageButPlainValuesApplyToAll(): void
    {
        file_put_contents($this->dir . '/' . MediaMeta::FILE, Yaml::dump([
            'a.jpg' => ['alt' => ['cs' => 'Jen česky'], 'caption' => 'Everywhere'],
        ]));
        $meta = $this->meta(new Languages(['cs' => [], 'en' => []]));

        self::assertSame('', $meta->forFile($this->dir, 'a.jpg', 'en')['alt']);
        self::assertSame('Everywhere', $meta->forFile($this->dir, 'a.jpg', 'en')['caption']);
    }

    public function testWritingOneLanguageKeepsAPlainValueForTheDefault(): void
    {
        file_put_contents($this->dir . '/' . MediaMeta::FILE, Yaml::dump(['a.jpg' => ['alt' => 'Původní']]));
        $meta = $this->meta(new Languages(['cs' => [], 'en' => []]));
        $meta->save($this->dir, 'a.jpg', ['alt' => 'English'], 'en');

        self::assertSame(['a.jpg' => ['alt' => ['cs' => 'Původní', 'en' => 'English']]], $this->stored());
    }

    public function testForgetAndRename(): void
    {
        $meta = $this->meta();
        $meta->save($this->dir, 'a.jpg', ['alt' => 'A']);
        $meta->save($this->dir, 'b.jpg', ['alt' => 'B']);
        $meta->rename($this->dir, 'a.jpg', 'c.jpg');
        $meta->forget($this->dir, 'b.jpg');

        self::assertSame(['c.jpg' => ['alt' => 'A']], $this->stored());
    }

    public function testBrokenFileIsIgnoredOnReadAndNeverOverwritten(): void
    {
        file_put_contents($this->dir . '/' . MediaMeta::FILE, "a.jpg: [unclosed\n");
        $meta = $this->meta();
        self::assertSame(MediaMeta::blank(), @$meta->forFile($this->dir, 'a.jpg'));

        try {
            $meta->save($this->dir, 'a.jpg', ['alt' => 'A']);
            self::fail('A broken _media.yaml must not be overwritten.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('not valid YAML', $e->getMessage());
        }
        self::assertSame("a.jpg: [unclosed\n", file_get_contents($this->dir . '/' . MediaMeta::FILE));
    }

    public function testRefusesOddFileNames(): void
    {
        $meta = $this->meta();
        foreach (['', '../x.jpg', '.hidden', MediaMeta::FILE] as $bad) {
            try {
                $meta->save($this->dir, $bad, ['alt' => 'x']);
                self::fail('Accepted ' . $bad);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testMergeLetsOwnValuesWin(): void
    {
        $merged = MediaMeta::merge(
            ['alt' => 'Default alt', 'title' => 'Default title', 'caption' => '', 'copyright' => '© JN'],
            ['alt' => 'Own alt', 'title' => '  ', 'src' => 'a.jpg'],
        );
        self::assertSame(['alt' => 'Own alt', 'title' => 'Default title', 'caption' => '', 'copyright' => '© JN'], $merged);
    }
}
