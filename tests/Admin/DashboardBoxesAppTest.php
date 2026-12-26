<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use Delight\Auth\UserManager;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\Fixtures\WidgetPlugin;
use Station0\Tests\Plugin\TestSite;

/**
 * Boxes of the dashboard: `boxes:` in _dashboard.yaml, "Continue where you
 * left off" (RecentEntries), "Coming up" (Upcoming), dashboard.js.
 */
final class DashboardBoxesAppTest extends TestCase
{
    use BootsApp;
    use HeadlessChrome;

    private const PAGES = 'site/content/pages/';

    /** @param array<string, string> $files */
    private function app(int $role = Role::ADMIN, array $files = [], array $config = [], array $plugins = []): App
    {
        return $this->boot($plugins, $role, null, function (TestSite $site) use ($files, $config): void {
            foreach ($files as $path => $text) {
                @mkdir(dirname($site->dir . '/' . $path), 0775, true);
                $site->write($path, $text);
            }
            if ($config !== []) {
                $site->configure($config);
            }
        });
    }

    /** The next request, as account $id. */
    private function as(int $id, int $role = Role::EDITOR): App
    {
        $app = $this->reboot($role);
        $_SESSION[UserManager::SESSION_FIELD_USER_ID] = $id;
        return $app;
    }

    private static function page(string $title, string $more = '', string $status = 'published'): string
    {
        return "Title: {$title}\nStatus: {$status}\n{$more}---\nText\n";
    }

    private function html(App $app): string
    {
        $res = $this->get($app, '/admin');
        self::assertSame(200, $res->getStatusCode());
        return (string) $res->getBody();
    }

    /** @return array<string, string> box id ⇒ size, in order */
    private function boxes(App $app): array
    {
        preg_match_all('~<article class="dashboard-widget size-(\w+)"[^>]*data-box="([^"]+)"~', $this->html($app), $m);
        return array_combine($m[2], $m[1]);
    }

    /** @return list<string> "title [LANG] → href" of the rows of box $id */
    private function rows(App $app, string $id): array
    {
        if (!preg_match('~<article[^>]*id="' . $id . '".*?</article>~s', $this->html($app), $box)) {
            return [];
        }
        preg_match_all('~<li>.*?<a href="([^"]+)">([^<]*)</a>(?: <span class="badge-lang">(\w+)</span>)?~s', $box[0], $m, PREG_SET_ORDER);
        return array_map(static fn (array $r): string => $r[2] . (isset($r[3]) ? " [{$r[3]}]" : '') . ' → ' . $r[1], $m);
    }

    private function save(App $app, string $path, string $title, array $more = [], string $lang = ''): void
    {
        $q   = $lang !== '' ? '?lang=' . $lang : '';
        $res = $this->post($app, "/admin/pages/{$path}/update{$q}", $more + ['title' => $title, 'slug' => basename($path), 'body' => 'x'], "/admin/pages/{$path}/edit{$q}");
        self::assertContains($res->getStatusCode(), [302, 303], (string) $res->getBody());
    }

    // ─── Order, width, hiding ───

    public function testWithoutTheFileCoreBoxesComeFirstAndEmptyOnesStayAway(): void
    {
        self::assertSame(['core:review' => 'full', 'widgets:hello' => 'half', 'widgets:admins' => 'full', 'widgets:third' => 'third'],
            $this->boxes($this->app(plugins: [WidgetPlugin::class => []])));
        self::assertSame(['core:drafts' => 'full'], $this->boxes($this->app(Role::CONTRIBUTOR)));
    }

    public function testFileSetsOrderAndWidthAndHidesTheRest(): void
    {
        $file = ['site/content/_dashboard.yaml' => "boxes:\n  - box: widgets:third\n    size: full\n  - core:review\n  - box: widgets:admins\n  - analytics:traffic\n  - widgets:third\n"];
        self::assertSame(['widgets:third' => 'full', 'core:review' => 'full', 'widgets:admins' => 'full'],
            $this->boxes($this->app(Role::ADMIN, $file, plugins: [WidgetPlugin::class => []])));
        self::assertFalse($this->log->hasWarningRecords(), 'a plugin that is off is no mistake');
        // Rights are checked whatever the file says.
        self::assertSame(['widgets:third' => 'full', 'core:review' => 'full'], $this->boxes($this->as(2)));
        self::assertStringContainsString('[widgets/third/full]', $this->html($this->reboot()), 'the template learns the width');
    }

