<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Support\Events;
use Station0\Support\FrontMatter;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Saving, renaming and deleting pages and collection items: what is kept,
 * what a taken slug answers, what a delete leaves, what the events carry.
 */
final class ContentEditingAppTest extends TestCase
{
    use BootsApp;

    /** @var list<array{string, array<string, mixed>}> */
    private array $events = [];

    private function app(?\Closure $prepare = null): App
    {
        $app = $this->boot([], prepare: $prepare);
        $this->listen();
        return $app;
    }

    private function listen(): void
    {
        $this->events = [];
        $this->container->get(Events::class)->on('*', function (array $payload, string $event): void {
            $this->events[] = [$event, $payload];
        });
    }

    /** @return array<string, mixed> payload of the only event $name */
    private function event(string $name): array
    {
        $hits = array_values(array_filter($this->events, fn (array $e): bool => $e[0] === $name));
        self::assertCount(1, $hits, $name);
        return $hits[0][1];
    }

    private function path(string $path): string
    {
        return $this->site->dir . '/site/content/' . $path;
    }

    /** @return array<string, mixed> stored front matter */
    private function meta(string $path): array
    {
        return FrontMatter::parse((string) file_get_contents($this->path($path)))[0];
    }

    // ── Item fields ──────────────────────────────────────────────────────

    public function testAnItemKeepsKeysItsSchemaDoesNotDeclare(): void
    {
        $app = $this->app(function (TestSite $s): void {
            $s->write('site/content/collections/products/_collection.yaml', "fields:\n  Brand: { type: text }\n  rows: { type: list, item: { a: { type: text } } }\n");
            $s->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\nBrand: Old\nExternal_id: 4711\nTags:\n  - a\n  - b\nRows:\n  - a: x\n---\n");
            $s->write('site/content/collections/free/note/item.txt', "Title: Note\nStatus: published\nExternal_id: 12\n---\nText\n");
        });

        $html = (string) $this->get($app, '/admin/collections/products/chair/edit')->getBody();
        self::assertStringContainsString('name="Brand" value="Old"', $html, 'the form finds a field spelled with capitals');

        $res = $this->post($app, '/admin/collections/products/chair/update', ['title' => 'Chair 2', 'slug' => 'chair', 'Brand' => 'New', 'rows' => 'Array']);
        self::assertSame(302, $res->getStatusCode());
        $meta = $this->meta('collections/products/chair/item.txt');
        self::assertSame('New', $meta['brand']);
        self::assertSame('4711', $meta['external_id']);
        self::assertSame(['a', 'b'], $meta['tags']);
        self::assertSame([['a' => 'x']], $meta['rows'], 'a list has no input in the item form: kept');
        self::assertSame(1, substr_count((string) file_get_contents($this->path('collections/products/chair/item.txt')), 'Brand:'));

        // Free-form collection (no _collection.yaml).
        $this->post($app, '/admin/collections/free/note/update', ['title' => 'Note 2', 'slug' => 'note', 'body' => 'Text 2']);
        $meta = $this->meta('collections/free/note/item.txt');
        self::assertSame('Note 2', $meta['title']);
        self::assertSame('12', $meta['external_id']);
    }

    public function testAClearedItemFieldIsRemoved(): void
    {
        $app = $this->app(function (TestSite $s): void {
            $s->write('site/content/collections/products/_collection.yaml', "fields:\n  brand: { type: text }\n");
            $s->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\nBrand: Old\n---\n");
        });
        $this->post($app, '/admin/collections/products/chair/update', ['title' => 'Chair', 'slug' => 'chair', 'brand' => '']);
        self::assertArrayNotHasKey('brand', $this->meta('collections/products/chair/item.txt'));
    }

