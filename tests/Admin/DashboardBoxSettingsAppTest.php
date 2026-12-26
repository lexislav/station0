<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use Delight\Auth\UserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\Registrar;
use Station0\Service\DashboardLayout;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\Fixtures\BoxSettingsPlugin;
use Station0\Tests\Plugin\TestSite;

/** Settings of one dashboard box, several copies of a box (WidgetSettings, DashboardBoxes, the edit mode). */
final class DashboardBoxSettingsAppTest extends TestCase
{
    use BootsApp;
    use HeadlessChrome;

    private const FILE = 'site/content/_dashboard.yaml';
    private const EDIT = '/admin/dashboard/edit';

    private function app(?string $file = null, int $role = Role::ADMIN): App
    {
        return $this->boot([BoxSettingsPlugin::class => []], $role, null, function (TestSite $site) use ($file): void {
            $pages = [
                'news'     => "Title: News\nStatus: published\nAllowedChildTemplates: page\n---\n",
                'news/one' => "Title: One\nStatus: published\n---\n",
                'secret'   => "Title: Top secret\nStatus: published\nRoles: admin\nAllowedChildTemplates: page\n---\n",
            ];
            foreach ($pages as $path => $text) {
                @mkdir($site->dir . '/site/content/pages/' . $path, 0775, true);
                $site->write("site/content/pages/{$path}/page.txt", $text);
            }
            if ($file !== null) {
                $site->write(self::FILE, $file);
            }
        });
    }

    private function as(int $id, int $role = Role::EDITOR): App
    {
        $app = $this->reboot($role);
        $_SESSION[UserManager::SESSION_FIELD_USER_ID] = $id;
        return $app;
    }

    private function html(App $app, string $url = '/admin'): string
    {
        $res = $this->get($app, $url);
        self::assertSame(200, $res->getStatusCode());
        return html_entity_decode((string) $res->getBody());
    }

    private function save(App $app, string $for, array $boxes): int
    {
        preg_match('/name="base_version" value="([^"]*)"/', $this->html($app, self::EDIT . '?for=' . $for), $v);
        return $this->post($app, self::EDIT, ['for' => $for, 'base_version' => $v[1],
            'layout' => json_encode(['actions' => ['page-count', 'new-page', 'users'], 'boxes' => $boxes])])->getStatusCode();
    }

    private function layout(): DashboardLayout
    {
        return new DashboardLayout($this->site->dir . '/' . self::FILE);
    }

    public function testABoxCanBeThereTwiceWithItsOwnSettings(): void
    {
        $html = $this->html($this->app("boxes:\n  - box: boxes:list\n    settings: {stream: /news/, count: 3, dates: true}\n  - boxes:list\n  - {box: boxes:late, settings: {stream: /news, note: 'a & b'}}\n  - boxes:list\n"));
        self::assertSame(1, preg_match('~id="widget-boxes-list".*?</article>~s', $html, $first));
        self::assertStringContainsString('List: News</h2>', $first[0]);
        self::assertStringContainsString('set {"stream":"/news","count":3,"kind":"a","dates":true,"note":""}', $first[0]);
        self::assertSame(1, preg_match('~id="widget-boxes-list-2".*?</article>~s', $html, $second));
        self::assertStringContainsString('List</h2>', $second[0]);
        self::assertStringContainsString('set {"stream":"","count":5,"kind":"a","dates":false,"note":""}', $second[0]);
        self::assertStringNotContainsString('widget-boxes-list-3', $html, 'the same box with the same settings counts once');

        // The lazy one asks with its settings.
        self::assertSame(1, preg_match('~data-box-src="([^"]+)"~', $html, $src));
        self::assertSame('/admin/dashboard/box/boxes/late?size=half&settings%5Bnote%5D=a%20%26%20b&settings%5Bstream%5D=%2Fnews', $src[1]);
        parse_str((string) parse_url($src[1], PHP_URL_QUERY), $query);
        self::assertSame(['note' => 'a & b', 'stream' => '/news'], $query['settings']);
        self::assertStringContainsString('"stream":"/news","count":5,"kind":"a","dates":false,"note":"a & b"', $this->html($this->reboot(), $src[1]));
    }

    public function testAWidgetWithoutSettingsIsCalledAsBeforeAndAnOptionalOneWaits(): void
    {
        $html = $this->html($this->app());
        self::assertStringContainsString('untouched', $html);
        self::assertStringContainsString('widget-boxes-list', $html);
        self::assertStringNotContainsString('widget-boxes-late', $html);
        self::assertStringContainsString('<option data-box="boxes:late"', $this->html($this->reboot(), self::EDIT));
    }

