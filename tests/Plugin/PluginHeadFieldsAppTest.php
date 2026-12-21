<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Bootstrap;
use Station0\Plugin\Plugins;
use Station0\Plugin\Registrar;
use Station0\Tests\Plugin\Fixtures\HeadFieldsPlugin;

/**
 * Core slots for plugins: head_tags() / Registrar::head(), plugin page
 * fields (Registrar::pageFields(), PluginFields) and reservePaths().
 */
final class PluginHeadFieldsAppTest extends TestCase
{
    use BootsApp;

    private const LAYOUT = '<head>{{ head_tags() }}</head><h1>{{ page.title }}</h1>';

    private function app(array $options = [], ?int $role = Role::ADMIN, ?\Closure $prepare = null): App
    {
        return $this->boot([HeadFieldsPlugin::class => $options], $role, self::LAYOUT, function (TestSite $site) use ($prepare) {
            $site->write('site/templates/404.twig', '<head>{{ head_tags() }}</head>gone');
            if ($prepare !== null) {
                $prepare($site);
            }
        });
    }

    private function file(string $path): string
    {
        return (string) file_get_contents($this->site->dir . '/site/content/pages/' . $path);
    }

    // ── head_tags() ──────────────────────────────────────────────────────

    public function testHeadTagsIsEmptyWithoutPlugins(): void
    {
        $app = $this->boot([], Role::ADMIN, self::LAYOUT);
        $res = $this->get($app, '/about');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('<head></head><h1>About</h1>', (string) $res->getBody());
    }

    public function testContributorsGetPageStatusPathAndRequest(): void
    {
        $app = $this->app([], null, function (TestSite $site) {
            $site->write('site/content/pages/about/page.txt',
                "Title: About\nStatus: published\nSample_seo_description: Us & <them>\n---\nAbout\n");
        });

        $html = (string) $this->get($app, '/about?utm_source=x')->getBody();
        self::assertStringContainsString(
            '<head><meta name="x-head" content="Us &amp; &lt;them&gt;|200|/about|utm_source=x|">' . "\n"
            . '<meta name="x-second" content="2"></head>',
            $html,
        );

        $missing = $this->get($app, '/nowhere');
        self::assertSame(404, $missing->getStatusCode());
        self::assertStringContainsString('content="|404|/nowhere||"', (string) $missing->getBody());
    }

    public function testThrowingContributorIsLoggedAndSkipped(): void
    {
        $html = (string) $this->get($this->app(['throw' => true], null), '/about')->getBody();
        self::assertStringContainsString('name="x-head"', $html);
        self::assertStringContainsString('name="x-second"', $html);
        self::assertTrue($this->log->hasErrorThatContains("Plugin 'sample-seo' head contributor failed: head boom"));
    }

    // ── Page fields ──────────────────────────────────────────────────────

    public function testEditFormShowsTargetedSectionsByRole(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        self::assertStringContainsString('id="plugin-fields-sample-seo-meta"', $html);
        self::assertStringContainsString('data-field="sample_seo_description"', $html);
        self::assertStringContainsString('id="plugin-fields-sample-seo-admins"', $html);
        self::assertStringNotContainsString('plugin-fields-sample-seo-blog', $html);
        self::assertStringContainsString('name="fields" id="fields-field"', $html);

        $blog = (string) $this->get($app, '/admin/pages/blog/post/edit')->getBody();
        self::assertStringContainsString('data-field="sample_seo_teaser"', $blog);

        $editor = (string) $this->get($this->reboot(Role::EDITOR), '/admin/pages/about/edit')->getBody();
        self::assertStringContainsString('plugin-fields-sample-seo-meta', $editor);
        self::assertStringNotContainsString('plugin-fields-sample-seo-admins', $editor);
    }

