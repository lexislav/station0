<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\PluginFields;
use Station0\Plugin\Registrar;
use Station0\Support\LazyOptions;
use Station0\Tests\Admin\HeadlessChrome;
use Station0\Tests\Plugin\Fixtures\OptionsPlugin;

/** Registrar::pageFields(): a select whose options a function of the plugin supplies. */
final class PluginSelectOptionsAppTest extends TestCase
{
    use BootsApp;
    use HeadlessChrome;

    private const FIELD = '[data-field="acc_ounts_login"]';
    private const EDIT  = '/admin/pages/about/edit';

    private function app(mixed $options, string $stored = 'jana', ?int $role = Role::ADMIN): App
    {
        OptionsPlugin::$options = $options;
        OptionsPlugin::$calls   = 0;
        return $this->boot([OptionsPlugin::class => []], $role, null, static function (TestSite $site) use ($stored): void {
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n"
                . ($stored !== '' ? "Acc_ounts_login: {$stored}\n" : '') . "---\nAbout\n");
        });
    }

    /** Active and suspended accounts, 90 in all. */
    private static function accounts(): array
    {
        $out = [['value' => 'jana', 'label' => 'Jana Nováková', 'group' => 'Active']];
        for ($i = 1; $i < 90; $i++) {
            $out[] = ['value' => "user{$i}", 'label' => $i === 40 ? 'Žaneta Říhová' : "User {$i}", 'group' => 'Suspended'];
        }
        return $out;
    }

    private function dom(App $app, string $url = self::EDIT): \Dom\HTMLDocument
    {
        $res = $this->get($app, $url);
        self::assertSame(200, $res->getStatusCode());
        return \Dom\HTMLDocument::createFromString((string) $res->getBody(), LIBXML_NOERROR);
    }

    private function stored(): string
    {
        return (string) file_get_contents($this->site->dir . '/site/content/pages/about/page.txt');
    }

    private function save(App $app, array $fields, array $data = []): \Psr\Http\Message\ResponseInterface
    {
        return $this->post($app, '/admin/pages/about/update', $data + [
            'title' => 'About', 'slug' => 'about', 'template' => 'page', 'visibility_status' => 'published', 'body' => 'About',
            'fields' => json_encode($fields),
        ], '/admin');
    }

    /** @return array<string, string> value ⇒ text */
    private static function choices(\Dom\Element $select): array
    {
        $out = [];
        foreach ($select->querySelectorAll('option') as $o) {
            $out[$o->getAttribute('value')] = trim($o->textContent);
        }
        return $out;
    }

    public function testFormOffersWhatTheFunctionReturns(): void
    {
        $dom    = $this->dom($this->app(self::accounts()));
        $select = $dom->querySelector(self::FIELD);
        self::assertSame(1, OptionsPlugin::$calls);
        self::assertSame('jana', $select->querySelector('option[selected]')->getAttribute('value'));
        self::assertSame(['Active', 'Suspended'], array_map(static fn ($g) => $g->getAttribute('label'), iterator_to_array($select->querySelectorAll('optgroup'))));
        self::assertSame('No account', self::choices($select)['']);          // a key of translations()
        self::assertTrue($select->hasAttribute('data-typeahead'));
        self::assertCount(91, self::choices($select));

        // Chips and list rows take a function too.
        self::assertStringContainsString('Blue', $dom->querySelector('[data-multi-field="acc_ounts_team"]')->textContent);
        $items = json_decode($dom->querySelector('[data-field="acc_ounts_rows"]')->getAttribute('data-item-fields'), true);
        self::assertSame('w20', $items[0]['options'][19]['value']);
        self::assertTrue($items[0]['typeahead']);
    }

    public function testListAndMapFormsAndAShortListStaysANativeSelect(): void
    {
        $select = $this->dom($this->app(['jana', 'petr'], ''))->querySelector(self::FIELD);
        self::assertSame(['' => 'No account', 'jana' => 'jana', 'petr' => 'petr'], self::choices($select));
        self::assertFalse($select->hasAttribute('data-typeahead'));
        $select = $this->dom($this->app(['jana' => 'Jana <b>'], ''))->querySelector(self::FIELD);
        self::assertSame(['' => 'No account', 'jana' => 'Jana <b>'], self::choices($select));
    }

    public function testOtherRolesGetNoOptions(): void
    {
        $app = $this->app(self::accounts(), 'jana', Role::EDITOR);
        foreach ([self::EDIT, '/admin/pages/new', '/admin/pages/about/history'] as $url) {
            $html = (string) $this->get($app, $url)->getBody();
            self::assertStringNotContainsString('Nováková', $html, $url);
            self::assertStringNotContainsString('user40', $html, $url);
        }
        self::assertSame(302, $this->save($app, ['acc_ounts_login' => 'user1'])->getStatusCode());
        self::assertSame(0, OptionsPlugin::$calls);
        self::assertStringContainsString('Acc_ounts_login: jana', $this->stored());
    }

    public function testStoredValueNoLongerOfferedIsShownAndKept(): void
    {
        $app    = $this->app(['petr'], 'gone');
        $select = $this->dom($app)->querySelector(self::FIELD);
        self::assertSame('gone (not found)', self::choices($select)['gone']);
        self::assertSame('gone', $select->querySelector('option[selected]')->getAttribute('value'));
        $this->save($app, ['acc_ounts_login' => 'gone']);
        self::assertStringContainsString('Acc_ounts_login: gone', $this->stored());
    }

    public function testEmptyChoiceClearsTheValue(): void
    {
        $app = $this->app(self::accounts());
        self::assertSame(302, $this->save($app, ['acc_ounts_login' => ''])->getStatusCode());
        self::assertStringNotContainsString('Acc_ounts_login', $this->stored());
        self::assertSame(0, OptionsPlugin::$calls);   // a plain save does not need the list
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function failures(): iterable
    {
        yield 'throws' => [new \RuntimeException('no table'), 'no table'];
        yield 'not an array' => ['jana', 'an array expected, got string'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testFailingFunctionIsLoggedAndTheValueStays(mixed $options, string $message): void
    {
        $app    = $this->app($options);
        $dom    = $this->dom($app);
        $select = $dom->querySelector(self::FIELD);
        self::assertSame(['' => 'No account', 'jana' => 'jana'], self::choices($select));   // unknown, not "not found"
        self::assertSame('jana', $select->querySelector('option[selected]')->getAttribute('value'));
        self::assertStringContainsString('could not be loaded', $dom->querySelector('#plugin-fields-acc-ounts-account .options-failed')->textContent);
        self::assertSame(1, OptionsPlugin::$calls);
        self::assertTrue($this->log->hasErrorThatContains("Plugin 'acc-ounts': options of the page field 'login' failed: {$message}"));
        $this->save($app, ['acc_ounts_login' => 'jana']);
        self::assertStringContainsString('Acc_ounts_login: jana', $this->stored());
    }

    public function testPublicSiteNeverCallsIt(): void
    {
        $app = $this->app(self::accounts(), 'jana', null);
        self::assertSame(200, $this->get($app, '/about')->getStatusCode());
        $fields = $this->container->get(PluginFields::class);
        $page   = $this->container->get(\Station0\Service\ContentRepository::class)->find('/about');
        self::assertSame('jana', $fields->values('acc-ounts', $page)['login']);
        self::assertSame('jana', $fields->resolved('acc-ounts', $page)['login']);
        self::assertSame(0, OptionsPlugin::$calls);
    }

    /** Comparisons hash the field's definition and name the option. */
    public function testComparisonNamesTheOption(): void
    {
        $conflict = fn (App $app): string => (string) $this->save($app, ['acc_ounts_login' => 'user40'], ['base_version' => str_repeat('0', 16)])->getBody();
        $html = $conflict($this->app(self::accounts()));
        self::assertStringContainsString('<del>Jana Nováková</del>', $html);
        self::assertStringContainsString('<ins>Žaneta Říhová</ins>', $html);
        self::assertSame(1, OptionsPlugin::$calls);   // form + comparison

        $html = $conflict($this->app(new \RuntimeException('x')));
        self::assertStringContainsString('<ins>user40</ins>', $html);
    }

    public function testWrongDeclarationsAreRefused(): void
    {
        foreach ([
            ['a' => ['type' => 'text', 'options' => fn () => []]],
            ['a' => ['type' => 'select', 'options_from' => 'pages', 'options' => fn () => []]],
            ['a' => ['type' => 'list', 'item' => ['b' => ['type' => 'text', 'options' => fn () => []]]]],
        ] as $schema) {
            try {
                (new Registrar(new OptionsPlugin()))->pageFields('page', 'x', 'X', $schema);
                self::fail('accepted');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('an options function needs', $e->getMessage());
            }
        }
    }

    public function testSerializedSchemaNeedsNoClosure(): void
    {
        self::assertStringContainsString('p.login', serialize(['options' => new LazyOptions('p.login', fn (): array => self::fail('called'))]));
    }

    /** The real form: search without diacritics, choose, clear; the native select keeps the value. */
    public function testBrowserSearchesTheOptions(): void
    {
        $html = (string) $this->get($this->app(self::accounts()), self::EDIT)->getBody();
        $html = (string) preg_replace('~/admin/assets/([^"?]+)\?v=[^"]*~', 'file://' . dirname(__DIR__, 2) . '/admin/assets/$1', $html);
        $html = str_replace('</body>', <<<'HTML'
            <script>
            window.addEventListener('load', () => setTimeout(() => {
                const out = {};
                try {
                    const select = document.querySelector('[data-field="acc_ounts_login"]');
                    const box = select.parentElement.querySelector('.chip-combo'), input = box.querySelector('input');
                    const save = document.getElementById('save-btn');
                    const key = k => input.dispatchEvent(new KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true }));
                    const type = t => { input.value = t; input.dispatchEvent(new Event('input', { bubbles: true })); };
                    const shown = () => [...box.querySelectorAll('.chip-option')].map(o => o.textContent);
                    let changes = 0;
                    select.addEventListener('change', () => changes++);
                    out.start = [input.value, getComputedStyle(select).display, input.getAttribute('aria-label')];
                    input.focus(); input.click();
                    out.opened = [shown().length, box.querySelector('.is-active').textContent, [...box.querySelectorAll('.chip-group')].map(g => g.textContent)];
                    type('rihova zan');
                    out.found = shown();
                    key('Escape');
                    out.escaped = [input.value, select.value, changes, save.disabled];
                    type('rihova'); key('Enter');
                    out.chosen = [input.value, select.value, changes];
                    type('nobody'); out.none = box.querySelector('.chip-none').textContent;
                    input.blur();
                    out.left = [input.value, select.value];
                    input.focus(); type(''); key('Enter');
                    out.cleared = [input.value, select.value, changes];
                    document.querySelector('[data-field="acc_ounts_rows"] .list-item-add').click();
                    setTimeout(() => {
                        out.row = document.querySelectorAll('[data-field="acc_ounts_rows"] .list-item .chip-combo').length;
                        out.saveOn = !save.disabled;
                        done();
                    }, 600);
                } catch (e) { out.error = String(e.stack); done(); }
                function done() {
                    const pre = document.createElement('pre'); pre.id = 'result'; pre.textContent = JSON.stringify(out); document.body.append(pre);
                }
            }, 300));
            </script></body>
            HTML, $html);
        $this->site->write('form.html', $html);
        $pre = \Dom\HTMLDocument::createFromString($this->dumpDom('file://' . $this->site->dir . '/form.html'), LIBXML_NOERROR)->querySelector('#result');
        self::assertNotNull($pre, 'the script did not finish');
        self::assertSame([
            'start'   => ['Jana Nováková', 'none', 'Login'],
            'opened'  => [91, 'Jana Nováková', ['Active', 'Suspended']],
            'found'   => ['Žaneta Říhová'],
            'escaped' => ['Jana Nováková', 'jana', 0, true],
            'chosen'  => ['Žaneta Říhová', 'user40', 1],
            'none'    => 'No matching option',
            'left'    => ['Žaneta Říhová', 'user40'],
            'cleared' => ['No account', '', 2],
            'row'     => 1,
            'saveOn'  => true,
        ], json_decode($pre->textContent, true));
    }
}
