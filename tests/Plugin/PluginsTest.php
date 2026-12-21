<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Station0\Plugin\Migrations;
use Station0\Plugin\Plugins;
use Station0\Plugin\PluginSettings;
use Station0\Plugin\Registrar;
use Station0\Service\CollectionItem;
use Station0\Service\Page;
use Station0\Tests\Plugin\Fixtures\BrokenRegisterPlugin;
use Station0\Tests\Plugin\Fixtures\DashedFieldsPlugin;
use Station0\Tests\Plugin\Fixtures\FieldsPlugin;
use Station0\Tests\Plugin\Fixtures\FixturePlugin;
use Station0\Tests\Plugin\Fixtures\ThrowingPlugin;

final class PluginsTest extends TestCase
{
    private const BUNDLED = 'Station0\\Tests\\Plugin\\Fixtures\\Bundled\\';

    private TestHandler $log;
    private Logger $logger;

    protected function setUp(): void
    {
        $this->log    = new TestHandler();
        $this->logger = new Logger('test', [$this->log]);
    }

    public function testResolvesShortNamesToBundledClassesAndKeepsFqcn(): void
    {
        self::assertSame('Station0\\Plugin\\Redirects\\Plugin', Plugins::resolveClass('redirects'));
        self::assertSame('Station0\\Plugin\\SeoMeta\\Plugin', Plugins::resolveClass('seo-meta'));
        self::assertSame('Acme\\Sitemap\\Plugin', Plugins::resolveClass('\\Acme\\Sitemap\\Plugin'));
    }

    public function testLoadsBundledAndFqcnPluginsInConfigOrder(): void
    {
        $plugins = Plugins::load([
            FixturePlugin::class => ['greeting' => 'ahoj'],
            'hello'              => [],
        ], '/admin', $this->logger, self::BUNDLED);

        self::assertSame(['fixture', 'hello'], $plugins->names());
        self::assertSame('ahoj', $plugins->get('fixture')->config('greeting'));
        self::assertTrue($plugins->get('fixture')->config('middleware')); // default kept
        self::assertNotNull($plugins->command('hello:world'));
        self::assertFalse($this->log->hasErrorRecords());
    }

    public function testListFormTrueAndFalse(): void
    {
        $plugins = Plugins::load(['hello', FixturePlugin::class => false], '/admin', $this->logger, self::BUNDLED);
        self::assertSame(['hello'], $plugins->names());

        $plugins = Plugins::load(['hello' => true], '/admin', $this->logger, self::BUNDLED);
        self::assertSame(['hello'], $plugins->names());
    }

    public function testUnlistedPluginsAreNeverAutoloaded(): void
    {
        $class = 'Station0\\Tests\\Plugin\\Fixtures\\NeverLoadedPlugin';
        Plugins::load([FixturePlugin::class => []], '/admin', $this->logger);
        self::assertFalse(class_exists($class, false), 'an unlisted plugin class was loaded');
        self::assertTrue(Plugins::none()->isEmpty());
    }

    public function testBrokenPluginsAreLoggedAndSkipped(): void
    {
        $plugins = Plugins::load([
            'missing'                     => [],                       // no bundled class
            'Acme\\Nope\\Plugin'          => [],                       // no such class
            \stdClass::class              => [],                       // not a Plugin
            ThrowingPlugin::class         => [],                       // constructor throws
            BrokenRegisterPlugin::class   => [],                       // register() throws
            FixturePlugin::class          => ['greeting' => 42],       // configure() refuses
            'hello'                       => 'yes',                    // options not an array
        ], '/admin', $this->logger, self::BUNDLED);

        self::assertTrue($plugins->isEmpty());
        self::assertCount(7, array_filter($this->log->getRecords(), fn ($r) => str_contains($r['message'], 'skipped')));
        self::assertTrue($this->log->hasErrorThatContains("Plugin 'missing' skipped: class Station0\\Tests\\Plugin\\Fixtures\\Bundled\\Missing\\Plugin not found"));
        self::assertTrue($this->log->hasErrorThatContains('boom in constructor'));
        self::assertTrue($this->log->hasErrorThatContains("Invalid content target 'pages'"));
    }

    public function testBrokenPluginDoesNotStopTheOthers(): void
    {
        $plugins = Plugins::load([ThrowingPlugin::class => [], 'hello' => []], '/admin', $this->logger, self::BUNDLED);
        self::assertSame(['hello'], $plugins->names());
    }

