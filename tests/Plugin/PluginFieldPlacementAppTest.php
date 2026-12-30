<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\Registrar;
use Station0\Tests\Admin\HeadlessChrome;
use Station0\Tests\Plugin\Fixtures\PlacedFieldsPlugin;

/** Registrar::pageFields(placement:): where the page form shows a plugin's section. */
final class PluginFieldPlacementAppTest extends TestCase
{
    use BootsApp;
    use HeadlessChrome;

    private const META    = '.edit-aside';
    private const CONTENT = '.edit-tabpanel[data-tab-panel="content"]';
    private const SEO     = '.edit-tabpanel[data-tab-panel="seo"]';

    /** @param array<string, string> $files */
    private function app(?int $role = Role::ADMIN, array $files = [], array $config = []): App
    {
        return $this->boot([PlacedFieldsPlugin::class => []], $role, null, function (TestSite $site) use ($files, $config) {
            $site->write('site/templates/author.twig', '{{ page.title }}');
            foreach ($files as $path => $text) {
                $site->write($path, $text);
            }
            if ($config !== []) {
                $site->configure($config);
            }
        });
    }

    private function form(App $app, string $path): \Dom\HTMLDocument
    {
        $res = $this->get($app, $path);
        self::assertSame(200, $res->getStatusCode());
        return self::dom((string) $res->getBody());
    }

