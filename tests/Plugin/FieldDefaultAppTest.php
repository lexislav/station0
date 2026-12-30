<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\Registrar;
use Station0\Tests\Plugin\Fixtures\DefaultsPlugin;
use Station0\Tests\Plugin\Fixtures\MoreDefaultsPlugin;

/** Registrar::fieldDefault(): what a template's page field starts with on the new-page form. */
final class FieldDefaultAppTest extends TestCase
{
    use BootsApp;

    private const NEW = '/admin/pages/new?parent=/news';

    /** @param list<array{string, string, callable}> $defaults */
    private function app(array $defaults, array $more = [], ?\Closure $prepare = null): App
    {
        DefaultsPlugin::$declare = ['defaults' => $defaults, 'more-defaults' => $more];
        return $this->boot([DefaultsPlugin::class => [], MoreDefaultsPlugin::class => []], prepare: function (TestSite $site) use ($prepare) {
            $site->write('site/templates/article.twig', '<h1>{{ page.title }}</h1>');
            $site->write('site/templates/article.blocks.yaml', <<<'YAML'
                fields:
                  Autor:  { type: select, label: Author, options_from: "collection:people", required: true }
                  city:   { type: text, label: City, default: Prague }
                  desk:   { type: select, label: Desk, options: [news, sport] }
                  topics: { type: select, label: Topics, multiple: true, options: [a, b, c] }
                  words:  { type: number, label: Words, default: 500 }
                  online: { type: boolean, label: Online, default: true }
                  hint:   { type: info, label: Hint, text: Hello }
                YAML);
            $site->write('site/templates/note.twig', '<h1>{{ page.title }}</h1>');
            $site->write('site/templates/note.blocks.yaml', "fields:\n  city: { type: text, label: City }\n");
            $site->write('site/content/collections/people/ann/item.txt', "Title: Ann\nStatus: published\n---\n");
            $site->write('site/content/collections/people/bob/item.txt', "Title: Bob\nStatus: draft\n---\n");
            $site->write('site/content/pages/news/page.txt', "Title: News\nStatus: published\nAllowedChildTemplates: article, note\n---\n");
            $site->write('site/content/pages/news/memo/note.txt', "Title: Memo\nStatus: published\n---\nText\n");
            $site->write('site/content/pages/news/old/article.txt', "Title: Old\nStatus: published\n---\nText\n");
            $prepare?->__invoke($site);
        });
    }

    protected function setUp(): void
    {
        DefaultsPlugin::$declare = [];
    }

    /** What the form shows in the template's fields. */
    private function fields(string $html): array
    {
        $dom = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $out = [];
        foreach ($dom->querySelectorAll('.page-fields input[data-field], .page-fields select[data-field]') as $el) {
            $out[$el->getAttribute('data-field')] = match (true) {
                $el->tagName === 'SELECT'                 => $el->querySelector('option[selected]')?->getAttribute('value') ?? '',
                $el->getAttribute('type') === 'checkbox' => $el->hasAttribute('checked'),
                default                                   => $el->getAttribute('value'),
            };
        }
        foreach ($dom->querySelectorAll('.page-fields [data-multi-field]') as $el) {
            $out[$el->getAttribute('data-multi-field')] = array_map(
                static fn ($chip) => $chip->getAttribute('data-value'), iterator_to_array($el->querySelectorAll('.chip')),
            );
        }
        return $out;
    }

    private function open(App $app, string $path = self::NEW): array
    {
        $res = $this->get($app, $path);
        self::assertSame(200, $res->getStatusCode());
        return $this->fields((string) $res->getBody());
    }

    private const STATIC = ['Autor' => '', 'city' => 'Prague', 'desk' => 'news', 'words' => '500', 'online' => true, 'topics' => []];

    private function create(App $app, array $fields, array $data = []): \Psr\Http\Message\ResponseInterface
    {
        return $this->post($app, '/admin/pages/create', $data + [
            'title' => 'Fresh', 'slug' => '', 'parent' => '/news', 'template' => 'article', 'body' => '',
            'visibility_status' => 'published', 'fields' => json_encode($fields),
        ], self::NEW);
    }