    public function testDuplicateNameIsSkipped(): void
    {
        $plugins = Plugins::load(['hello' => [], 'Station0\\Tests\\Plugin\\Fixtures\\Bundled\\Hello\\Plugin' => []], '/admin', $this->logger, self::BUNDLED);
        self::assertSame(['hello'], $plugins->names());
        self::assertTrue($this->log->hasErrorThatContains("a plugin named 'hello' is already enabled"));
    }

    public function testReservedNameIsSkipped(): void
    {
        $plugin = new class () extends \Station0\Plugin\BasePlugin {
            public function name(): string { return 'pages'; }
            public function register(Registrar $r): void {}
        };
        $plugins = Plugins::load([get_class($plugin) => []], '/admin', $this->logger);
        self::assertTrue($plugins->isEmpty());
        self::assertTrue($this->log->hasErrorThatContains("invalid or reserved plugin name 'pages'"));
    }

    public function testEveryCoreAdminSegmentIsReserved(): void
    {
        // A plugin's admin group lives at {adminPath}/{name}: a name equal to a
        // core segment would clash with its routes (FastRoute throws on every request).
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Bootstrap.php');
        $start = (int) strpos($src, '$app->group($adminPath');
        $end   = (int) strpos($src, "\n        });", $start);
        self::assertGreaterThan(0, $start);
        preg_match_all("~\\$(?:group|authed)->(?:get|post|map|any|group)\\(\\s*(?:\\[[^\\]]*\\],\\s*)?'/([a-z0-9-]+)~", substr($src, $start, $end - $start), $m);
        self::assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $segment) {
            self::assertContains($segment, Plugins::RESERVED_NAMES, $segment);
        }
    }

    public function testDeclarationsAreCollectedPerKind(): void
    {
        $plugins = Plugins::load([FixturePlugin::class => []], '/admin', $this->logger);

        self::assertCount(2, $plugins->all('adminRoutes'));
        self::assertSame(['fixture.001-things'], array_keys($plugins->migrations()));
        self::assertSame('Fixture tab', $plugins->translations('en')['fixture_nav_label']);
        self::assertSame('Záložka fixture', $plugins->translations('cs')['fixture_nav_label']);
        self::assertSame('Fixture panel', $plugins->translations('cs')['fixture_panel']); // en fallback
        self::assertNull($plugins->command('nope'));
        self::assertSame('fixture', $plugins->command('fixture:hello')['plugin']);
    }

    public function testRegistrarGetNeedsTheContainer(): void
    {
        $r = new Registrar(new FixturePlugin());
        self::assertSame('/admin/fixture/x', $r->adminUrl('/x'));
        $this->expectException(\LogicException::class);
        $r->get('anything');
    }

    public function testSettingsDeclarationIsValidated(): void
    {
        $r = new Registrar(new FixturePlugin());
        $r->settings(['ai.training' => ['type' => 'boolean'], 'mode' => ['type' => 'select', 'options' => ['a', 'b' => 'Bee']]]);
        $declared = $r->declarations()['settings'][0];
        self::assertSame('admin', $declared['role']);
        self::assertSame([['value' => 'a', 'label' => 'a'], ['value' => 'b', 'label' => 'Bee']], $declared['fields'][1]['options']);

        foreach ([
            [['other' => ['type' => 'text']], 'only once', $r],
            [[], 'no fields', null],
            [['1bad' => ['type' => 'text']], 'Invalid setting name', null],
            [['ai' => ['type' => 'text'], 'ai.x' => ['type' => 'text']], 'overlaps', null],
            [['logo' => ['type' => 'image']], 'not supported', null],
            [['m' => ['type' => 'select']], 'needs options', null],
            [['m' => ['type' => 'select', 'options_from' => 'pages']], 'options_from', null],
        ] as [$schema, $message, $registrar]) {
            try {
                ($registrar ?? new Registrar(new FixturePlugin()))->settings($schema);
                self::fail("expected an exception for {$message}");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testSettingsMergeKeepsConfigKeys(): void
    {
        $options = ['ai' => ['training' => false], 'greeting' => 'x'];
        $stored  = ['ai.training' => true, 'ai.search' => false, 'greeting' => 'y', 'limit' => 5];
        self::assertSame(
            ['ai' => ['training' => false, 'search' => false], 'greeting' => 'x', 'limit' => 5],
            PluginSettings::merge($options, $stored),
        );
        $fields = [['name' => 'ai.training', 'type' => 'boolean'], ['name' => 'ai.search', 'type' => 'boolean'], ['name' => 'limit', 'type' => 'number']];
        self::assertSame(['ai.search' => false, 'limit' => 5], PluginSettings::applicable($fields, $options, $stored + ['undeclared' => 1]));
        self::assertSame([true, false], PluginSettings::lookup($options, 'ai.training'));
        self::assertSame([false, null], PluginSettings::lookup($options, 'greeting.deep'));
    }

    public function testContentTargets(): void
    {
        $post = new Page(slug: 'post', title: 'Post', body: '', template: 'article');
        $post->urlPath = '/blog/post';
        $item = new CollectionItem(collection: 'products', slug: 'chair', title: 'Chair', body: '');

        self::assertTrue(Plugins::targets('page', 'page', $post));
        self::assertTrue(Plugins::targets('page', 'page', null));
        self::assertTrue(Plugins::targets('page:/blog', 'page', $post));
        self::assertTrue(Plugins::targets('page:blog/', 'page', $post));
        self::assertFalse(Plugins::targets('page:/bl', 'page', $post));
        self::assertFalse(Plugins::targets('page:/blog', 'page', null));
        self::assertTrue(Plugins::targets('page@article', 'page', $post));
        self::assertTrue(Plugins::targets('page:/blog@article', 'page', $post));
        self::assertFalse(Plugins::targets('page@product', 'page', $post));
        self::assertFalse(Plugins::targets('page', 'collectionItem', $item));
        self::assertTrue(Plugins::targets('collectionItem', 'collectionItem', $item));
        self::assertTrue(Plugins::targets('collectionItem:prod*', 'collectionItem', $item));
        self::assertFalse(Plugins::targets('collectionItem:banners', 'collectionItem', $item));
    }

    public function testMigrationsApplyOnce(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $migrations = [
            'a.001' => 'CREATE TABLE a_things (id INTEGER PRIMARY KEY)',
            'a.002' => 'CREATE TABLE broken (',
        ];

        self::assertSame(['a.001'], Migrations::apply($pdo, $migrations, $this->logger));
        self::assertTrue($this->log->hasErrorThatContains("Migration 'a.002' failed"));
        self::assertSame([], Migrations::apply($pdo, ['a.001' => $migrations['a.001']], $this->logger));
        $pdo->exec('INSERT INTO a_things (id) VALUES (1)');
        self::assertSame(['a.001'], $pdo->query('SELECT id FROM ' . Migrations::TABLE)->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Two first requests after an update: both read the list of applied
     * migrations before either has run one.
     */
    public function testConcurrentMigrationIsSkippedWithoutAnError(): void
    {
        $file = sys_get_temp_dir() . '/station0-migrations-' . bin2hex(random_bytes(6)) . '.sqlite';
        $sql  = ['a.001' => 'CREATE TABLE a_things (id INTEGER PRIMARY KEY)'];
        try {
            $first = new \PDO('sqlite:' . $file);
            Migrations::apply($first, ['a.000' => 'CREATE TABLE a_zero (id INTEGER)'], $this->logger);

            // The other request applies a.001 right after this one read the list.
            $second = new class('sqlite:' . $file) extends \PDO {
                public ?\Closure $beforeBegin = null;

                public function exec(string $statement): int|false
                {
                    if (str_starts_with($statement, 'BEGIN')) {
                        $this->hook();
                    }
                    return parent::exec($statement);
                }

                public function beginTransaction(): bool
                {
                    $this->hook();
                    return parent::beginTransaction();
                }

                private function hook(): void
                {
                    [$hook, $this->beforeBegin] = [$this->beforeBegin, null];
                    $hook !== null && $hook();
                }
            };
            $second->beforeBegin = function () use ($first, $sql): void {
                self::assertSame(['a.001'], Migrations::apply($first, $sql, $this->logger));
            };

            self::assertSame([], Migrations::apply($second, $sql, $this->logger));
            self::assertNull($second->beforeBegin);
            self::assertFalse($this->log->hasErrorRecords());
            self::assertSame(['a.000', 'a.001'], $first->query('SELECT id FROM ' . Migrations::TABLE . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
        } finally {
            unset($first, $second);
            array_map('unlink', glob($file . '*') ?: []);
        }
    }

    public function testPluginsWithTheSameStoredFieldKeyAreNotBothLoaded(): void
    {
        $plugins = Plugins::load([FieldsPlugin::class => [], DashedFieldsPlugin::class => []], '/admin', $this->logger);
        self::assertSame(['my'], $plugins->names());
        self::assertSame(['my_plugin_x' => 'my'], $plugins->pageFieldKeys());
        self::assertTrue($this->log->hasErrorThatContains("skipped: page field key 'my_plugin_x' is already used by the plugin 'my'"));

        // Different keys under overlapping prefixes are fine.
        $plugins = Plugins::load([FieldsPlugin::class => ['fields' => ['plugin_y']], DashedFieldsPlugin::class => []], '/admin');
        self::assertSame(['my', 'my-plugin'], $plugins->names());
    }
}