    public function testUpdateStoresPrefixedValuesAndKeepsHiddenSections(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/pages/about/update', [
            'title' => 'About', 'slug' => 'about', 'template' => 'page',
            'fields' => json_encode([
                'sample_seo_description' => "Line one\nLine two",
                'sample_seo_noindex'     => true,
                'sample_seo_secret'      => 'admin value',
                'sample_seo_teaser'      => 'not for this page',
            ]),
        ], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());

        $file = $this->file('about/page.txt');
        self::assertStringContainsString("Sample_seo_description: |-\n  Line one\n  Line two\n", $file);
        self::assertStringContainsString('Sample_seo_noindex: true', $file);
        self::assertStringContainsString('Sample_seo_secret: admin value', $file);
        self::assertStringNotContainsString('teaser', $file);

        // An editor doesn't see the admin section — saving leaves it alone.
        $app = $this->reboot(Role::EDITOR);
        $this->post($app, '/admin/pages/about/update', [
            'title' => 'About', 'slug' => 'about', 'template' => 'page',
            'fields' => json_encode(['sample_seo_description' => 'Edited', 'sample_seo_secret' => 'hacked']),
        ], '/admin/pages/about/edit');
        $file = $this->file('about/page.txt');
        self::assertStringContainsString('Sample_seo_description: Edited', $file);
        self::assertStringContainsString('Sample_seo_secret: admin value', $file);

        // values() is keyed by the plugin's own names, typed.
        $container = $this->container();
        $page   = $container->get(\Station0\Service\ContentRepository::class)->find('/about');
        $values = $container->get(\Station0\Plugin\PluginFields::class)->values('sample-seo', $page);
        self::assertSame('Edited', $values['description']);
        self::assertTrue($values['noindex']);
        self::assertSame('', $values['canonical']);
        self::assertSame('admin value', $values['secret']);

        // A switch turned off is not written (missing ⇒ false).
        $app = $this->reboot(Role::ADMIN);
        $this->post($app, '/admin/pages/about/update', [
            'title' => 'About', 'slug' => 'about', 'template' => 'page',
            'fields' => json_encode(['sample_seo_description' => 'Edited', 'sample_seo_noindex' => false]),
        ], '/admin/pages/about/edit');
        self::assertStringNotContainsString('noindex', $this->file('about/page.txt'));
        $page = $this->container()->get(\Station0\Service\ContentRepository::class)->find('/about');
        self::assertFalse($this->container()->get(\Station0\Plugin\PluginFields::class)->values('sample-seo', $page)['noindex']);
    }

    public function testNewPageGetsUntargetedSectionsAndDefaults(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages/new?parent=/blog')->getBody();
        self::assertStringContainsString('plugin-fields-sample-seo-meta', $html);
        self::assertStringNotContainsString('plugin-fields-sample-seo-blog', $html);
        self::assertMatchesRegularExpression('/data-field="sample_seo_secret"[^>]*value="seeded"/', $html);

        $res = $this->post($app, '/admin/pages/create', [
            'title' => 'Fresh', 'parent' => '/', 'template' => 'page',
            'fields' => json_encode(['sample_seo_description' => 'New one']),
        ], '/admin/pages/new');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Sample_seo_description: New one', $this->file('fresh/page.txt'));
    }

    public function testTranslationsShareUntranslatableFields(): void
    {
        $app = $this->app([], Role::ADMIN, function (TestSite $site) {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/content/pages/about/page.txt',
                "Title: O nás\nStatus: published\nSample_seo_description: Česky\nSample_seo_canonical: https://example.com/o-nas\n---\nO nás\n");
        });

        $html = (string) $this->get($app, '/admin/pages/about/edit?lang=en')->getBody();
        self::assertStringContainsString('data-field="sample_seo_description"', $html);
        self::assertStringNotContainsString('data-field="sample_seo_canonical"', $html);

        $res = $this->post($app, '/admin/pages/about/update?lang=en', [
            'title' => 'About',
            'fields' => json_encode(['sample_seo_description' => 'English', 'sample_seo_canonical' => 'https://evil.example']),
        ], '/admin/pages/about/edit?lang=en');
        self::assertSame(302, $res->getStatusCode());

        $en = $this->file('about/page.en.txt');
        self::assertStringContainsString('Sample_seo_description: English', $en);
        self::assertStringNotContainsString('canonical', strtolower($en));

        $container = $this->container();
        $page   = $container->get(\Station0\Service\ContentRepository::class)->in('en')->find('/about');
        $values = $container->get(\Station0\Plugin\PluginFields::class)->values('sample-seo', $page);
        self::assertSame('English', $values['description']);
        self::assertSame('https://example.com/o-nas', $values['canonical']);
    }

    // ── Reserved paths ───────────────────────────────────────────────────

    public function testReservedPathsAreServedAndRefusedAsRedirectSources(): void
    {
        $app = $this->boot([HeadFieldsPlugin::class => [], 'redirects' => []]);
        self::assertSame("User-agent: *\n", (string) $this->get($app, '/robots.txt')->getBody());

        $reserved = \Station0\Plugin\Redirects\Plugin::reservedPrefixes($this->container());
        self::assertContains('/robots.txt', $reserved);
        self::assertNotSame([], \Station0\Plugin\Redirects\Rules::validate(
            \Station0\Plugin\Redirects\Rules::normalize(['from' => '/robots.txt', 'to' => '/x']),
            $reserved,
        ));
    }

    // ── Declarations ─────────────────────────────────────────────────────

    /** @dataProvider invalidPageFields */
    public function testInvalidPageFieldDeclarationsThrow(string $target, string $id, array $schema): void
    {
        $r = new Registrar(new HeadFieldsPlugin());
        $r->pageFields('page', 'taken', 'Taken', ['Title' => ['type' => 'text']]);
        $this->expectException(\InvalidArgumentException::class);
        $r->pageFields($target, $id, 'Label', $schema);
    }

    public function testTemplateFieldWithAPluginsKeyIsDropped(): void
    {
        $app = $this->app([], Role::ADMIN, function (TestSite $site) {
            $site->write('site/templates/page.blocks.yaml', "fields:\n"
                . "  Sample_seo_description: { type: text, label: Clashing }\n"
                . "  sample_seo_note: { type: text, label: Own note }\n");
        });
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        self::assertStringNotContainsString('Clashing', $html);
        self::assertStringContainsString('Own note', $html);   // same prefix, no shared key
        self::assertStringContainsString('Sample SEO', $html);
        self::assertTrue($this->log->hasWarningThatContains(
            "Template 'page': page field 'Sample_seo_description' dropped, the plugin 'sample-seo' stores its own field under this key",
        ));
    }

    public static function invalidPageFields(): array
    {
        return [
            'collection target' => ['collectionItem', 'x', ['a' => ['type' => 'text']]],
            'bad section id'    => ['page', 'Bad Id', ['a' => ['type' => 'text']]],
            'duplicate id'      => ['page', 'taken', ['a' => ['type' => 'text']]],
            'bad field name'    => ['page', 'x', ['my-field' => ['type' => 'text']]],
            'duplicate name'    => ['page', 'x', ['title' => ['type' => 'text']]],
            'no fields'         => ['page', 'x', []],
        ];
    }

    public function testReservePathsValidatesAndAggregates(): void
    {
        $plugins = Plugins::load([HeadFieldsPlugin::class => []]);
        self::assertSame(['/robots.txt'], $plugins->reservedPaths());

        $this->expectException(\InvalidArgumentException::class);
        (new Registrar(new HeadFieldsPlugin()))->reservePaths('robots.txt');
    }

    private function container(): \DI\Container
    {
        $config = $this->site->config();
        $roles  = require dirname(__DIR__, 2) . '/config/roles.php';
        $container = Bootstrap::container($config, $roles, dirname(__DIR__, 2), Bootstrap::plugins($config));
        $container->set(\Delight\Auth\Auth::class, (new \ReflectionClass(\Delight\Auth\Auth::class))->newInstanceWithoutConstructor());
        return $container;
    }
}