    public function testValuesAFieldDoesNotAllowCountAsNotSet(): void
    {
        $html = $this->html($this->app("boxes:\n  - box: boxes:list\n    settings: {count: 99, kind: z, other: 1}\n"));
        self::assertStringContainsString('set {"stream":"","count":5,"kind":"a","dates":false,"note":""}', $html);
        $res = $this->html($this->reboot(), '/admin/dashboard/box/boxes/late?settings[count]=2.5&settings[kind]=b&settings[x][]=1');
        self::assertStringContainsString('"count":5,"kind":"a"', $res, 'settings that are none: the defaults');
    }

    public function testAStreamClosedToTheUserOrGoneShowsNoBox(): void
    {
        $file = "boxes:\n  - {box: boxes:list, settings: {stream: /secret}}\n  - {box: boxes:list, settings: {stream: /gone}}\n  - core:review\nmay_adjust: [editor]\n";
        self::assertStringContainsString('List: Top secret', $html = $this->html($this->app($file)));
        self::assertStringNotContainsString('/gone', $html);

        $html = $this->html($this->as(2));
        self::assertStringNotContainsString('widget-boxes-list', $html);
        self::assertStringNotContainsString('ecret', $html);
        self::assertStringNotContainsString('ecret', $this->html($this->as(2), self::EDIT), 'neither among the options nor on a tile');
        self::assertSame(404, $this->get($this->as(2), '/admin/dashboard/box/boxes/late?settings[stream]=/secret')->getStatusCode());
        self::assertSame(200, $this->get($this->as(2), '/admin/dashboard/box/boxes/late?settings[stream]=/news')->getStatusCode());

        // The edit mode of an admin names the missing one and keeps it.
        $app = $this->as(1, Role::ADMIN);
        self::assertStringContainsString('<option value="/gone" selected>/gone – not found</option>', $this->html($app, self::EDIT));
        self::assertSame(303, $this->save($app, 'everyone', [['box' => 'boxes:list', 'settings' => ['stream' => '/gone']], 'core:recent']));
        self::assertSame(['stream' => '/gone'], $this->layout()->boxes()[0]['settings']);
    }

    public function testTheEditModeStoresOnlyWhatDiffers(): void
    {
        $app = $this->app();
        self::assertSame(303, $this->save($app, 'everyone', [
            ['box' => 'boxes:list', 'settings' => ['stream' => '/news', 'count' => 5, 'kind' => 'b', 'dates' => false, 'junk' => 1]],
            ['box' => 'boxes:list', 'settings' => ['count' => 5]],
            ['box' => 'gone:box', 'settings' => ['kept' => 'yes']],
        ]));
        self::assertStringStartsWith(<<<'YAML'
            boxes:
              - box: 'boxes:list'
                settings:
                  kind: b
                  stream: /news
              - 'boxes:list'
              - box: 'gone:box'
                settings:
                  kept: 'yes'
            hidden:
            YAML, (string) file_get_contents($this->site->dir . '/' . self::FILE));

        // The same again, defaults spelled out: a role goes on following.
        self::assertSame(303, $this->save($this->reboot(), 'editor', [
            ['box' => 'boxes:list', 'settings' => ['stream' => '/news', 'kind' => 'b', 'count' => 5]], 'boxes:list', ['box' => 'gone:box', 'settings' => ['kept' => 'yes']],
        ]));
        self::assertFalse($this->layout()->isSet('editor'));
        self::assertSame(422, $this->save($this->reboot(), 'everyone', [['box' => 'boxes:list', 'settings' => ['stream' => ['x']]]]));
    }

    public function testARenamedStreamIsFollowedEverywhereWithoutANote(): void
    {
        $this->app("boxes:\n  - {box: boxes:list, settings: {stream: /news}}  # ours\nroles:\n  editor:\n    boxes: [{box: boxes:list, settings: {stream: /news, note: /newsletter}}]\nmay_adjust: [editor]\n");
        self::assertSame(303, $this->save($this->as(2), 'me', [['box' => 'boxes:late', 'settings' => ['stream' => '/news']], 'core:review']));
        $res = $this->post($this->as(1, Role::ADMIN), '/admin/pages/news/update', ['title' => 'Stories', 'slug' => 'stories', 'parent' => '/', 'body' => 'x'], '/admin/pages/news/edit');
        self::assertContains($res->getStatusCode(), [302, 303]);
        self::assertSame("boxes:\n  - {box: boxes:list, settings: {stream: /stories}}  # ours\nroles:\n  editor:\n    boxes: [{box: boxes:list, settings: {stream: /stories, note: /newsletter}}]\nmay_adjust: [editor]\n",
            file_get_contents($this->site->dir . '/' . self::FILE));
        $html = $this->html($this->as(2));
        self::assertStringContainsString('settings%5Bstream%5D=%2Fstories', $html);
        self::assertStringNotContainsString('id="dashboard-outdated"', $html);
    }