    private static function dom(string $html): \Dom\HTMLDocument
    {
        return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    /** @return list<string> ids of the plugin sections under $where */
    private static function sections(\Dom\HTMLDocument $dom, string $where): array
    {
        $out = [];
        foreach ($dom->querySelectorAll($where . ' .plugin-fields') as $el) {
            $out[] = str_replace('plugin-fields-placed-', '', $el->id);
        }
        return $out;
    }

    private function file(string $path): string
    {
        return (string) file_get_contents($this->site->dir . '/site/content/pages/' . $path);
    }

    public function testSectionsStandWhereThePluginPutsThem(): void
    {
        $dom = $this->form($this->app(), '/admin/pages/about/edit');
        self::assertSame(['account'], self::sections($dom, self::META));   // the template has no fields of its own
        self::assertSame(['intro'], self::sections($dom, self::CONTENT));
        self::assertSame(['plain', 'named'], self::sections($dom, self::SEO));
        self::assertCount(4, $dom->querySelectorAll('#page-edit-form .plugin-fields'));
        self::assertTrue($dom->querySelector('#plugin-fields-placed-account')->classList->contains('edit-card'));
        // Above the builder.
        self::assertNotNull($dom->querySelector('#plugin-fields-placed-intro ~ #page-builder'));
        // The upload input is the same as on the SEO tab.
        self::assertNotNull($dom->querySelector('#plugin-fields-placed-account .img-field input[type=file]'));
    }

    public function testTemplateWithoutBuilderShowsTheSectionInsteadOfTheEmptyNote(): void
    {
        $dom = $this->form($this->app(files: ['site/templates/page.blocks.yaml' => "blocks: false\n"]), '/admin/pages/about/edit');
        self::assertSame(['intro'], self::sections($dom, self::CONTENT));
        self::assertNull($dom->querySelector('#page-builder'));
        self::assertNull($dom->querySelector(self::CONTENT . ' > .empty'));
        self::assertSame(['account'], self::sections($dom, self::META));
    }

    public function testTemplateTabsAndOwnMetaFields(): void
    {
        $dom = $this->form($this->app(files: ['site/templates/page.blocks.yaml' => <<<'YAML'
            tabs:
              main: { label: Main, fields: [subtitle] }
              more: { label: More, blocks: true }
            fields:
              subtitle: { type: text, label: Subtitle }
              price: { type: number, label: Price, section: meta }
            YAML]), '/admin/pages/about/edit');
        self::assertSame(['intro'], self::sections($dom, '[data-tab-panel="main"]'));
        self::assertNotNull($dom->querySelector('#page-fields ~ #plugin-fields-placed-intro'));
        self::assertSame([], self::sections($dom, '[data-tab-panel="more"]'));
        self::assertNotNull($dom->querySelector('#page-fields-meta ~ #plugin-fields-placed-account'));
    }

    public function testRoleHoldsInTheRightColumn(): void
    {
        $app = $this->app(Role::EDITOR, ['site/content/pages/about/page.txt' => "Title: About\nStatus: published\nPlaced_login: jana\n---\nAbout\n"]);
        $dom = $this->form($app, '/admin/pages/about/edit');
        self::assertSame([], self::sections($dom, self::META));
        self::assertNull($dom->querySelector('[data-field="placed_login"]'));

        $res = $this->post($app, '/admin/pages/about/update', [
            'title' => 'About', 'slug' => 'about', 'template' => 'page',
            'fields' => json_encode(['placed_login' => 'hacked', 'placed_lead' => 'Hello']),
        ], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Placed_login: jana', $this->file('about/page.txt'));
        self::assertStringContainsString('Placed_lead: Hello', $this->file('about/page.txt'));
    }

    public function testNewPageAndTemplateSwitchKeepThePlacement(): void
    {
        $app = $this->app();
        $dom = $this->form($app, '/admin/pages/new');
        self::assertSame(['account'], self::sections($dom, self::META));
        self::assertSame(['intro'], self::sections($dom, self::CONTENT));

        $res = $this->post($app, '/admin/pages/about/update', [
            'title' => 'About', 'slug' => 'about', 'template' => 'author', 'retemplate' => '1',
            'fields' => json_encode(['placed_login' => 'typed', 'placed_lead' => 'Hi']),
        ], '/admin/pages/about/edit');
        self::assertSame(200, $res->getStatusCode());
        $dom = self::dom((string) $res->getBody());
        self::assertSame(['account', 'bio'], self::sections($dom, self::META));
        self::assertSame(['intro'], self::sections($dom, self::CONTENT));
        self::assertSame('typed', $dom->querySelector(self::META . ' [data-field="placed_login"]')->getAttribute('value'));
    }

    public function testTranslationLeavesSharedFieldsOut(): void
    {
        $app = $this->app(config: ['languages' => ['cs' => [], 'en' => []]], files: [
            'site/content/pages/about/page.txt' => "Title: O nás\nStatus: published\nPlaced_login: jana\nPlaced_lead: Ahoj\n---\nO nás\n",
        ]);
        $dom = $this->form($app, '/admin/pages/about/edit?lang=en');
        self::assertSame(['account'], self::sections($dom, self::META));   // the photo is translatable
        self::assertNull($dom->querySelector('[data-field="placed_login"]'));
        self::assertStringContainsString('Ahoj', $dom->querySelector('#plugin-fields-placed-intro [data-orig-ref]')->textContent);

        $this->post($app, '/admin/pages/about/update?lang=en', [
            'title' => 'About', 'fields' => json_encode(['placed_login' => 'x', 'placed_lead' => 'Hello']),
        ], '/admin/pages/about/edit?lang=en');
        self::assertStringContainsString('Placed_lead: Hello', $this->file('about/page.en.txt'));
        self::assertStringNotContainsString('login', strtolower($this->file('about/page.en.txt')));
    }

    /** The real form: what stands outside the tabs is posted with the rest. */
    public function testBrowserPostsEveryPlacement(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        $html = (string) preg_replace('~/admin/assets/([^"?]+)\?v=[^"]*~', 'file://' . dirname(__DIR__, 2) . '/admin/assets/$1', $html);
        $html = (string) preg_replace('~(<head>)~', '$1' . self::signedInStub(), $html, 1);
        $html = str_replace('</body>', <<<'HTML'
            <script>
            window.addEventListener('load', () => {
                const form = document.getElementById('page-edit-form');
                HTMLFormElement.prototype.submit = function () {};
                form.querySelector('[data-field="placed_login"]').value = 'jana';
                form.querySelector('[data-field="placed_lead"]').value = 'Hello';
                form.querySelector('[data-field="placed_note"]').value = 'Seo';
                form.dispatchEvent(new Event('input', { bubbles: true }));
                form.addEventListener('submit', e => {
                    setTimeout(() => {
                        const pre = document.createElement('pre');
                        pre.id = 'posted';
                        pre.textContent = document.getElementById('fields-field').value;
                        document.body.append(pre);
                    }, 0);
                    if (document.getElementById('fields-field').value) e.preventDefault();
                });
                document.getElementById('save-btn').disabled = false;
                document.getElementById('save-btn').click();
            });
            </script></body>
            HTML, $html);
        $file = $this->site->dir . '/form.html';
        file_put_contents($file, $html);
        $pre = self::dom($this->dumpDom('file://' . $file))->querySelectorAll('#posted');
        self::assertGreaterThan(0, $pre->length, 'the form was not submitted');
        $posted = json_decode($pre->item($pre->length - 1)->textContent, true);
        self::assertSame(['jana', 'Hello', 'Seo'], [$posted['placed_login'] ?? null, $posted['placed_lead'] ?? null, $posted['placed_note'] ?? null]);
        self::assertArrayHasKey('placed_photo', $posted);
    }

    public function testUnknownPlacementIsRefused(): void
    {
        $r = new Registrar(new PlacedFieldsPlugin());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown placement 'sidebar' of field section 'x' (use seo, meta, content).");
        $r->pageFields('page', 'x', 'X', ['a' => ['type' => 'text']], placement: 'sidebar');
    }
}
