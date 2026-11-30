<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\UploadedFile;
use Station0\Service\ContentRepository;
use Station0\Service\MediaService;

/**
 * Documents keep their client extension on disk, so the extension itself must
 * be on the allow-list — a sniffed MIME that is allowed must not carry `.php`
 * (or any other extension) through.
 */
final class MediaServiceUploadTest extends TestCase
{
    private string $root;
    private string $pagesDir;
    private string $collectionsDir;

    protected function setUp(): void
    {
        $this->root           = sys_get_temp_dir() . '/s0-upload-' . bin2hex(random_bytes(6));
        $this->pagesDir       = $this->root . '/pages';
        $this->collectionsDir = $this->root . '/collections';
        mkdir($this->pagesDir . '/about', 0775, true);
        mkdir($this->collectionsDir . '/banners/sale', 0775, true);
        file_put_contents($this->pagesDir . '/about/page.txt', "Title: About\n---\nAbout\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function make(): MediaService
    {
        return new MediaService(new ContentRepository($this->pagesDir), $this->pagesDir, $this->collectionsDir);
    }

    private function upload(string $clientName, string $contents): UploadedFile
    {
        $tmp = $this->root . '/upload-' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $contents);
        return new UploadedFile($tmp, $clientName, null, strlen($contents), UPLOAD_ERR_OK);
    }

    /** @return iterable<string, array{string, string}> */
    public static function disallowedExtensions(): iterable
    {
        yield 'pdf polyglot as .php'  => ['shell.php', "%PDF-1.4\n<?php echo 1; ?>\n"];
        yield 'plain text as .php'    => ['shell.php', "hello\n<?php echo 1;\n"];
        yield 'plain text as .phtml'  => ['shell.phtml', "hello\n"];
        yield 'plain text as .html'   => ['page.html', "hello\n"];
        yield 'no extension'          => ['README', "hello\n"];
    }

    /** @dataProvider disallowedExtensions */
    public function testPageUploadRejectsExtensionNotOnAllowList(string $name, string $contents): void
    {
        try {
            $this->make()->storeForPage('/about', $this->upload($name, $contents));
            self::fail('Upload of ' . $name . ' was accepted');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('Unsupported file type', $e->getMessage());
        }
        self::assertSame(['page.txt'], array_values(array_diff(scandir($this->pagesDir . '/about'), ['.', '..'])));
    }

    /** @dataProvider disallowedExtensions */
    public function testCollectionUploadRejectsExtensionNotOnAllowList(string $name, string $contents): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported file type');
        $this->make()->storeForCollection('banners', 'sale', $this->upload($name, $contents));
    }

    public function testAllowedDocumentIsStoredWithItsExtension(): void
    {
        $result = $this->make()->storeForPage('/about', $this->upload('Price List.pdf', "%PDF-1.4\n%%EOF\n"));
        self::assertSame('price-list.pdf', $result['filename']);
        self::assertFileExists($this->pagesDir . '/about/price-list.pdf');
    }

    /** @return iterable<string, array{string}> */
    public static function textFileNames(): iterable
    {
        yield 'sorts before page.txt' => ['a.txt'];
        yield 'upper-case extension'  => ['Notes.TXT'];
        yield 'named like a template' => ['page.txt'];
    }

    /** @dataProvider textFileNames */
    public function testPageUploadRejectsTextFiles(string $name): void
    {
        try {
            $this->make()->storeForPage('/about', $this->upload($name, "Title: Hijack\n---\nNot the page\n"));
            self::fail('Upload of ' . $name . ' was accepted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('.txt', $e->getMessage());
        }
        self::assertSame(['page.txt'], array_values(array_diff(scandir($this->pagesDir . '/about'), ['.', '..'])));
        self::assertSame('About', (new ContentRepository($this->pagesDir))->find('/about')?->title);
    }

    public function testRootPageUploadRejectsTextFiles(): void
    {
        file_put_contents($this->pagesDir . '/home.txt', "Title: Home\n---\nHome\n");
        $this->expectException(\RuntimeException::class);
        $this->make()->storeForPage('/', $this->upload('a.txt', "notes\n"));
    }

    public function testCollectionUploadKeepsTextFiles(): void
    {
        file_put_contents($this->collectionsDir . '/banners/sale/item.txt', "Title: Sale\n---\n");
        $result = $this->make()->storeForCollection('banners', 'sale', $this->upload('a.txt', "notes\n"));
        self::assertSame('a.txt', $result['filename']);
    }

    public function testCollectionUploadNeverTakesTheItemSourceName(): void
    {
        // A new item's directory may not hold item.txt yet; a translation
        // name (`item.en.txt`) must never be produced either.
        foreach (['item.txt', 'ITEM.TXT', 'item.en.txt'] as $name) {
            $result = $this->make()->storeForCollection('banners', 'sale', $this->upload($name, "notes\n"));
            self::assertDoesNotMatchRegularExpression('/^item(\.[a-z0-9-]+)?\.txt$/i', $result['filename'], $name);
        }
        self::assertFileDoesNotExist($this->collectionsDir . '/banners/sale/item.txt');
    }

    public function testAllowedDocumentWithUnlistedSniffedMimeIsAccepted(): void
    {
        // Office Open XML sniffs as application/zip; the extension decides.
        $result = $this->make()->storeForPage('/about', $this->upload('report.docx', "PK\x03\x04" . str_repeat("\0", 64)));
        self::assertSame('report.docx', $result['filename']);
    }

    private const EVIL_SVG = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script>'
        . '<a href="javascript:alert(3)"><circle r="4"/></a></svg>';

    public function testPageSvgUploadIsSanitized(): void
    {
        $result = $this->make()->storeForPage('/about', $this->upload('logo.svg', self::EVIL_SVG));

        self::assertSame('logo.svg', $result['filename']);
        $stored = (string) file_get_contents($this->pagesDir . '/about/logo.svg');
        self::assertStringNotContainsString('alert', $stored);
        self::assertStringContainsString('<a><circle r="4"/></a>', $stored);
    }

    public function testCollectionSvgUploadIsSanitized(): void
    {
        $this->make()->storeForCollection('banners', 'sale', $this->upload('logo.svg', self::EVIL_SVG));

        self::assertStringNotContainsString('alert', (string) file_get_contents($this->collectionsDir . '/banners/sale/logo.svg'));
    }

    public function testCleanSvgUploadIsStoredUnchanged(): void
    {
        $svg = "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 4 4\">\n  <circle r=\"2\"/>\n</svg>\n";
        $this->make()->storeForPage('/about', $this->upload('dot.svg', $svg));

        self::assertSame($svg, file_get_contents($this->pagesDir . '/about/dot.svg'));
    }

    public function testSvgThatIsNotAnSvgIsRejected(): void
    {
        // Extension fallback: `.svg` is detected as SVG whatever the content.
        try {
            $this->make()->storeForPage('/about', $this->upload('x.svg', "<html><script>alert(1)</script></html>"));
            self::fail('Upload was accepted');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('SVG rejected', $e->getMessage());
        }
        self::assertSame(['page.txt'], array_values(array_diff(scandir($this->pagesDir . '/about'), ['.', '..'])));
    }
}