    #[DataProvider('badSchemas')]
    public function testBadSettingsAreRefusedWhenDeclared(array $settings): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Registrar(new BoxSettingsPlugin([]), '/admin'))->dashboardWidget('w', 'W', '@x/w.twig', fn (): array => [], settings: $settings);
    }

    public static function badSchemas(): iterable
    {
        yield 'type' => [['a' => ['type' => 'color']]];
        yield 'dot path' => [['a.b' => ['type' => 'text']]];
        yield 'other source' => [['a' => ['type' => 'select', 'options_from' => 'pages']]];
        yield 'no options' => [['a' => ['type' => 'select']]];
    }

    public function testTheFormInTheBrowser(): void
    {
        $html = (string) $this->get($this->app("boxes:\n  - {box: boxes:list, settings: {stream: /news}}\n  - {box: gone:box, settings: {kept: 1}}\n"), self::EDIT)->getBody();
        $root = dirname(__DIR__, 2) . '/admin/assets/';
        $html = (string) preg_replace_callback('~<script src="/admin/assets/([^"?]+)[^"]*"[^>]*></script>~', static fn (array $m): string => '<script>' . file_get_contents($root . $m[1]) . '</script>', $html);
        $html = (string) preg_replace('~<link[^>]*>~', '', $html);
        $test = <<<'JS'
            <script>
            const f = document.getElementById('dashboard-form'), out = [], tile = n => f.querySelectorAll('[data-list="boxes"] > li')[n];
            const wait = () => new Promise(r => setTimeout(r, 600));
            const show = async name => { await wait(); out.push(name + ' ' + JSON.stringify(JSON.parse(f.elements.layout.value).boxes) + ' save=' + !document.getElementById('save-btn').disabled); };
            const set = (n, name, value) => { const el = tile(n).querySelector('[data-setting="' + name + '"]'); if (el.type === 'checkbox') el.checked = value; else el.value = value; el.dispatchEvent(new Event('change', {bubbles: true})); return el; };
            const add = id => { const s = f.querySelector('[data-add="boxes"] select'); s.value = [...s.options].find(o => o.dataset.box === id).value; s.selectedIndex = [...s.options].findIndex(o => o.dataset.box === id); f.querySelector('[data-add="boxes"] button').click(); };
            (async () => {
                await show('start');
                out.push('name ' + tile(0).querySelector('[data-remove]').getAttribute('aria-label'));
                set(0, 'count', '7'); set(0, 'dates', true); set(0, 'stream', ''); await show('set');
                set(0, 'stream', '/news'); set(0, 'dates', false); set(0, 'count', '5'); await show('back');
                out.push('valid ' + set(0, 'count', '10').checkValidity()); set(0, 'count', '5');
                add('boxes:list'); add('boxes:late'); set(2, 'kind', 'b'); set(3, 'note', ' x '); await show('added');
                tile(3).querySelector('[data-remove]').click();
                out.push('on offer ' + [...f.querySelectorAll('[data-add="boxes"] option')].filter(o => o.dataset.box.startsWith('boxes:')).map(o => o.dataset.box).join());
                document.body.innerHTML = '<pre id="out"></pre>'; document.getElementById('out').textContent = out.join('\n');
            })();
            </script>
            JS;
        $file = sys_get_temp_dir() . '/s0-dash-settings-' . bin2hex(random_bytes(4)) . '.html';
        file_put_contents($file, str_replace('</body>', self::signedInStub() . $test . '</body>', $html));
        try {
            $dom = $this->dumpDom('file://' . $file);
        } finally {
            unlink($file);
        }
        self::assertSame(1, preg_match('~<pre id="out">(.*?)</pre>~s', $dom, $m), 'the script ran');
        $gone  = '{"box":"gone:box","settings":{"kept":1}}';
        $start = '[{"box":"boxes:list","settings":{"stream":"/news"}},' . $gone . ']';
        self::assertSame([
            "start {$start} save=false",
            'name Remove: List: News',
            'set [{"box":"boxes:list","settings":{"count":7,"dates":true}},' . $gone . '] save=true',
            "back {$start} save=false",
            'valid false',
            'added [{"box":"boxes:list","settings":{"stream":"/news"}},' . $gone . ',{"box":"boxes:list","settings":{"kind":"b"}},{"box":"boxes:late","settings":{"note":"x"}}] save=true',
            'on offer boxes:old,boxes:list,boxes:late',
        ], explode("\n", html_entity_decode($m[1])));
    }
}