    public function testItemsAndPagesSanitizeFieldsTheSameWay(): void
    {
        $fields = "fields:\n  price: { type: number }\n  weight: { type: number }\n  story: { type: markdown }\n  note: { type: text }\n";
        $app = $this->app(function (TestSite $s) use ($fields): void {
            $s->write('site/content/collections/products/_collection.yaml', $fields);
            $s->write('site/templates/page.blocks.yaml', $fields);
        });
        $values = ['price' => 'cheap', 'weight' => ' 1.5 ', 'story' => "    code\r\n\r\nText  \r\n", 'note' => " a\nb "];
        $this->post($app, '/admin/collections/products/chair/update', ['title' => 'Chair', 'slug' => 'chair'] + $values);
        $this->post($app, '/admin/pages/about/update', ['title' => 'About', 'slug' => 'about', 'template' => 'page', 'fields' => json_encode($values)]);

        $expected = ['weight' => '1.5', 'story' => "    code\n\nText", 'note' => 'a b'];
        foreach (['collections/products/chair/item.txt', 'pages/about/page.txt'] as $file) {
            self::assertSame($expected, array_intersect_key($this->meta($file), $values), $file);
        }
    }

    // ── Taken slugs ──────────────────────────────────────────────────────

    public function testRenamingAPageToATakenSlugIsRefusedWithTheInputKept(): void
    {
        $app    = $this->app();
        $before = (string) file_get_contents($this->path('pages/about/page.txt'));
        $res    = $this->post($app, '/admin/pages/about/update', ['title' => 'Mine', 'slug' => 'Quiet', 'template' => 'page', 'body' => 'My long text']);
        $html   = (string) $res->getBody();

        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('Another page at this level already uses this slug', $html);
        self::assertStringContainsString('value="Mine"', $html);
        self::assertStringContainsString('My long text', $html);
        self::assertStringContainsString('name="slug" value="Quiet"', $html);
        self::assertStringContainsString('action="/admin/pages/about/update', $html);
        self::assertSame($before, (string) file_get_contents($this->path('pages/about/page.txt')));
        self::assertSame('Quiet', $this->meta('pages/quiet/page.txt')['title']);
        self::assertSame([], $this->events);
    }

    public function testRenamingAnItemToATakenSlugIsRefusedWithTheInputKept(): void
    {
        $app  = $this->app(fn (TestSite $s) => $s->write('site/content/collections/products/table/item.txt', "Title: Table\nStatus: published\n---\n"));
        $res  = $this->post($app, '/admin/collections/products/chair/update', ['title' => 'Mine', 'slug' => 'table', 'body' => 'My long text']);
        $html = (string) $res->getBody();

        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('Another item of this collection already uses this slug', $html);
        self::assertStringContainsString('value="Mine"', $html);
        self::assertStringContainsString('My long text', $html);
        self::assertStringContainsString('name="slug" value="table"', $html);
        self::assertStringContainsString('action="/admin/collections/products/chair/update"', $html);
        self::assertSame('Chair', $this->meta('collections/products/chair/item.txt')['title']);
        self::assertSame('Table', $this->meta('collections/products/table/item.txt')['title']);
        self::assertSame([], $this->events);
    }

    public function testANewPageWithATakenSlugGetsANumber(): void
    {
        $app = $this->app();
        foreach (['about-2', 'about-3'] as $slug) {
            $res = $this->post($app, '/admin/pages/create', ['title' => 'About', 'parent' => '/', 'template' => 'page']);
            self::assertSame('/admin/pages/' . $slug . '/edit', $res->getHeaderLine('Location'));
        }
    }

    // ── Deletes ──────────────────────────────────────────────────────────

    public function testDeletingAnItemRemovesItsWholeFolder(): void
    {
        $app = $this->app(function (TestSite $s): void {
            $s->write('site/content/collections/products/chair/photos/a.jpg', 'x');
            $s->write('site/content/collections/products/chair/.hidden', 'x');
            $s->write('site/content/collections/products/chair/item.pending.txt', "Title: x\n---\n");
        });
        self::assertSame(302, $this->post($app, '/admin/collections/products/chair/delete', [])->getStatusCode());
        self::assertDirectoryDoesNotExist($this->path('collections/products/chair'));
        self::assertDirectoryExists($this->path('collections/products'));
        self::assertSame('chair', $this->event('collection.item.deleted')['slug']);
    }

