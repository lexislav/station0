<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * `select` + `multiple: true` end to end: chips in the page / block /
 * collection forms, storage as a YAML list, the publish check, templates,
 * relations (referrers) and the stream records filter.
 */
final class MultiSelectAppTest extends TestCase
{
    use BootsApp;

    private const TEMPLATE = '<h1>{{ page.title }}</h1>{{ content|raw }}'
        . '{% for c in fields.cats ?? [] %}[{{ c }}]{% endfor %}'
        . '{% for r in referrers("cats/film") %}<<{{ r.title }}>>{% endfor %}';

    private function app(?int $role = \Delight\Auth\Role::ADMIN): App
    {
        return $this->boot([], $role, self::TEMPLATE, function (TestSite $site): void {
            $site->write('site/templates/page.blocks.yaml', <<<'YAML'
                fields:
                  cats:
                    type: select
                    label: Categories
                    multiple: true
                    required: true
                    options_from: collection:cats
                YAML);
            $site->write('site/templates/blocks/picks/schema.yaml', <<<'YAML'
                label: Picks
                fields:
                  sizes: { type: select, label: Sizes, multiple: true, options: { s: Small, m: Medium, l: Large } }
                YAML);
            $site->write('site/templates/blocks/picks/template.twig', '{% for s in block.sizes %}{{ s }};{% endfor %}');
            foreach (['film' => 'Film', 'music' => 'Music', 'books' => 'Books'] as $slug => $title) {
                @mkdir($site->dir . "/site/content/collections/cats/{$slug}", 0775, true);
                $site->write("site/content/collections/cats/{$slug}/item.txt", "Title: {$title}\nStatus: published\n---\n");
            }
            $site->write('site/content/collections/products/_collection.yaml', <<<'YAML'
                label: Products
                fields:
                  cats: { type: select, label: Categories, multiple: true, min: 2, options_from: collection:cats }
                YAML);
            $site->write('site/content/collections/kits/_collection.yaml', <<<'YAML'
                label: Kits
                title: "{name} ({cats})"
                fields:
                  name: { type: text, label: Name }
                  cats: { type: select, label: Categories, multiple: true, options_from: collection:cats }
                YAML);
            @mkdir($site->dir . '/site/content/collections/products/chair', 0775, true);
            $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: draft\n---\n");
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: published\nAllowedChildTemplates: page\n---\n");
            @mkdir($site->dir . '/site/content/pages/blog/one', 0775, true);
            $site->write('site/content/pages/blog/one/page.txt', "Title: One\nStatus: published\nCats:\n  - music\n  - film\n---\nOne\n");
            @mkdir($site->dir . '/site/content/pages/blog/old', 0775, true);
            // Stored before the field became multiple: rows of a list with one select.
            $site->write('site/content/pages/blog/old/page.txt', "Title: Old\nStatus: published\nCats:\n  - cat: books\n---\nOld\n");
        });
    }

    private function file(string $path): string
    {
        return (string) file_get_contents($this->site->dir . '/site/content/' . $path);
    }

    public function testPageFormShowsChipsInStoredOrder(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/blog/one/edit')->getBody();
        self::assertStringContainsString('class="chip-select" data-multi-field="cats" data-min="1"', $html);
        self::assertMatchesRegularExpression('/data-value="music".*data-value="film"/s', $html, 'pick order');
        self::assertMatchesRegularExpression('/<option value="film" hidden disabled>Film<\/option>/', $html, 'picked: not offered again');
        self::assertMatchesRegularExpression('/<option value="books">Books<\/option>/', $html);
        self::assertStringContainsString('assets/chips.js', $html);
        self::assertStringNotContainsString('class="list-field" data-field="cats"', $html, 'no list rows, no drag handles');

        $old = (string) $this->get($this->reboot(), '/admin/pages/blog/old/edit')->getBody();
        self::assertStringContainsString('data-value="books"', $old, 'the old row shape is read');
    }

    public function testTypeAheadPickerMarkupKeepsTheNativeFallback(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/blog/one/edit')->getBody();
        // Strings for chips.js (combobox placeholder, live announcements).
        self::assertMatchesRegularExpression('/class="chip-select" data-multi-field="cats"[^>]*'
            . 'data-add-label="\+ Add…"[^>]*data-added-label="Added %s"[^>]*data-removed-label="Removed %s"[^>]*'
            . 'data-count-label="Options available: %d"[^>]*data-none-label="No matching option"[^>]*data-all-label="Every option is picked"/', $html);
        // The no-JS picker: a native select with an accessible name, no inline handlers (CSP).
        self::assertMatchesRegularExpression('/<select class="chip-add" aria-label="\+ Add… — Categories">\s*<option value="">\+ Add…<\/option>/', $html);
        self::assertDoesNotMatchRegularExpression('/<div class="chip-select"[^>]*\son[a-z]+=/', $html);
        self::assertMatchesRegularExpression('/<script src="[^"]*\/assets\/chips\.js\?v=[^"]+"><\/script>/', $html);

        $coll = (string) $this->get($this->reboot(), '/admin/collections/products/chair/edit')->getBody();
        self::assertStringContainsString('<select class="chip-add" id="f-cats"', $coll, 'label for= target (chips.js moves the id to its input)');
    }

