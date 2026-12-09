<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** `required: true` / list `min:` in page-field, block and collection schemas (RequiredFields). */
final class RequiredFieldsAppTest extends TestCase
{
    use BootsApp;

    private const FORM = '/admin/pages/news/edit';

    private function app(?\Closure $more = null): App
    {
        return $this->boot([], prepare: function (TestSite $site) use ($more) {
            $site->write('site/templates/article.twig', '<h1>{{ page.title }}</h1>{{ content|raw }}');
            $site->write('site/templates/article.blocks.yaml', <<<'YAML'
                fields:
                  summary: { type: text, label: Summary, required: true }
                  agree:   { type: boolean, label: Rights cleared, required: true }
                  category: { type: text, label: Category, required: true, translate: false }
                  note:    { type: text, label: Note }
                  sources:
                    type: list
                    label: Sources
                    min: 1
                    item:
                      title: { type: text, label: Source title, required: true }
                YAML);
            $site->write('site/templates/blocks/gallery/schema.yaml', <<<'YAML'
                label: Gallery
                fields:
                  images:
                    type: list
                    label: Images
                    required: true
                    item:
                      src: { type: image, label: Image }
                      alt: { type: text, label: Alt text, required: true }
                YAML);
            $site->write('site/templates/blocks/gallery/template.twig', '{% for i in block.images %}<img alt="{{ i.alt }}">{% endfor %}');
            @mkdir($site->dir . '/site/content/pages/news', 0775, true);
            $site->write('site/content/pages/news/article.txt', "Title: News\nStatus: draft\n---\n");
            $site->write('site/content/collections/products/_collection.yaml', <<<'YAML'
                label: Products
                fields:
                  price: { type: number, label: Price, required: true, translate: false }
                  tagline: { type: text, label: Tagline, required: true }
                  featured: { type: boolean, label: Featured }
                YAML);
            if ($more !== null) {
                $more($site);
            }
        });
    }

    private function file(string $path): string
    {
        return $this->site->dir . '/site/content/' . $path;
    }

    /** @param array<string, mixed> $fields */
    private function save(App $app, string $status, array $fields, string $body = '', string $query = ''): \Psr\Http\Message\ResponseInterface
    {
        return $this->post($app, '/admin/pages/news/update' . $query, [
            'title' => 'News EN-or-CS', 'slug' => 'news', 'template' => 'article',
            'visibility_status' => $status, 'fields' => json_encode($fields), 'body' => $body,
        ], self::FORM . $query);
    }

    private const COMPLETE = [
        'summary' => 'Short', 'agree' => true, 'category' => 'world', 'note' => '',
        'sources' => [['title' => 'Agency']],
    ];

    public function testPublishWithMissingFieldsIsRefusedAndTheInputKept(): void
    {
        $app    = $this->app();
        $before = (string) file_get_contents($this->file('pages/news/article.txt'));
        $res    = $this->save($app, 'published', ['summary' => '', 'agree' => false, 'category' => 'world', 'note' => 'Kept note', 'sources' => []]);
        $html   = (string) $res->getBody();

        self::assertSame(422, $res->getStatusCode());
        self::assertSame($before, (string) file_get_contents($this->file('pages/news/article.txt')), 'nothing written');
        self::assertStringContainsString('required-missing', $html);
        self::assertStringContainsString('<strong>Summary</strong>', $html);
        self::assertStringContainsString('<strong>Rights cleared</strong>', $html);
        self::assertStringContainsString('<strong>Sources</strong> — needs at least 1 items', $html);
        self::assertStringNotContainsString('<strong>Category</strong>', $html);
        self::assertStringContainsString('value="Kept note"', $html, "the editor's input is kept");
        self::assertStringContainsString('value="News EN-or-CS"', $html);
    }

    public function testDraftSavesIncomplete(): void
    {
        $app = $this->app();
        $res = $this->save($app, 'draft', ['summary' => '', 'agree' => false, 'sources' => []]);
        self::assertSame(302, $res->getStatusCode());
        $res = $this->save($app, 'archived', ['summary' => '']);
        self::assertSame(302, $res->getStatusCode());
    }