    public function testNewPageOpensWithTheUsersValues(): void
    {
        $seen = [];
        $app  = $this->app([
            ['page@article', 'autor', function (array $user) use (&$seen) { $seen = $user; return 'ann'; }],
            ['page', 'city', static fn (array $u) => $u['email']],
            ['page@article', 'topics', static fn () => ['c', 'gone', 'a']],
            ['page@article', 'words', static fn () => 0],
            ['page@article', 'online', static fn () => false],
            ['page@note', 'desk', static fn () => 'sport'],
            ['page@article', 'hint', static fn () => 'x'],
            ['page@article', 'nowhere', static fn () => 'x'],
        ]);

        self::assertEquals(
            ['Autor' => 'ann', 'city' => 'ed@example.com', 'words' => '0', 'online' => false, 'topics' => ['c', 'a']] + self::STATIC,
            $this->open($app),
        );
        self::assertSame(1, $seen['id']);
        self::assertContains('admin', $seen['roles']);
    }

    public function testNothingDeclaredLeavesTheFormAlone(): void
    {
        self::assertEquals(self::STATIC, $this->open($this->app([])));
        self::assertEquals(self::STATIC, $this->open($this->app([['page@note', 'city', static fn () => 'Brno']])));
    }

    public function testNullAndEmptyValues(): void
    {
        $app = $this->app([
            ['page', 'city', static fn () => null],
            ['page', 'autor', static fn () => ''],
            ['page', 'words', static fn () => ''],
        ]);
        self::assertEquals(['words' => ''] + self::STATIC, $this->open($app));
        self::assertFalse($this->log->hasWarningRecords());
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function unfit(): iterable
    {
        yield 'option not offered'      => ['autor', 'nobody'];
        yield 'draft item'              => ['autor', 'bob'];
        yield 'no empty choice'         => ['desk', ''];
        yield 'no option of a multiple' => ['topics', ['x']];
        yield 'word in a number'        => ['words', 'many'];
        yield 'array in a text'         => ['city', ['a']];
        yield 'object'                  => ['city', new \stdClass()];
    }

    #[DataProvider('unfit')]
    public function testValueTheFieldCannotHoldIsLoggedAndSkipped(string $field, mixed $value): void
    {
        $app = $this->app([['page', $field, static fn () => $value]]);
        self::assertEquals(self::STATIC, $this->open($app));
        self::assertTrue($this->log->hasWarningThatContains("Plugin 'defaults': default of the page field"));
    }

    public function testThrowingCallbackIsLoggedAndTheNextPluginAsked(): void
    {
        $app = $this->app(
            [
                ['page', 'city', static fn () => throw new \RuntimeException('boom')],
                ['page', 'autor', static fn () => 'nobody'],
                ['page', 'desk', static fn () => 'sport'],
            ],
            [
                ['page', 'city', static fn () => 'Brno'],
                ['page', 'autor', static fn () => 'ann'],
                ['page', 'desk', static fn () => 'news'],
            ],
        );
        self::assertEquals(['city' => 'Brno', 'Autor' => 'ann', 'desk' => 'sport'] + self::STATIC, $this->open($app));
        self::assertTrue($this->log->hasErrorThatContains("Plugin 'defaults': default of the page field 'city' failed: boom"));
    }

    public function testClearedFieldStaysEmptyAfterA422(): void
    {
        $app = $this->app([
            ['page', 'autor', static fn () => 'ann'],
            ['page', 'city', static fn () => 'Brno'],
            ['page', 'topics', static fn () => ['a']],
        ]);
        $res = $this->create($app, ['Autor' => '', 'city' => '', 'desk' => 'sport', 'topics' => [], 'words' => '', 'online' => false]);

        self::assertSame(422, $res->getStatusCode());
        self::assertEquals(
            ['Autor' => '', 'city' => '', 'desk' => 'sport', 'topics' => [], 'words' => '', 'online' => false],
            $this->fields((string) $res->getBody()),
        );
        self::assertDirectoryDoesNotExist($this->site->dir . '/site/content/pages/news/fresh');
    }

    public function testRequiredField(): void
    {
        $file = '/site/content/pages/news/fresh/article.txt';

        // The value the form opened with publishes.
        $app    = $this->app([['page', 'autor', static fn () => 'ann']]);
        $opened = $this->open($app);
        self::assertSame(302, $this->create($app, $opened)->getStatusCode());
        self::assertStringContainsString("Autor: ann\n", (string) file_get_contents($this->site->dir . $file));

        // Without one publishing is refused, a draft is saved — and the save adds nothing.
        $app    = $this->app([['page', 'autor', static fn () => null]]);
        $opened = $this->open($app);
        self::assertSame(422, $this->create($app, $opened)->getStatusCode());
        $app = $this->app([['page', 'autor', static fn () => 'ann']]);
        self::assertSame(302, $this->create($app, ['Autor' => ''] + $opened, ['visibility_status' => 'draft'])->getStatusCode());
        self::assertStringNotContainsStringIgnoringCase('autor', (string) file_get_contents($this->site->dir . $file));
    }

    public function testTemplateSwitchFillsOnlyFieldsTheFormDidNotHave(): void
    {
        $app = $this->app([
            ['page@article', 'autor', static fn () => 'ann'],
            ['page@article', 'city', static fn () => 'Brno'],
        ]);
        $res = $this->post($app, '/admin/pages/create', [
            'title' => '', 'slug' => '', 'parent' => '/news', 'template' => 'article', 'body' => '',
            'visibility_status' => 'draft', 'fields' => '{"city":""}', 'retemplate' => '1',
        ], self::NEW);

        self::assertSame(200, $res->getStatusCode());
        self::assertEquals(['Autor' => 'ann', 'city' => ''] + self::STATIC, $this->fields((string) $res->getBody()));
    }

    public function testStoredPageIsNeverAsked(): void
    {
        $asked = 0;
        $value = static function () use (&$asked) { $asked++; return 'ann'; };
        $app   = $this->app([['page', 'autor', $value], ['page', 'city', $value]], prepare: static function (TestSite $site): void {
            $site->configure(['languages' => ['en' => ['label' => 'English'], 'cs' => ['label' => 'Čeština']]]);
        });
        $file   = $this->site->dir . '/site/content/pages/news/old/article.txt';
        $before = file_get_contents($file);
        $empty  = ['Autor' => '', 'city' => '', 'desk' => '', 'words' => '', 'online' => false, 'topics' => []];

        self::assertEquals($empty, $this->open($app, '/admin/pages/news/old/edit'));
        self::assertEquals($empty, $this->open($app, '/admin/pages/news/old/edit?lang=cs'));
        self::assertSame($before, file_get_contents($file));

        // Another template on a stored page: its fields start empty, as before.
        $res = $this->post($app, '/admin/pages/news/memo/update', [
            'title' => 'Memo', 'slug' => 'memo', 'template' => 'article', 'body' => '',
            'visibility_status' => 'published', 'fields' => '{}', 'retemplate' => '1',
        ], '/admin/pages/news/memo/edit');
        self::assertSame(200, $res->getStatusCode());
        self::assertEquals($empty, $this->fields((string) $res->getBody()));
        self::assertSame(0, $asked);
    }

    public function testDeclarationsAreChecked(): void
    {
        $r = new Registrar(new DefaultsPlugin());
        foreach ([
            ['page:/blog', 'autor'], ['page:/blog@article', 'autor'], ['collectionItem', 'autor'], ['pages', 'autor'], ['page@', 'autor'],
            ['page', ''], ['page', '1st'], ['page', 'a b'],
        ] as [$target, $field]) {
            try {
                $r->fieldDefault($target, $field, static fn () => 'x');
                self::fail("accepted {$target} / {$field}");
            } catch (\InvalidArgumentException) {
                self::assertSame([], $r->declarations()['fieldDefaults']);
            }
        }
    }
}