    public function testComputedTitleJoinsTheValuesOfAMultipleSelect(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/collections/kits/create',
            ['title' => '', 'slug' => '', 'name' => 'Starter', 'cats' => ['music', 'film'], 'visibility_status' => 'draft'],
            '/admin/collections/kits/new');
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $item = $this->file('collections/kits/starter-music-film/item.txt');
        self::assertStringContainsString('Title: Starter (music, film)', $item);

        $form = (string) $this->get($this->reboot(), '/admin/collections/kits/starter-music-film/edit')->getBody();
        self::assertStringContainsString("name.slice(-2) === '[]'", $form, 'the JS mirror reads chips as a list');
    }

    public function testSaveStoresAYamlListAndChecksTheCountWhenPublishing(): void
    {
        $app  = $this->app();
        $base = ['title' => 'One', 'slug' => 'one', 'template' => 'page', 'body' => 'One'];

        $res = $this->post($app, '/admin/pages/blog/one/update',
            $base + ['visibility_status' => 'published', 'fields' => json_encode(['cats' => []])], '/admin/pages/blog/one/edit');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('<strong>Categories</strong> — needs at least 1 items', (string) $res->getBody());

        $res = $this->post($this->reboot(), '/admin/pages/blog/one/update',
            $base + ['visibility_status' => 'published', 'fields' => json_encode(['cats' => ['books', ' film', 'books', '']])], '/admin/pages/blog/one/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString("Cats:\n  - books\n  - film\n", $this->file('pages/blog/one/page.txt'));

        $this->post($this->reboot(), '/admin/pages/blog/old/update',
            ['title' => 'Old', 'slug' => 'old', 'template' => 'page', 'body' => 'Old', 'visibility_status' => 'draft',
             'fields' => json_encode(['cats' => ['books']])], '/admin/pages/blog/old/edit');
        self::assertStringContainsString("Cats:\n  - books\n", $this->file('pages/blog/old/page.txt'), 'rewritten in the new shape');
    }

    public function testTemplatesGetAListAndRelationsFollowIt(): void
    {
        $html = (string) $this->get($this->app(null), '/blog/one')->getBody();
        self::assertStringContainsString('[music][film]', $html);
        self::assertStringContainsString('<<One>>', $html, 'referrers() of a multiple select');

        $old = (string) $this->get($this->reboot(null), '/blog/old')->getBody();
        self::assertStringContainsString('[books]', $old, 'old rows read as values');
    }

    public function testStreamFilterMatchesAnyValue(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages?view=streams&stream=%2Fblog&f%5Bcats%5D=film')->getBody();
        self::assertStringContainsString('<select name="f[cats]"', $html);
        self::assertStringContainsString('data-slug="one"', $html);
        self::assertStringNotContainsString('data-slug="old"', $html);
    }

    public function testBlockFieldRendersChips(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/blog/one/edit')->getBody();
        self::assertStringContainsString('data-multi-field="sizes"', $html, 'in the block template of the palette');
    }

    public function testCollectionFormPostsChipsAsAList(): void
    {
        $app  = $this->app();
        $form = '/admin/collections/products/chair/edit';
        $html = (string) $this->get($app, $form)->getBody();
        self::assertStringContainsString('data-multi-field="cats" data-post-name="cats" data-min="2"', $html);
        self::assertStringContainsString('<input type="hidden" name="cats" value="">', $html, 'empty marker');

        $res = $this->post($app, '/admin/collections/products/chair/update',
            ['title' => 'Chair', 'slug' => 'chair', 'visibility_status' => 'published', 'cats' => ['film']], $form);
        self::assertSame(422, $res->getStatusCode(), 'min: 2 when publishing');

        $res = $this->post($this->reboot(), '/admin/collections/products/chair/update',
            ['title' => 'Chair', 'slug' => 'chair', 'visibility_status' => 'published', 'cats' => ['film', 'books']], $form);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString("Cats:\n  - film\n  - books\n", $this->file('collections/products/chair/item.txt'));

        $res = $this->post($this->reboot(), '/admin/collections/products/chair/update',
            ['title' => 'Chair', 'slug' => 'chair', 'visibility_status' => 'draft', 'cats' => ''], $form);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringNotContainsString('Cats:', $this->file('collections/products/chair/item.txt'), 'no chips = cleared');
    }
}