    public function testEmptyListAndOnlyActions(): void
    {
        $app = $this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => "boxes: []\n"], plugins: [WidgetPlugin::class => []]);
        self::assertStringNotContainsString('dashboard-widget"', $html = $this->html($app));
        self::assertStringContainsString('<ul class="cards">', $html, 'cards have their own list');
        self::assertArrayHasKey('core:review', $this->boxes($this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => "actions: []\n"])));
    }

    public function testMistakesAreLoggedAndLeftOut(): void
    {
        $app = $this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => "boxes:\n  - core:weather\n  - nonsense\n  - 5\n  - { box: \"core:review\", size: huge }\n"]);
        self::assertSame(['core:review' => 'full'], $this->boxes($app));
        foreach (['entry 1 of `boxes` is not known', 'entry 2 of', 'entry 3 of', 'entry 4 of `boxes`: size is one of'] as $line) {
            self::assertTrue($this->log->hasWarningThatContains($line), $line);
        }
        self::assertArrayHasKey('core:review', $this->boxes($this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => "boxes: { a: b }\n"])));
    }

    // ─── Continue where you left off ───

    public function testOwnSavesNewestFirstOncePerEntry(): void
    {
        $app = $this->app(Role::EDITOR);
        self::assertSame([], $this->rows($app, 'recent-entries'));
        $this->save($this->as(1), 'about', 'About us');
        $res = $this->post($this->as(1), '/admin/collections/products/chair/update', ['title' => 'Oak chair', 'slug' => 'chair'], '/admin/collections/products/chair/edit');
        self::assertContains($res->getStatusCode(), [302, 303]);
        $this->save($this->as(2), 'quiet', 'Somebody else');
        $this->save($this->as(1), 'blog/post', 'A post');
        $this->save($this->as(1), 'about', 'About us two');

        self::assertSame([
            'About us two → /admin/pages/about/edit',
            'A post → /admin/pages/blog/post/edit',
            'Oak chair → /admin/collections/products/chair/edit',
        ], $this->rows($this->as(1), 'recent-entries'));
        self::assertSame(['Somebody else → /admin/pages/quiet/edit'], $this->rows($this->as(2), 'recent-entries'));
    }

    public function testRenamesMovesAndDeletesOfOthersAreFollowed(): void
    {
        $this->app(Role::EDITOR);
        $this->save($this->as(1), 'about', 'About');
        $this->save($this->as(1), 'quiet', 'Quiet');
        $this->save($this->as(1), 'blog/post', 'Post');
        $this->post($this->as(1), '/admin/collections/products/chair/update', ['title' => 'Chair', 'slug' => 'chair'], '/admin/collections/products/chair/edit');

        // Another account renames the parent and the item, moves one page, deletes another.
        $this->save($this->as(2), 'blog', 'Blog', ['slug' => 'news', 'parent' => '/']);
        $this->post($this->as(2), '/admin/collections/products/chair/update', ['title' => 'Chair', 'slug' => 'armchair'], '/admin/collections/products/chair/edit');
        $this->post($this->as(2), '/admin/pages/reorder', ['parent' => '/news', 'order' => ['post', 'quiet'], 'moved' => ['from' => '/quiet']], '/admin/pages');
        $this->post($this->as(2), '/admin/pages/about/delete', [], '/admin/pages');

        self::assertSame([
            'Chair → /admin/collections/products/armchair/edit',
            'Post → /admin/pages/news/post/edit',
            'Quiet → /admin/pages/news/quiet/edit',
        ], $this->rows($this->as(1), 'recent-entries'));

        // A new page at the deleted one's address is not the old one.
        @mkdir($this->site->dir . '/' . self::PAGES . 'about', 0775, true);
        $this->site->write(self::PAGES . 'about/page.txt', self::page('Another about'));
        self::assertCount(3, $this->rows($this->as(1), 'recent-entries'));
    }

    public function testDeletingTheHomepageLeavesTheOtherPages(): void
    {
        $this->app(Role::EDITOR);
        $this->save($this->as(1), 'about', 'About');
        $this->save($this->as(1), '~', 'Start', ['slug' => '']);
        self::assertSame(['Start → /admin/pages/~/edit', 'About → /admin/pages/about/edit'], $this->rows($this->as(1), 'recent-entries'));

        // Only the homepage's own file goes, not the pages in the folders next to it.
        self::assertSame(302, $this->post($this->as(2), '/admin/pages/~/delete', [], '/admin/pages')->getStatusCode());
        self::assertSame(['About → /admin/pages/about/edit'], $this->rows($this->as(1), 'recent-entries'));
    }

    public function testEntriesTheUserMayNoLongerOpenAreLeftOut(): void
    {
        $this->app(Role::EDITOR);
        $this->save($this->as(1), 'about', 'About');
        $this->save($this->as(1), 'quiet', 'Quiet');
        $this->site->write(self::PAGES . 'about/page.txt', self::page('Secret', "Roles: admin\n"));
        self::assertSame(['Quiet → /admin/pages/quiet/edit'], $this->rows($this->as(1), 'recent-entries'));
    }

    public function testTranslationsAreEntriesOfTheirOwn(): void
    {
        $this->app(Role::EDITOR, [], ['languages' => ['cs' => ['label' => 'Česky'], 'en' => ['label' => 'English']]]);
        $this->save($this->as(1), 'about', 'O nás');
        $this->save($this->as(1), 'about', 'About us', [], 'en');
        self::assertSame(['About us [EN] → /admin/pages/about/edit?lang=en', 'O nás → /admin/pages/about/edit'], $this->rows($this->as(1), 'recent-entries'));

        $this->post($this->as(1), '/admin/pages/about/delete?lang=en', [], '/admin/pages/about/edit?lang=en');
        self::assertSame(['O nás → /admin/pages/about/edit'], $this->rows($this->as(1), 'recent-entries'));
    }

    public function testAContributorsRevisionSaveCounts(): void
    {
        $this->app(Role::CONTRIBUTOR, [
            self::PAGES . 'about/page.txt' => self::page('About', "CreatedBy: 1\n"),
            'site/content/collections/products/chair/item.txt' => self::page('Chair', "CreatedBy: 1\n"),
        ]);
        $this->save($this->as(1, Role::CONTRIBUTOR), 'about', 'Proposal', ['review' => 'draft']);
        $this->post($this->as(1, Role::CONTRIBUTOR), '/admin/collections/products/chair/update', ['title' => 'Other chair', 'slug' => 'chair', 'review' => 'draft'], '/admin/collections/products/chair/edit');
        self::assertFileExists($this->site->dir . '/' . self::PAGES . 'about/page.pending.txt');
        self::assertSame(['Chair → /admin/collections/products/chair/edit', 'About → /admin/pages/about/edit'],
            $this->rows($this->as(1, Role::CONTRIBUTOR), 'recent-entries'));
    }

    public function testDamagedStoredListIsIgnored(): void
    {
        $app = $this->app(Role::EDITOR);
        $this->html($app);
        $prefs = $this->container->get(\Station0\Service\UserPrefs::class);
        foreach (['not json', '{"a":1}', '[1,{"e":"page:/about"},{"e":"page:/quiet","l":"","t":5}]'] as $i => $value) {
            $prefs->set(1, 'recent', $value);
            self::assertCount($i === 2 ? 1 : 0, $this->rows($this->as(1), 'recent-entries'));
        }
    }

    // ─── Coming up ───

    public function testComingUpListsTheNextTwoWeeksSoonestFirst(): void
    {
        $in = static fn (string $when): string => date('Y-m-d H:i', strtotime($when));
        $app = $this->app(Role::EDITOR, [
            self::PAGES . 'about/page.txt'     => self::page('Later', 'PublishAt: ' . $in('+10 days') . "\n"),
            self::PAGES . 'quiet/page.txt'     => self::page('Both', 'PublishAt: ' . $in('+2 days') . "\nExpireAt: " . $in('+12 days') . "\n"),
            self::PAGES . 'far/page.txt'       => self::page('Too far', 'PublishAt: ' . $in('+20 days') . "\n"),
            self::PAGES . 'past/page.txt'      => self::page('Past', 'PublishAt: ' . $in('-1 day') . "\n"),
            self::PAGES . 'draft/page.txt'     => self::page('Draft', 'PublishAt: ' . $in('+1 day') . "\n", 'draft'),
            self::PAGES . 'draft/sub/page.txt' => self::page('Under a draft', 'PublishAt: ' . $in('+1 day') . "\n"),
            self::PAGES . 'quiet/sub/page.txt' => self::page('Under a scheduled one', 'ExpireAt: ' . $in('+3 days') . "\n"),
            self::PAGES . 'secret/page.txt'    => self::page('Secret', "Roles: admin\nPublishAt: " . $in('+1 day') . "\n"),
            'site/content/collections/products/chair/item.txt' => self::page('Chair', 'ExpireAt: ' . $in('+1 day') . "\n"),
        ]);
        self::assertSame([
            'Chair → /admin/collections/products/chair/edit',
            'Both → /admin/pages/quiet/edit',
            'Under a scheduled one → /admin/pages/quiet/sub/edit',
            'Later → /admin/pages/about/edit',
            'Both → /admin/pages/quiet/edit',
        ], $this->rows($app, 'upcoming'));
        self::assertSame(3, substr_count($this->html($this->as(1)), '<span class="tag planned">expires</span>'));
        self::assertSame([], $this->rows($this->app(Role::EDITOR), 'upcoming'));
    }

    public function testComingUpNamesATranslationOnlyWithADateOfItsOwn(): void
    {
        $date = date('Y-m-d H:i', strtotime('+2 days'));
        $app  = $this->app(Role::EDITOR, [
            self::PAGES . 'about/page.txt'    => self::page('O nás', "PublishAt: {$date}\n"),
            self::PAGES . 'about/page.en.txt' => "Title: About us\n---\n",
            self::PAGES . 'quiet/page.txt'    => self::page('Ticho'),
            self::PAGES . 'quiet/page.en.txt' => self::page('Quiet', "PublishAt: {$date}\n"),
        ], ['languages' => ['cs' => ['label' => 'Česky'], 'en' => ['label' => 'English']]]);
        self::assertSame(['O nás → /admin/pages/about/edit', 'Quiet [EN] → /admin/pages/quiet/edit?lang=en'], $this->rows($app, 'upcoming'));
    }

    public function testComingUpIsCutAndSaysHowManyAreLeft(): void
    {
        $files = [];
        for ($i = 1; $i <= 12; $i++) {
            $files[self::PAGES . "p{$i}/page.txt"] = self::page("P{$i}", 'PublishAt: ' . date('Y-m-d H:i', time() + $i * 3600) . "\n");
        }
        $app = $this->app(Role::EDITOR, $files);
        self::assertCount(10, $this->rows($app, 'upcoming'));
        self::assertStringContainsString('and 2 more in the next 14 days', $this->html($this->as(1)));
    }

    // ─── dashboard.js ───

    public function testBoxesLoadFailRetryAndDisappearInTheBrowser(): void
    {
        $box  = static fn (string $id): string => "<article class=\"dashboard-widget\" id=\"{$id}\"><div class=\"dashboard-widget-body is-loading\" aria-busy=\"true\" data-box-src=\"/{$id}\"><p>…</p></div></article>";
        $file = sys_get_temp_dir() . '/s0-dashboard-' . bin2hex(random_bytes(4)) . '.html';
        file_put_contents($file, '<!DOCTYPE html><meta charset="utf-8"><section class="dashboard-widgets" data-loading="Loading" data-failed="Failed" data-retry="Again">'
            . $box('good') . $box('none') . $box('login') . $box('later') . '</section><script>
            let tries = 0;
            window.fetch = (url, opts) => {
                const r = (status, text) => Promise.resolve({ status, text: () => Promise.resolve(text) });
                if (url === "/good") return r(200, "<b>numbers " + opts.redirect + "</b>");
                if (url === "/none") return r(204, "");
                if (url === "/login") return r(0, "");          // a redirect, not followed
                return ++tries === 1 ? Promise.reject(new Error("offline")) : r(200, "<i>second try</i>");
            };
            setTimeout(() => document.querySelector("#later button").click(), 200);
            </script><script>' . file_get_contents(dirname(__DIR__, 2) . '/admin/assets/dashboard.js') . '</script>');
        try {
            $dom = $this->dumpDom('file://' . $file);
        } finally {
            unlink($file);
        }
        self::assertStringContainsString('<article class="dashboard-widget" id="good"><div class="dashboard-widget-body" data-box-src="/good"><b>numbers manual</b></div></article>', $dom);
        self::assertStringNotContainsString('id="none"', $dom);
        self::assertStringContainsString('<p class="muted">Failed <button type="button" class="btn btn-sm">Again</button></p>', $dom);
        self::assertStringContainsString('<i>second try</i>', $dom);
        self::assertStringNotContainsString('aria-busy', explode('<script>', $dom)[0]);
    }
}