    public function testCompletePublishSaves(): void
    {
        $app = $this->app();
        $res = $this->save($app, 'published', self::COMPLETE);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Summary: Short', (string) file_get_contents($this->file('pages/news/article.txt')));
    }

    public function testFieldsNotPostedCountAsStored(): void
    {
        $app = $this->app();
        // Nothing stored, nothing posted: still missing.
        $res = $this->save($app, 'published', []);
        self::assertSame(422, $res->getStatusCode());
    }

    public function testListSubFieldAndBlockFields(): void
    {
        $app  = $this->app();
        $body = "- type: text\n  body: Hello\n- type: gallery\n  images:\n    - src: a.jpg\n      alt: A\n    - src: b.jpg\n      alt: ''\n- type: gallery\n  images: []\n";
        $res  = $this->save($app, 'published', ['sources' => [['title' => '']]] + self::COMPLETE, $body);
        $html = (string) $res->getBody();

        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('<strong>Sources</strong> › item 1 › <strong>Source title</strong>', $html);
        self::assertStringContainsString('Block 2 (Gallery) › <strong>Images</strong> › item 2 › <strong>Alt text</strong>', $html);
        self::assertStringContainsString('Block 3 (Gallery) › <strong>Images</strong> — needs at least 1 items', $html);
        self::assertMatchesRegularExpression('/data-subfield="alt"[^>]*value="A"/', $html, 'the posted blocks are kept');
    }

