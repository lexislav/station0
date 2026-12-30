<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\ContentSearch;
use Station0\Service\SearchIndex;
use Station0\Tests\Plugin\Fixtures\SearchFieldsPlugin;

/** Which values of plugin page fields a visitor can find with the public search. */
final class PluginFieldsSearchAppTest extends TestCase
{
    use BootsApp;

    private const PAGE = "Title: About\nStatus: published\nFields_note: noteword\nFields_secret: secretword\n"
        . "Fields_pick: pickedvalue\nFields_rows:\n  - shown: shownword\n    hidden: hiddenword\n"
        . "Fields_about: aboutword\nFields_login: loginword\nFields_public: publicword\nFields_token: tokenword\n"
        . "Own_text: ownword\n---\nBody\n";

    protected function setUp(): void
    {
        if (!SearchIndex::ftsAvailable()) {
            self::markTestSkipped('SQLite without FTS5');
        }
    }

    /** @return list<string> the words that find the page */
    private function found(App $app): array
    {
        $search = $app->getContainer()->get(ContentSearch::class);
        $words  = ['noteword', 'secretword', 'pickedvalue', 'shownword', 'hiddenword', 'aboutword', 'loginword', 'publicword', 'tokenword', 'ownword'];
        return array_values(array_filter($words, static fn (string $w): bool => $search->site($w)['total'] > 0));
    }

    private function app(array $plugins): App
    {
        return $this->boot($plugins, null, null, static fn (TestSite $site) => $site->write('site/content/pages/about/page.txt', self::PAGE));
    }

    public function testValuesAboveTheEditorAreNotFound(): void
    {
        self::assertSame(['noteword', 'shownword', 'aboutword', 'publicword', 'ownword'], $this->found($this->app([SearchFieldsPlugin::class => []])));
    }

    /** An index written before (or without the plugin) still holds the values: it is made anew. */
    public function testAnOlderIndexIsRebuilt(): void
    {
        $app = $this->app([SearchFieldsPlugin::class => []]);
        self::assertNotContains('loginword', $this->found($app));
        $file = $this->site->dir . '/writable/cache/' . SearchIndex::FILE;
        $db   = new \PDO('sqlite:' . $file);
        $new  = $db->query("SELECT v FROM meta WHERE k = 'fingerprint'")->fetchColumn();
        $db->exec("UPDATE fts SET fields = fields || ' loginword'");
        $db->exec("UPDATE meta SET v = 'as of 0.68.6' WHERE k = 'fingerprint'");
        unset($db);

        self::assertNotContains('loginword', $this->found($this->reboot()));
        $db = new \PDO('sqlite:' . $file);
        self::assertSame($new, $db->query("SELECT v FROM meta WHERE k = 'fingerprint'")->fetchColumn());
        self::assertStringNotContainsString('loginword', (string) file_get_contents($file));
    }

    public function testFingerprintFollowsTheDeclaredFields(): void
    {
        $print = function (App $app): string {
            $index = $app->getContainer()->get(SearchIndex::class);
            return (new \ReflectionMethod(\Station0\Service\DocumentIndex::class, 'fingerprint'))->invoke($index);
        };
        $fields = fn (App $app): array => (new \ReflectionProperty(\Station0\Service\DocumentIndex::class, 'pluginFields'))
            ->getValue($app->getContainer()->get(SearchIndex::class));
        $with = $this->app([SearchFieldsPlugin::class => []]);
        self::assertCount(8, $fields($with));
        self::assertSame($print($with), $print($this->reboot()), 'the same on every request');
        self::assertSame([], $fields($this->app([])), 'no plugin fields: the index of an earlier version is kept');
    }
}