    public function testANewItemNeverMovesIntoALeftoverFolder(): void
    {
        // Left by a delete before this fix: a folder without item.txt.
        $app = $this->app(fn (TestSite $s) => $s->write('site/content/collections/products/table/photos/a.jpg', 'x'));
        $this->post($app, '/admin/collections/products/create', ['title' => 'Table']);
        self::assertFileExists($this->path('collections/products/table-2/item.txt'));
        self::assertFileDoesNotExist($this->path('collections/products/table/item.txt'));
    }

    public function testDeletingATranslationRemovesItsPendingRevision(): void
    {
        $app = $this->app(function (TestSite $s): void {
            $s->configure(['languages' => ['cs' => [], 'en' => []]]);
            foreach (['pages/about/page', 'collections/products/chair/item'] as $f) {
                $s->write("site/content/$f.en.txt", "Title: EN\n---\nEN\n");
                $s->write("site/content/$f.pending.en.txt", "RevisionState: pending\nTitle: EN 2\n---\nEN 2\n");
                $s->write("site/content/$f.pending.txt", "RevisionState: pending\nTitle: CS 2\n---\nCS 2\n");
            }
        });
        $this->post($app, '/admin/pages/about/delete?lang=en', []);
        $this->post($app, '/admin/collections/products/chair/delete?lang=en', []);
        foreach (['pages/about/page', 'collections/products/chair/item'] as $f) {
            self::assertFileDoesNotExist($this->path("$f.en.txt"));
            self::assertFileDoesNotExist($this->path("$f.pending.en.txt"));
            self::assertFileExists($this->path("$f.pending.txt"), 'the default language keeps its own');
        }
    }

    // ── Event payloads ───────────────────────────────────────────────────

    public function testEventsCarryLangOnlyForATranslation(): void
    {
        $app = $this->app(fn (TestSite $s) => $s->configure(['languages' => ['cs' => [], 'en' => []]]));

        $this->post($app, '/admin/pages/about/update', ['title' => 'About', 'slug' => 'about', 'template' => 'page']);
        self::assertArrayNotHasKey('lang', $this->event('page.saved'));
        $this->post($app, '/admin/collections/products/chair/update', ['title' => 'Chair', 'slug' => 'chair']);
        self::assertArrayNotHasKey('lang', $this->event('collection.item.saved'));

        $this->events = [];
        $this->post($app, '/admin/pages/about/update?lang=en', ['title' => 'About EN']);
        self::assertSame('en', $this->event('page.saved')['lang']);
        $this->post($app, '/admin/collections/products/chair/update?lang=en', ['title' => 'Chair EN']);
        self::assertSame('en', $this->event('collection.item.saved')['lang']);

        $this->post($app, '/admin/pages/about/delete?lang=en', []);
        self::assertSame('en', $this->event('page.translation.deleted')['lang'], 'the deleted language, not the default one');
        $this->post($app, '/admin/collections/products/chair/delete?lang=en', []);
        self::assertSame('en', $this->event('collection.item.translation.deleted')['lang']);

        $this->post($app, '/admin/pages/about/delete', []);
        self::assertArrayNotHasKey('lang', $this->event('page.deleted'));
        $this->post($app, '/admin/collections/products/chair/delete', []);
        self::assertArrayNotHasKey('lang', $this->event('collection.item.deleted'));
    }

    // ── Strings ──────────────────────────────────────────────────────────

    public function testTheCzechAdminHasEveryString(): void
    {
        $root = dirname(__DIR__, 2);
        $en   = require $root . '/admin/lang/en.php';
        $cs   = require $root . '/admin/lang/cs.php';
        self::assertSame([], array_values(array_diff(array_keys($en), array_keys($cs))));
    }
}
