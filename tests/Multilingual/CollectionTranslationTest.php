<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use PHPUnit\Framework\TestCase;
use Station0\Service\CollectionItem;
use Station0\Service\CollectionRepository;
use Station0\Service\Languages;

/** Collection items in several languages: `item.en.txt` merged over `item.txt`. */
final class CollectionTranslationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-mlc-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
        $this->write('products/_collection.yaml', <<<YAML
            label: Products
            fields:
              subtitle: { type: text, label: Subtitle }
              price: { type: number, label: Price, translate: false }
              photo: { type: image, label: Photo, translate: false }
            YAML);
        $this->write('products/chair/item.txt', "Title: Židle\nStatus: published\nSort: 2\nSubtitle: Pohodlná\nPrice: 100\nPhoto: chair.jpg\n---\nČesky\n");
        $this->write('products/chair/item.en.txt', "Title: Chair\nSort: 9\nSubtitle: Comfy\nPrice: 999\n---\n");
        $this->write('products/table/item.txt', "Title: Stůl\nStatus: published\nSort: 1\n---\nStůl\n");
        $this->write('products/lamp/item.txt', "Title: Lampa\nStatus: published\nSort: 3\n---\n");
        $this->write('products/lamp/item.en.txt', "Title: Lamp\nStatus: draft\n---\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function write(string $path, string $content): void
    {
        @mkdir(dirname($this->dir . '/' . $path), 0775, true);
        file_put_contents($this->dir . '/' . $path, $content);
    }

    private function repo(string $fallback = '404', ?Languages $languages = null): CollectionRepository
    {
        return new CollectionRepository($this->dir, $languages ?? new Languages(['cs' => [], 'en' => []], $fallback));
    }

    /** @return list<string> */
    private static function titles(array $items): array
    {
        return array_map(fn (CollectionItem $i) => $i->title, $items);
    }

    public function testDefaultLanguageReadsItemTxtAndListsTranslations(): void
    {
        $chair = $this->repo()->find('products', 'chair');
        self::assertSame('Židle', $chair->title);
        self::assertSame('cs', $chair->lang);
        self::assertTrue($chair->translated);
        self::assertNull($chair->translationFile);
        self::assertSame(['cs', 'en'], $chair->translations);
        self::assertSame(['cs'], $this->repo()->find('products', 'table')->translations);
        self::assertSame(['Stůl', 'Židle', 'Lampa'], self::titles($this->repo()->items('products')));
    }

    public function testTranslationMergesOverDefaultExceptSortAndSharedFields(): void
    {
        $chair = $this->repo()->in('en')->find('products', 'chair');
        self::assertSame('Chair', $chair->title);
        self::assertSame('en', $chair->lang);
        self::assertStringEndsWith('/chair/item.en.txt', $chair->translationFile);
        self::assertStringEndsWith('/chair/item.txt', $chair->filePath);
        self::assertSame("Česky\n", $chair->body, 'empty translated body falls back');
        self::assertSame('published', $chair->status, 'status inherited when the translation has none');
        self::assertSame(2, $chair->sort, 'sort is shared');
        self::assertSame('Comfy', $chair->extra['subtitle']);
        self::assertSame('100', $chair->extra['price'], 'translate: false field');
        self::assertSame('chair.jpg', $chair->extra['photo'], 'missing in the translation, taken from item.txt');
    }

    public function testFallback404LeavesUntranslatedAndDraftTranslationsOut(): void
    {
        $en = $this->repo()->in('en');
        self::assertSame(['Chair'], self::titles($en->items('products')), 'table untranslated, lamp a draft in English');
        self::assertNull($en->find('products', 'table'));
        self::assertSame('draft', $en->find('products', 'lamp')->status);
        self::assertSame(['Chair', 'Lamp'], self::titles($en->items('products', true)));
    }

    public function testContentFallbackServesDefaultText(): void
    {
        $en = $this->repo('content')->in('en');
        self::assertSame(['Stůl', 'Chair'], self::titles($en->items('products')));
        $table = $en->find('products', 'table');
        self::assertFalse($table->translated);
        self::assertSame('en', $table->lang);
    }

    public function testAdminViewKeepsUntranslatedItems(): void
    {
        $table = $this->repo()->in('en', true)->find('products', 'table');
        self::assertNotNull($table);
        self::assertFalse($table->translated);
        self::assertSame('Stůl', $table->title);
    }

    public function testCurrentLanguageDrivesTheBaseRepository(): void
    {
        $languages = new Languages(['cs' => [], 'en' => []]);
        $repo      = $this->repo('404', $languages);
        self::assertSame('Židle', $repo->find('products', 'chair')->title);
        $languages->setCurrent('en');
        self::assertSame('Chair', $repo->find('products', 'chair')->title);
    }

    public function testSaveTranslationWritesOnlyTranslatableKeys(): void
    {
        $repo  = $this->repo();
        $table = $repo->in('en', true)->find('products', 'table');
        $table->title = 'Table';
        $table->body  = 'In English';
        $table->sort  = 7;
        $table->extra['subtitle'] = 'Solid';
        $table->extra['price']    = '5';
        $repo->in('en', true)->save($table);

        $en = (string) file_get_contents($this->dir . '/products/table/item.en.txt');
        self::assertStringContainsString('Title: Table', $en);
        self::assertStringContainsString('Subtitle: Solid', $en);
        self::assertStringContainsString('Status: published', $en);
        self::assertStringNotContainsString('Sort', $en);
        self::assertStringNotContainsString('Price', $en);
        self::assertStringContainsString('In English', $en);
        self::assertSame("Title: Stůl\nStatus: published\nSort: 1\n---\nStůl\n", file_get_contents($this->dir . '/products/table/item.txt'));
        self::assertTrue($table->translated);
        self::assertSame(['cs', 'en'], $table->translations);

        self::assertSame('Table', $repo->in('en')->find('products', 'table')->title, 'the shared cache sees the write');
        self::assertSame(['cs', 'en'], $repo->find('products', 'table')->translations);
    }

    public function testDeleteTranslationAndItem(): void
    {
        $repo  = $this->repo();
        $chair = $repo->find('products', 'chair');
        self::assertTrue($repo->deleteTranslation($chair, 'en'));
        self::assertFileDoesNotExist($this->dir . '/products/chair/item.en.txt');
        self::assertFalse($repo->deleteTranslation($chair, 'cs'), 'never the default file');
        self::assertNull($repo->in('en')->find('products', 'chair'));

        $repo->delete('products', 'lamp');
        self::assertDirectoryDoesNotExist($this->dir . '/products/lamp', 'translations go with the item');
    }

    public function testRenameCarriesTranslations(): void
    {
        $repo  = $this->repo();
        $chair = $repo->in('en')->find('products', 'chair');
        $repo->in('en')->rename($chair, 'armchair');
        self::assertStringEndsWith('/armchair/item.en.txt', $chair->translationFile);
        self::assertSame('Chair', $repo->in('en')->find('products', 'armchair')->title);
        self::assertNull($repo->in('en')->find('products', 'chair'));
    }

    public function testMtimeCountsTheTranslation(): void
    {
        touch($this->dir . '/products/chair/item.txt', 1000);
        touch($this->dir . '/products/chair/item.en.txt', 5000);
        self::assertSame(1000, $this->repo()->mtime('products', 'chair'));
        self::assertSame(5000, CollectionRepository::mtimeOf($this->repo()->in('en')->find('products', 'chair')));
    }

    public function testComputedTitleIsBuiltPerLanguage(): void
    {
        $this->write('people/_collection.yaml', <<<YAML
            title: "{role} {name}"
            fields:
              role: { type: text }
              name: { type: text, translate: false }
            YAML);
        $this->write('people/eva/item.txt', "Title: Ředitelka Eva\nStatus: published\nRole: Ředitelka\nName: Eva\n---\n");
        $repo = $this->repo();

        $eva = $repo->in('en', true)->find('people', 'eva');
        $eva->extra['role'] = 'Director';
        $repo->in('en', true)->save($eva);
        self::assertSame('Director Eva', $eva->title);
        self::assertStringContainsString('Title: Director Eva', (string) file_get_contents($this->dir . '/people/eva/item.en.txt'));
        self::assertStringNotContainsString('Name:', (string) file_get_contents($this->dir . '/people/eva/item.en.txt'));
        self::assertSame('Ředitelka Eva', $repo->find('people', 'eva')->title);
    }

    public function testEditableComputedTitleFollowsInANewTranslation(): void
    {
        $this->write('people/_collection.yaml', <<<YAML
            title: { from: "{role} {name}", input: editable }
            fields:
              role: { type: text }
              name: { type: text, translate: false }
            YAML);
        $this->write('people/eva/item.txt', "Title: Ředitelka Eva\nStatus: published\nRole: Ředitelka\nName: Eva\n---\n");
        $repo = $this->repo();

        // The form of a new translation shows the default title; left as is, it follows.
        $eva = $repo->in('en', true)->find('people', 'eva');
        $eva->extra['role'] = 'Director';
        $repo->in('en', true)->save($eva);
        self::assertSame('Director Eva', $eva->title);

        // A typed title is an override and is kept.
        $eva = $repo->in('en', true)->find('people', 'eva');
        $eva->title = 'Our director';
        $repo->in('en', true)->save($eva);
        self::assertSame('Our director', $repo->in('en')->find('people', 'eva')->title);
    }

    public function testNotMultilingualIgnoresTranslationFiles(): void
    {
        $repo  = new CollectionRepository($this->dir);
        $chair = $repo->find('products', 'chair');
        self::assertSame('Židle', $chair->title);
        self::assertSame('', $chair->lang);
        self::assertSame([], $chair->translations);
        self::assertSame($repo, $repo->in('en'));
        self::assertSame(['Stůl', 'Židle', 'Lampa'], self::titles($repo->items('products')));
    }
}
