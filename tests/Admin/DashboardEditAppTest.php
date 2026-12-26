<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use Delight\Auth\UserManager;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\DashboardLayout;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\Fixtures\WidgetPlugin;
use Station0\Tests\Plugin\TestSite;

/**
 * Edit mode of the dashboard: layouts for everyone, a role and oneself
 * (DashboardLayout, UserDashboard, DashboardEditor), who may change what,
 * conflicts, the file's comments, dashboard-edit.js.
 */
final class DashboardEditAppTest extends TestCase
{
    use BootsApp;
    use HeadlessChrome;

    private const FILE = 'site/content/_dashboard.yaml';
    private const EDIT = '/admin/dashboard/edit';

    private function app(int $role = Role::ADMIN, ?string $file = null, array $files = [], array $plugins = [WidgetPlugin::class => []]): App
    {
        return $this->boot($plugins, $role, null, function (TestSite $site) use ($file, $files): void {
            foreach (($file !== null ? [self::FILE => $file] : []) + $files as $path => $text) {
                @mkdir(dirname($site->dir . '/' . $path), 0775, true);
                $site->write($path, $text);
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

    private function file(): ?string
    {
        $path = $this->site->dir . '/' . self::FILE;
        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    private function html(App $app, string $url = '/admin', int $status = 200): string
    {
        $res = $this->get($app, $url);
        self::assertSame($status, $res->getStatusCode());
        return (string) $res->getBody();
    }

    /** @return list<string> box ids on the dashboard, in order */
    private function boxes(App $app): array
    {
        preg_match_all('~<article class="dashboard-widget size-\w+"[^>]*data-box="([^"]+)"~', $this->html($app), $m);
        return $m[1];
    }

    /** @return array{0: list<string>, 1: list<string>, 2: list<string>} boxes, boxes to add, those of them marked new */
    private function editor(App $app, string $for): array
    {
        $html = explode('<template', $this->html($app, self::EDIT . '?for=' . $for))[0];
        preg_match_all('~<li class="dashboard-widget dash-tile[^>]*data-box="([^"]+)"~', $html, $listed);
        preg_match_all('~<option data-box="([^"]+)"[^>]*?( data-new)?>~', $html, $more);
        return [$listed[1], $more[1], array_values(array_filter($more[1], static fn (string $id, int $i): bool => $more[2][$i] !== '', ARRAY_FILTER_USE_BOTH))];
    }

    /** Save as the form does; version from the form unless given. */
    private function save(App $app, string $for, array $actions, array $boxes, array $more = []): \Psr\Http\Message\ResponseInterface
    {
        $url = self::EDIT . '?for=' . $for;
        preg_match('/name="base_version" value="([^"]*)"/', (string) $this->get($app, $url)->getBody(), $v);
        return $this->post($app, self::EDIT, $more + [
            'for' => $for, 'layout' => json_encode(['actions' => $actions, 'boxes' => $boxes]), 'base_version' => $v[1] ?? '',
        ]);
    }

    private const CARDS = ['page-count', 'new-page', 'users'];

    // ─── Who may open and save what ───

    public function testOnlyAdminsArrangeForOthersAndTickedRolesForThemselves(): void
    {
        self::assertStringContainsString('id="dashboard-adjust"', $this->html($this->app()));
        $app = $this->as(2);
        self::assertStringNotContainsString('id="dashboard-adjust"', $this->html($app));
        foreach (['', '?for=me', '?for=everyone', '?for=editor'] as $query) {
            $this->html($app, self::EDIT . $query, 403);
        }
        foreach (['me', 'everyone', 'editor'] as $for) {
            self::assertSame(403, $this->save($app, $for, [], [])->getStatusCode(), $for);
            self::assertSame(403, $this->post($app, '/admin/dashboard/reset', ['for' => $for])->getStatusCode(), $for);
        }
        self::assertNull($this->file());

        $this->app(file: "may_adjust: [editor]\n");
        $html = $this->html($this->as(2), self::EDIT);
        self::assertStringContainsString('name="for" value="me"', $html);
        self::assertStringNotContainsString('id="dashboard-scopes"', $html, 'nothing to switch to');
        self::assertStringNotContainsString('may_adjust[]', $html);
        $this->html($this->as(2), self::EDIT . '?for=everyone', 403);
        $this->html($this->as(1, Role::ADMIN), self::EDIT . '?for=me', 403);
        $this->html($this->as(1, Role::ADMIN), self::EDIT . '?for=member', 403);
    }

    // ─── Everyone, a role ───

    public function testAdminSavesForEveryoneAndForARole(): void
    {
        $app = $this->app();
        $res = $this->save($app, 'everyone', ['new-page', ['collection' => 'products']], ['core:recent', ['box' => 'widgets:third', 'size' => 'full'], 'core:review'], ['may_adjust' => ['', 'editor', 'nobody']]);
        self::assertSame([303, '/admin/dashboard/edit?for=everyone&saved=1'], [$res->getStatusCode(), $res->getHeaderLine('Location')]);
        self::assertSame(<<<'YAML'
            actions:
              - new-page
              - collection: products
            boxes:
              - 'core:recent'
              - box: 'widgets:third'
                size: full
              - 'core:review'
            hidden:
              - 'core:drafts'
              - 'core:upcoming'
              - 'widgets:hello'
              - 'widgets:admins'
              - 'widgets:quiet'
              - 'widgets:broken'
              - 'widgets:no-template'
            may_adjust:
              - editor

            YAML, $this->file());
        self::assertSame(['widgets:third', 'core:review'], $this->boxes($this->as(1, Role::ADMIN)));

        // The role: only the boxes differ, so the cards go on following.
        $res = $this->save($this->as(1, Role::ADMIN), 'editor', ['new-page', ['collection' => 'products']], ['widgets:hello']);
        self::assertSame(303, $res->getStatusCode());
        $layout = new DashboardLayout($this->site->dir . '/' . self::FILE);
        self::assertSame([['box' => 'widgets:hello', 'size' => null]], $layout->boxes('editor'));
        self::assertSame($layout->actions(), $layout->actions('editor'));
        self::assertStringNotContainsString("  editor:\n    actions", (string) $this->file());
        self::assertSame(['widgets:hello'], $this->boxes($this->as(2)));
        self::assertSame(['widgets:third', 'core:review'], $this->boxes($this->as(1, Role::ADMIN)), 'other roles as before');
        self::assertStringContainsString('<span class="tag subtle">own</span>', $this->html($this->as(1, Role::ADMIN), self::EDIT . '?for=everyone'));

        // Back: the role follows everyone, everyone the built-in dashboard.
        $this->post($this->as(1, Role::ADMIN), '/admin/dashboard/reset', ['for' => 'editor'], self::EDIT);
        self::assertStringNotContainsString('roles:', (string) $this->file());
        self::assertSame(['widgets:third', 'core:review'], $this->boxes($this->as(2)));
        $this->post($this->as(1, Role::ADMIN), '/admin/dashboard/reset', ['for' => 'everyone'], self::EDIT . '?for=everyone');
        self::assertSame("may_adjust:\n  - editor\n", $this->file(), 'who may adjust stays');
    }

    public function testSavingWithoutAChangeStoresNothing(): void
    {
        $app = $this->app();
        self::assertSame(303, $this->save($app, 'everyone', self::CARDS, ['core:review', 'core:drafts', 'core:recent', 'core:upcoming', 'widgets:hello', 'widgets:admins', 'widgets:third', 'widgets:quiet', 'widgets:broken', 'widgets:no-template'], ['may_adjust' => ['']])->getStatusCode());
        self::assertNull($this->file());
    }

    public function testCommentsOutsideTheChangedPartsStay(): void
    {
        $file = "# Our dashboard\n\nactions: # cards\n  - new-page\n\n# Boxes of the office\nboxes:\n- core:review   # first\n# end of boxes\nother: kept\n";
        $app  = $this->app(file: $file);
        $this->save($app, 'everyone', ['new-page'], ['widgets:hello']);
        $text = (string) $this->file();
        self::assertStringStartsWith("# Our dashboard\n\nactions: # cards\n  - new-page\n\n# Boxes of the office\nboxes:\n  - 'widgets:hello'\n# end of boxes\nother: kept\nhidden:\n", $text);
    }

    public function testABrokenFileIsNeverOverwritten(): void
    {
        $broken = "boxes: [core:recent\nactions: {\n";
        $app    = $this->app(file: $broken);
        $html   = $this->html($app, self::EDIT);
        self::assertStringContainsString('id="dashboard-file-problem"', $html);
        self::assertStringContainsString('data-locked', $html);
        self::assertSame(500, $this->save($this->reboot(), 'everyone', [], [])->getStatusCode());
        self::assertSame(500, $this->post($this->reboot(), '/admin/dashboard/reset', ['for' => 'everyone'])->getStatusCode());
        self::assertSame($broken, $this->file());
    }

    public function testMalformedPostsAreRefused(): void
    {
        $app = $this->app();
        foreach (['', 'nonsense', '{"actions":[]}', '{"actions":[],"boxes":["core:weather"]}', '{"actions":[{"link":"javascript:alert(1)"}],"boxes":[]}',
            '{"actions":[{"page":["x"]}],"boxes":[]}', '{"actions":[],"boxes":[{"box":"core:recent","size":"huge"}]}'] as $layout) {
            self::assertSame(422, $this->post($app, self::EDIT, ['for' => 'everyone', 'layout' => $layout], self::EDIT)->getStatusCode(), $layout);
        }
        self::assertSame(422, $this->post($app, self::EDIT, ['for' => 'everyone', 'layout' => ['x']], self::EDIT)->getStatusCode());
        self::assertNull($this->file());
    }

    // ─── Conflicts ───

    public function testAChangeInBetweenIsAConflictOnlyForTheSameLayout(): void
    {
        $app = $this->app(file: "boxes: ['core:review']\n");
        $old = (new DashboardLayout($this->site->dir . '/' . self::FILE))->version(null);
        $this->save($app, 'everyone', self::CARDS, ['widgets:hello']);
        $now = $this->file();

        $res = $this->save($this->reboot(), 'everyone', self::CARDS, ['widgets:third'], ['base_version' => $old]);
        self::assertSame(409, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertStringContainsString('name="force_overwrite"', $html);
        self::assertStringContainsString('data-box="widgets:third" data-default="third"', explode('</ul>', explode('data-list="boxes"', $html)[1])[0], 'the input is kept');
        self::assertStringContainsString('name="base_version" value="' . $old . '"', $html);
        self::assertStringContainsString('data-unsaved="1"', $html);
        self::assertSame($now, $this->file());

        // A role's layout is another thing: no conflict with it.
        $version = (new DashboardLayout($this->site->dir . '/' . self::FILE))->version('editor');
        $this->save($this->reboot(), 'everyone', self::CARDS, ['core:review']);
        self::assertSame(303, $this->save($this->reboot(), 'editor', self::CARDS, ['core:recent'], ['base_version' => $version])->getStatusCode());
        self::assertSame(303, $this->save($this->reboot(), 'everyone', self::CARDS, ['widgets:third'], ['base_version' => $old, 'force_overwrite' => '1'])->getStatusCode());
        self::assertSame([['box' => 'widgets:third', 'size' => null]], (new DashboardLayout($this->site->dir . '/' . self::FILE))->boxes());
    }

    // ─── Own copies ───

    public function testAnOwnCopyIsSeenByItsOwnerAloneAndOnlyWhileTheRoleIsTicked(): void
    {
        $this->app(file: "boxes: ['core:review', 'widgets:hello']\nmay_adjust: [editor]\n");
        $res = $this->save($this->as(2), 'me', ['new-page'], ['widgets:third', 'core:review']);
        self::assertSame([303, '/admin'], [$res->getStatusCode(), $res->getHeaderLine('Location')]);
        self::assertSame(['widgets:third', 'core:review'], $this->boxes($this->as(2)));
        self::assertSame(['core:review', 'widgets:hello'], $this->boxes($this->as(3)));
        self::assertStringNotContainsString('own', (string) $this->file(), 'nothing of it in the site file');

        $this->site->write(self::FILE, "boxes: ['core:review', 'widgets:hello']\n");
        self::assertSame(['core:review', 'widgets:hello'], $this->boxes($this->as(2)), 'unticked: unused');
        self::assertStringNotContainsString('id="dashboard-outdated"', $this->html($this->as(2)));
        $this->site->write(self::FILE, "boxes: ['core:review', 'widgets:hello']\nmay_adjust: [editor]\n");
        self::assertSame(['widgets:third', 'core:review'], $this->boxes($this->as(2)), 'ticked again: back');

        $this->post($this->as(2), '/admin/dashboard/reset', ['for' => 'me'], self::EDIT);
        self::assertSame(['core:review', 'widgets:hello'], $this->boxes($this->as(2)));
        self::assertNull($this->container->get(\Station0\Service\UserPrefs::class)->get(2, 'dashboard'));
    }

    public function testRightsHoldWhateverACopySays(): void
    {
        $this->app(file: "actions: ['users', 'new-page', {page: /secret}]\nmay_adjust: [editor]\n", files: [
            'site/content/pages/secret/page.txt' => "Title: Top secret\nStatus: published\nRoles: admin\nAllowedChildTemplates: page\n---\n",
        ]);
        $html = $this->html($this->as(2), self::EDIT);
        self::assertStringNotContainsString('ecret', $html, 'neither the title nor the path');
        self::assertStringNotContainsString('widgets:admins', $html);
        self::assertStringNotContainsString('&quot;users&quot;', $html);
        // Posted anyway: stored, never shown.
        $this->save($this->as(2), 'me', ['users', ['page' => '/secret'], 'new-page'], ['widgets:admins', 'core:drafts', 'core:review']);
        self::assertSame(['core:review'], $this->boxes($this->as(2)));
        self::assertStringNotContainsString('ecret', $this->html($this->as(2)));
        self::assertStringNotContainsString('Top secret', $this->html($this->as(2), self::EDIT));
    }

    public function testAChangedSiteLayoutIsAnnouncedUntilKeptOrReset(): void
    {
        $this->app(file: "boxes: ['core:review']\nmay_adjust: [editor]\n");
        $this->save($this->as(2), 'me', ['page-count', 'new-page'], ['widgets:third']);
        $note = fn (): bool => str_contains($this->html($this->as(2)), 'id="dashboard-outdated"');
        self::assertFalse($note());

        // The copy has boxes only: other cards are simply there.
        $this->site->write(self::FILE, "actions: ['new-page']\nboxes: ['core:review']\nmay_adjust: [editor]\n");
        self::assertFalse($note());
        self::assertStringNotContainsString('<span class="big">', $this->html($this->as(2)));

        $this->site->write(self::FILE, "boxes: ['core:review', 'widgets:hello']\nmay_adjust: [editor]\n");
        self::assertTrue($note());
        self::assertSame(['widgets:third'], $this->boxes($this->as(2)), 'the copy stays');
        self::assertSame(303, $this->post($this->as(2), '/admin/dashboard/keep', [])->getStatusCode());
        self::assertFalse($note());

        // The same as the copy: nothing to say.
        $this->site->write(self::FILE, "boxes: ['widgets:third']\nmay_adjust: [editor]\n");
        self::assertFalse($note());
    }

    public function testTwoTabsOfOneUserConflict(): void
    {
        $this->app(file: "may_adjust: [editor]\n");
        preg_match('/name="base_version" value="([^"]*)"/', $this->html($this->as(2), self::EDIT), $v);
        $this->save($this->as(2), 'me', self::CARDS, ['core:review']);
        self::assertSame(409, $this->save($this->as(2), 'me', self::CARDS, ['widgets:hello'], ['base_version' => $v[1]])->getStatusCode());
        self::assertSame(['core:review'], $this->boxes($this->as(2)));
    }

    public function testRenamedPagesAreFollowedEverywhereWithoutANote(): void
    {
        $this->app(file: "actions: [{page: /blog}]\nroles:\n  editor:\n    actions: [{page: /blog/post}, new-page]  # theirs\nmay_adjust: [editor]\n");
        $this->save($this->as(2), 'me', [['page' => '/blog'], 'page-count'], ['core:review']);
        $res = $this->post($this->as(1, Role::ADMIN), '/admin/pages/blog/update', ['title' => 'News', 'slug' => 'news', 'parent' => '/', 'body' => 'x'], '/admin/pages/blog/edit');
        self::assertContains($res->getStatusCode(), [302, 303]);

        self::assertSame("actions: [{page: /news}]\nroles:\n  editor:\n    actions: [{page: /news/post}, new-page]  # theirs\nmay_adjust: [editor]\n", $this->file());
        $html = $this->html($this->as(2));
        self::assertStringContainsString('/admin/pages/new?parent=%2Fnews"', $html);
        self::assertStringNotContainsString('id="dashboard-outdated"', $html);
    }

    // ─── New, gone ───

    public function testBoxesAddedLaterAreMarkedNewAndGoneOnesShowInTheEditorOnly(): void
    {
        $file = "actions: [{page: /gone}, {collection: gone}]\nboxes: ['core:review', 'analytics:traffic']\nhidden: ['core:drafts', 'core:recent', 'core:upcoming', 'widgets:hello']\n";
        $app  = $this->app(file: $file);
        self::assertSame(['core:review'], $this->boxes($app));
        self::assertStringNotContainsString('not found', $this->html($this->reboot()));
        [$listed, $more, $new] = $this->editor($this->reboot(), 'everyone');
        self::assertSame(['core:review', 'analytics:traffic'], $listed);
        self::assertSame(['widgets:admins', 'widgets:third', 'widgets:quiet', 'widgets:broken', 'widgets:no-template'], $new);
        self::assertSame($new, array_slice($more, 0, 5), 'new ones first');
        self::assertSame(3, substr_count(explode('<template', $this->html($this->reboot(), self::EDIT))[0], '<span class="tag gone">not found</span>'));

        // By hand, without `hidden`: unknown, so nothing is called new.
        $this->site->write(self::FILE, "boxes: ['core:review']\n");
        self::assertSame([], $this->editor($this->reboot(), 'everyone')[2]);
    }

    public function testLinksKeepTheirLanguages(): void
    {
        $app = $this->app(file: "actions:\n  - link: https://example.com/manual\n    label: { cs: Příručka, en: Manual }\n");
        self::assertStringContainsString('<strong class="dash-tile-label">Manual</strong>', $html = $this->html($app, self::EDIT));
        preg_match('~data-entry="([^"]*manual[^"]*)"~', $html, $m);
        $entry = json_decode(html_entity_decode($m[1]), true);
        $this->save($this->reboot(), 'everyone', [$entry, 'new-page'], ['core:review']);
        self::assertSame(['cs' => 'Příručka', 'en' => 'Manual'], (new DashboardLayout($this->site->dir . '/' . self::FILE))->actions()[0]['label']);
    }

    // ─── dashboard-edit.js ───

    public function testTheFormInTheBrowser(): void
    {
        $app  = $this->app(file: "actions: ['new-page', 'users']\nboxes: ['core:recent', 'core:review', 'widgets:third']\nhidden: ['core:drafts']\n");
        $html = $this->html($app, self::EDIT);
        $root = dirname(__DIR__, 2) . '/admin/assets/';
        $html = (string) preg_replace_callback('~<script src="/admin/assets/([^"?]+)[^"]*"[^>]*></script>~', static fn (array $m): string => '<script>' . file_get_contents($root . $m[1]) . '</script>', $html);
        $html = (string) preg_replace('~<link[^>]*>~', '', $html);
        $test = <<<'JS'
            <script>
            const f = document.getElementById('dashboard-form'), out = [], $ = s => f.querySelector(s);
            const show = name => out.push(name + ' ' + f.elements.layout.value + ' save=' + !document.getElementById('save-btn').disabled);
            const wait = () => new Promise(r => setTimeout(r, 600));
            (async () => {
                show('start');
                $('[data-box="core:recent"] [data-move="1"]').click(); await wait(); show('down');
                out.push('focus ' + document.activeElement.getAttribute('aria-label') + ' | ' + document.getElementById('dash-live').textContent);
                $('[data-box="core:recent"] [data-move="-1"]').click(); await wait(); show('back');
                out.push('edge ' + document.activeElement.getAttribute('aria-label'));
                const s = $('[data-box="widgets:third"] [data-size]'); s.value = 'full'; s.dispatchEvent(new Event('change', {bubbles: true})); await wait(); show('full');
                s.value = 'third'; s.dispatchEvent(new Event('change', {bubbles: true}));
                $('[data-box="core:review"] [data-remove]').click();
                const add = $('[data-add="boxes"] select'); add.value = [...add.options].find(o => o.dataset.box === 'core:review').value;
                $('[data-add="boxes"] button').click(); await wait(); show('again');
                const url = $('[data-link="url"]'), label = $('[data-link="label"]');
                url.value = 'javascript:alert(1)'; $('[data-add-link] button').click(); out.push('valid ' + url.checkValidity());
                url.value = 'https://example.com/a'; url.dispatchEvent(new Event('input', {bubbles: true}));
                label.value = 'A <b>'; label.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true})); await wait(); show('link');
                document.body.innerHTML = '<pre id="out"></pre>'; document.getElementById('out').textContent = out.join('\n');
            })();
            </script>
            JS;
        $file = sys_get_temp_dir() . '/s0-dash-edit-' . bin2hex(random_bytes(4)) . '.html';
        file_put_contents($file, str_replace('</body>', self::signedInStub() . $test . '</body>', $html));
        try {
            $dom = $this->dumpDom('file://' . $file);
        } finally {
            unlink($file);
        }
        self::assertSame(1, preg_match('~<pre id="out">(.*?)</pre>~s', $dom, $m), 'the script ran');
        $start = '{"actions":["new-page","users"],"boxes":["core:recent","core:review","widgets:third"]}';
        self::assertSame([
            "start {$start} save=false",
            'down {"actions":["new-page","users"],"boxes":["core:review","core:recent","widgets:third"]} save=true',
            'focus Move down: Continue where you left off | Continue where you left off moved to position 2 of 3.',
            "back {$start} save=false",
            'edge Move down: Continue where you left off',
            'full {"actions":["new-page","users"],"boxes":["core:recent","core:review",{"box":"widgets:third","size":"full"}]} save=true',
            'again {"actions":["new-page","users"],"boxes":["core:recent","widgets:third","core:review"]} save=true',
            'valid false',
            'link {"actions":["new-page","users",{"link":"https://example.com/a","label":"A <b>"}],"boxes":["core:recent","widgets:third","core:review"]} save=true',
        ], explode("\n", html_entity_decode($m[1])));
    }
}