    public function testNewPageIsNotCreated(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/pages/create', [
            'title' => 'Fresh', 'parent' => '/', 'template' => 'article',
            'visibility_status' => 'published', 'fields' => json_encode(['summary' => '']),
        ], '/admin/pages/new');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('<strong>Summary</strong>', (string) $res->getBody());
        self::assertDirectoryDoesNotExist($this->file('pages/fresh'));

        $res = $this->post($app, '/admin/pages/create', [
            'title' => 'Fresh', 'parent' => '/', 'template' => 'article',
            'visibility_status' => 'draft', 'fields' => json_encode(['summary' => '']),
        ], '/admin/pages/new');
        self::assertSame(302, $res->getStatusCode());
    }

    public function testFormMarksRequiredFields(): void
    {
        $app  = $this->app(fn (TestSite $s) => $s->write(
            'site/content/pages/news/article.txt',
            "Title: News\nStatus: draft\n---\n- type: gallery\n  images:\n    - src: a.jpg\n      alt: A\n",
        ));
        $html = (string) $this->get($app, self::FORM)->getBody();
        self::assertSame(200, $this->get($app, self::FORM)->getStatusCode());
        self::assertMatchesRegularExpression('/<input type="text" data-field="summary"\s+value=""\s*data-required>/', $html);
        self::assertStringContainsString('data-field="agree"', $html);
        self::assertMatchesRegularExpression('/data-field="note"\s+value="">/', $html, 'optional field unmarked');
        self::assertStringContainsString('Summary <abbr class="req-mark"', $html);
        self::assertStringContainsString('Sources <abbr class="req-mark"', $html, 'min: 1 marks the list');
        self::assertMatchesRegularExpression('/data-subfield="alt"\s*data-required/', $html, 'block list sub-field');
        self::assertStringContainsString('_required_fields', file_get_contents(dirname(__DIR__, 2) . '/admin/templates/pages/edit.twig'));
    }

    public function testTranslationChecksOnlyTranslatedFields(): void
    {
        $app = $this->app(fn (TestSite $s) => $s->configure(['languages' => ['cs' => [], 'en' => []]]));
        // Category (translate: false) is empty in the default language — not the translation's business.
        $res = $this->save($app, 'published', ['summary' => 'EN', 'agree' => true, 'sources' => [['title' => 'X']]], '', '?lang=en');
        self::assertSame(302, $res->getStatusCode());
        self::assertFileExists($this->file('pages/news/article.en.txt'));

        $res = $this->save($app, 'published', ['summary' => '', 'agree' => true, 'sources' => [['title' => 'X']]], '', '?lang=en');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('<strong>Summary</strong>', (string) $res->getBody());

        // The default language checks it.
        $res = $this->save($app, 'published', ['category' => ''] + self::COMPLETE);
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('<strong>Category</strong>', (string) $res->getBody());
    }

    // ── Collection items ─────────────────────────────────────────────────

    public function testCollectionItems(): void
    {
        $app  = $this->app();
        $form = '/admin/collections/products/chair/edit';
        $html = (string) $this->get($app, $form)->getBody();
        self::assertMatchesRegularExpression('/name="price"[^>]*data-required/', $html);
        self::assertStringContainsString('Tagline <abbr class="req-mark"', $html);
        self::assertDoesNotMatchRegularExpression('/name="featured"[^>]*data-required/', $html);

        $res = $this->post($app, '/admin/collections/products/chair/update',
            ['title' => 'Chair', 'slug' => 'chair', 'visibility_status' => 'published', 'price' => '', 'tagline' => 'Comfy'], $form);
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('<strong>Price</strong>', (string) $res->getBody());
        self::assertStringContainsString('value="Comfy"', (string) $res->getBody());
        self::assertStringNotContainsString('edit-conflict', (string) $res->getBody());

        $res = $this->post($app, '/admin/collections/products/chair/update',
            ['title' => 'Chair', 'slug' => 'chair', 'visibility_status' => 'draft', 'price' => '', 'tagline' => ''], $form);
        self::assertSame(302, $res->getStatusCode());

        $res = $this->post($app, '/admin/collections/products/chair/update',
            ['title' => 'Chair', 'slug' => 'chair', 'visibility_status' => 'published', 'price' => '0', 'tagline' => 'Comfy'], $form);
        self::assertSame(302, $res->getStatusCode());

        $res = $this->post($app, '/admin/collections/products/create',
            ['title' => 'Desk', 'visibility_status' => 'published', 'price' => '10', 'tagline' => ''], '/admin/collections/products/new');
        self::assertSame(422, $res->getStatusCode());
        self::assertDirectoryDoesNotExist($this->file('collections/products/desk'));
    }

    public function testCollectionTranslationSkipsSharedFields(): void
    {
        $app  = $this->app(fn (TestSite $s) => $s->configure(['languages' => ['cs' => [], 'en' => []]]));
        $form = '/admin/collections/products/chair/edit?lang=en';
        // Price (translate: false) is empty in the default file: checked there, not here.
        $res = $this->post($app, '/admin/collections/products/chair/update?lang=en',
            ['title' => 'Chair', 'visibility_status' => 'published', 'tagline' => 'Comfy'], $form);
        self::assertSame(302, $res->getStatusCode());

        $res = $this->post($app, '/admin/collections/products/chair/update?lang=en',
            ['title' => 'Chair', 'visibility_status' => 'published', 'tagline' => ''], $form);
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('<strong>Tagline</strong>', (string) $res->getBody());
    }

    public function testCzechMessages(): void
    {
        $app = $this->app(fn (TestSite $s) => $s->configure(['admin_locale' => 'cs']));
        $res = $this->save($app, 'published', ['summary' => ''] + self::COMPLETE);
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('Pro zveřejnění vyplňte povinná pole', (string) $res->getBody());
    }

    // ── Follow-ups (0.19.1) ──────────────────────────────────────────────

    public function testFormCarriesWhatTheBrowserChecksOnSubmit(): void
    {
        $app  = $this->app(fn (TestSite $s) => $s->write('site/templates/article.blocks.yaml', <<<'YAML'
            fields:
              summary: { type: text, label: Summary, required: true }
              doc:     { type: file, label: Document, required: true }
              sources:
                type: list
                min: 2
                item:
                  title: { type: text, required: true }
              tags: { type: list, required: true }
              notes: { type: list }
            YAML));
        $html = (string) $this->get($app, self::FORM)->getBody();
        self::assertMatchesRegularExpression('/data-field="doc"\s+value=""\s+placeholder="document.pdf" readonly data-required>/', $html, 'read-only file input');
        self::assertMatchesRegularExpression('/data-field="sources" data-min="2"/', $html);
        self::assertMatchesRegularExpression('/data-field="tags" data-min="1"/', $html);
        self::assertDoesNotMatchRegularExpression('/data-field="notes" data-min/', $html);
        self::assertStringContainsString('.list-field[data-min]', $html, 'submit check script');
    }

    public function testSaveStartsEnabledAfterARefusedSave(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, self::FORM)->getBody();
        self::assertMatchesRegularExpression('/id="save-btn"[^>]*disabled/', $html, 'unchanged form: disabled');

        $res = $this->save($app, 'published', ['summary' => ''] + self::COMPLETE);
        self::assertSame(422, $res->getStatusCode());
        self::assertDoesNotMatchRegularExpression('/id="save-btn"[^>]*disabled/', (string) $res->getBody());
    }

    /** @return array{int, string} exit code, output */
    private function console(string ...$args): array
    {
        $root = dirname(__DIR__, 2);
        $cmd  = 'SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' ' . escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg($root . '/bin/console') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        $out = [];
        exec('cd ' . escapeshellarg($root) . ' && ' . $cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testConsoleListsIncompletePublishedContent(): void
    {
        $this->app(function (TestSite $s) {
            $s->write('site/content/pages/news/article.txt', "Title: News\nStatus: published\nSummary: Ok\nAgree: true\nCategory: world\n---\n- type: gallery\n  images:\n    - src: a.jpg\n      alt: ''\n");
            @mkdir($s->dir . '/site/content/pages/draft', 0775, true);
            $s->write('site/content/pages/draft/article.txt', "Title: Draft\nStatus: draft\n---\n");
            $s->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\nTagline: Comfy\n---\n");
        });

        [$code, $out] = $this->console('fields:check');
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('/news (article): Sources — počet položek alespoň 1; blok 1 (Gallery) › Images › položka 1 › Alt text', $out);
        self::assertStringContainsString('products/chair: Price', $out);
        self::assertStringNotContainsString('/draft', $out, 'drafts may stay incomplete');
        self::assertStringContainsString('Hotovo: 2× chybí povinná pole', $out);

        [, $out] = $this->console('fields:check', '--collection=products');
        self::assertStringNotContainsString('/news', $out);
        self::assertStringContainsString('products/chair', $out);

        [, $out] = $this->console('fields:check', '--template=page');
        self::assertStringContainsString('Hotovo: všechen publikovaný obsah', $out);

        [, $help] = $this->console('help');
        self::assertStringContainsString('fields:check', $help);
    }

    public function testConsoleChecksTranslationsWithoutSharedFields(): void
    {
        $this->app(function (TestSite $s) {
            $s->configure(['languages' => ['cs' => [], 'en' => []]]);
            // Category (translate: false) missing in the default file; the translation has a gallery without alt.
            $s->write('site/content/pages/news/article.txt', "Title: News\nStatus: published\nSummary: Ok\nAgree: true\nSources:\n  - title: A\n---\n");
            $s->write('site/content/pages/news/article.en.txt', "Title: News\nStatus: published\n---\n- type: gallery\n  images:\n    - src: ''\n      alt: ''\n");
            $s->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: draft\n---\n");
        });
        [$code, $out] = $this->console('fields:check');
        self::assertSame(1, $code, $out);
        self::assertStringContainsString("/news (article): Category\n", $out . "\n");
        self::assertMatchesRegularExpression('~/news \\[en\\] \\(article\\): [^\\n]*~', $out);
        preg_match('~/news \\[en\\] \\(article\\): ([^\\n]*)~', $out, $m);
        self::assertStringNotContainsString('Category', $m[1] ?? '', 'shared field: the default language answers for it');
    }
}
