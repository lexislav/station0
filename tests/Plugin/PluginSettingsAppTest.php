<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\Fixtures\SettingsPlugin;

/**
 * Registrar::settings(): the admin form at /admin/{name}/settings, saving to
 * site/content/_plugins/{name}.yaml and the merged options on the next request.
 */
final class PluginSettingsAppTest extends TestCase
{
    use BootsApp;

    private const FORM = '/admin/tuned/settings';

    private function app(array $options = [], ?int $role = Role::ADMIN, array $extra = [], ?string $stored = null): App
    {
        return $this->boot([SettingsPlugin::class => $options], $role, null, function (TestSite $site) use ($extra, $stored) {
            if ($extra !== []) {
                $site->configure($extra);
            }
            if ($stored !== null) {
                $site->write('site/content/_plugins/tuned.yaml', $stored);
            }
        });
    }

    private function config(App $app): array
    {
        return json_decode((string) $this->get($app, '/settings-fixture')->getBody(), true);
    }

    private function file(): string
    {
        return $this->site->dir . '/site/content/_plugins/tuned.yaml';
    }

    private function save(App $app, array $settings): \Psr\Http\Message\ResponseInterface
    {
        return $this->post($app, self::FORM, ['settings' => $settings], self::FORM);
    }

    private function all(array $over = []): array
    {
        return $over + ['greeting' => 'hello', 'limit' => '10', 'mode' => 'a', 'size' => '4', 'box.enabled' => '0', 'box.color' => ''];
    }

    public function testFormShowsEffectiveValuesAndTranslatedLabels(): void
    {
        $html = (string) $this->get($this->app(), self::FORM)->getBody();
        self::assertStringContainsString('<h1>Tuned plugin</h1>', $html);
        self::assertStringContainsString('<label for="setting-greeting">Greeting</label>', $html);
        self::assertStringContainsString('name="settings[greeting]" value="hello"', $html);
        self::assertStringContainsString('name="settings[limit]" value="10"', $html);
        self::assertStringContainsString('<option value="a" selected>Mode A</option>', $html);
        self::assertStringContainsString('name="settings[box.enabled]" value="0"', $html);
        self::assertStringContainsString('Shown on top.', $html);
        self::assertStringContainsString('name="csrf_name"', $html);
    }

    public function testSaveStoresOnlyChangesAndTheNextRequestUsesThem(): void
    {
        $app = $this->app();
        $res = $this->save($app, $this->all(['greeting' => 'ahoj', 'box.enabled' => '1', 'mode' => 'b']));
        self::assertSame(303, $res->getStatusCode());
        self::assertSame(self::FORM . '?saved=1', $res->getHeaderLine('Location'));

        $yaml = (string) file_get_contents($this->file());
        self::assertStringContainsString("box.enabled: true\ngreeting: ahoj\nmode: b\n", $yaml);
        self::assertStringNotContainsString('limit', $yaml);   // unchanged ⇒ not stored

        $app    = $this->reboot();
        $config = $this->config($app);
        self::assertSame('ahoj', $config['greeting']);
        self::assertSame('b', $config['mode']);
        self::assertSame(['enabled' => true, 'color' => ''], $config['box']);   // nested option merged

        $html = (string) $this->get($this->reboot(), self::FORM . '?saved=1')->getBody();
        self::assertStringContainsString('Settings saved.', $html);
        self::assertStringContainsString('name="settings[greeting]" value="ahoj"', $html);
        self::assertMatchesRegularExpression('/name="settings\[box\.enabled\]" value="1" checked/', $html);
    }

    public function testBackToDefaultsRemovesTheFile(): void
    {
        $app = $this->app();
        $this->save($app, $this->all(['limit' => '20']));
        self::assertFileExists($this->file());

        $this->save($this->reboot(), $this->all());
        self::assertFileDoesNotExist($this->file());
        self::assertSame(10, $this->config($this->reboot())['limit']);
    }

    public function testConfigKeysWinAndAreReadOnly(): void
    {
        $app  = $this->app(['greeting' => 'from config', 'box' => ['color' => '#ff0000']]);
        $html = (string) $this->get($app, self::FORM)->getBody();
        self::assertMatchesRegularExpression('/name="settings\[greeting\]" value="from config" disabled/', $html);
        self::assertMatchesRegularExpression('/name="settings\[box\.color\]" value="#ff0000" disabled/', $html);
        self::assertStringContainsString('Set in site/config.php', $html);
        self::assertStringNotContainsString('name="settings[box.enabled]" value="1" checked disabled', $html);

        // A posted value for a locked key is ignored; the unlocked sibling is saved.
        $this->save($app, $this->all(['greeting' => 'hacked', 'box.enabled' => '1', 'box.color' => '#00ff00']));
        $yaml = (string) file_get_contents($this->file());
        self::assertStringNotContainsString('greeting', $yaml);
        self::assertStringNotContainsString('box.color', $yaml);

        $config = $this->config($this->reboot());
        self::assertSame('from config', $config['greeting']);
        self::assertSame(['enabled' => true, 'color' => '#ff0000'], $config['box']);
    }

    public function testStoredValueForAKeyLaterSetInConfigIsIgnored(): void
    {
        $app = $this->app(['greeting' => 'config'], Role::ADMIN, [], "greeting: stored\nlimit: 30\n");
        $config = $this->config($app);
        self::assertSame('config', $config['greeting']);
        self::assertSame(30, $config['limit']);
    }

    public function testPluginValidationRefusesTheSave(): void
    {
        $app = $this->app();
        $res = $this->save($app, $this->all(['limit' => '500', 'greeting' => 'kept']));
        self::assertSame(422, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertStringContainsString('tuned: limit must be at most 100', $html);
        self::assertStringContainsString('name="settings[greeting]" value="kept"', $html);   // input kept
        self::assertFileDoesNotExist($this->file());
    }

    public function testUnknownSelectChoiceIsRefused(): void
    {
        $res = $this->save($this->app(), $this->all(['mode' => 'zzz']));
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('Mode: invalid value', (string) $res->getBody());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function badValues(): array
    {
        return [
            'empty select'  => [['mode' => ''], 'Mode: invalid value'],
            'below min'     => [['size' => '0'], 'Size: invalid value (min 2, max 10, step 2)'],
            'above max'     => [['size' => '12'], 'Size: invalid value (min 2, max 10, step 2)'],
            'off the step'  => [['size' => '5'], 'Size: invalid value (min 2, max 10, step 2)'],
            'not a number'  => [['size' => 'ten'], 'Size: invalid value'],
            'color name'    => [['box.color' => 'red'], 'Box color: invalid value'],
            'color + more'  => [['box.color' => '#ff0000;x'], 'Box color: invalid value'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badValues')]
    public function testValueOutsideItsFieldIsRefused(array $over, string $message): void
    {
        $res = $this->save($this->app(), $this->all($over + ['greeting' => 'kept']));
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString($message, (string) $res->getBody());
        self::assertFileDoesNotExist($this->file());
    }

    public function testValuesOnTheLimitsAreSaved(): void
    {
        $res = $this->save($this->app(), $this->all(['size' => '10', 'box.color' => '#FF00aa']));
        self::assertSame(303, $res->getStatusCode());
        $config = $this->config($this->reboot());
        self::assertSame(10, $config['size']);
        self::assertSame('#FF00aa', $config['box']['color']);
        // An empty number goes back to the default.
        self::assertSame(303, $this->save($this->reboot(), $this->all(['size' => '']))->getStatusCode());
        self::assertSame(4, $this->config($this->reboot())['size']);
    }

    public function testBrokenOrInvalidStoredSettingsFallBackToConfig(): void
    {
        $app = $this->app();
        $this->site->write('site/content/_plugins/tuned.yaml', "limit: 500\n");
        $app = $this->reboot();
        self::assertSame(10, $this->config($app)['limit']);
        self::assertTrue($this->log->hasErrorThatContains("Plugin 'tuned': saved settings ignored: tuned: limit must be at most 100"));

        $this->site->write('site/content/_plugins/tuned.yaml', "limit: [\n");
        $app = $this->reboot();
        self::assertSame(10, $this->config($app)['limit']);
        self::assertTrue($this->log->hasErrorThatContains('tuned.yaml is not valid YAML'));
    }

    public function testRoleGuard(): void
    {
        self::assertSame(403, $this->get($this->app([], Role::EDITOR), self::FORM)->getStatusCode());
        self::assertSame(302, $this->get($this->app([], null), self::FORM)->getStatusCode());

        // A plugin may open its settings to editors.
        $app = $this->app(['role' => 'editor'], Role::EDITOR);
        $html = (string) $this->get($app, self::FORM)->getBody();
        self::assertStringContainsString('<h1>Tuned plugin</h1>', $html);
        self::assertStringNotContainsString('Site Settings</a>', $html);   // no back link to an admin-only page
    }

    public function testSettingsPageListsPluginsWithALink(): void
    {
        $html = (string) $this->get($this->app(), '/admin/settings')->getBody();
        self::assertStringContainsString('id="plugins"', $html);
        self::assertStringContainsString('<code>tuned</code>', $html);
        self::assertStringContainsString('href="/admin/tuned/settings"', $html);
    }

    public function testSaveFlushesTheContentCache(): void
    {
        $app = $this->app();
        $this->get($app, '/about');   // fills the page cache
        self::assertNotEmpty(glob($this->site->dir . '/writable/cache/*.cache'));
        $this->save($this->reboot(), $this->all(['greeting' => 'x']));
        self::assertEmpty(glob($this->site->dir . '/writable/cache/*.cache'));
        self::assertFileExists($this->site->dir . '/writable/cache/.flushed');
    }

    public function testCzechAdmin(): void
    {
        $html = (string) $this->get($this->app([], Role::ADMIN, ['admin_locale' => 'cs']), self::FORM)->getBody();
        self::assertStringContainsString('<h1>Laděný plugin</h1>', $html);
        self::assertStringContainsString('Uložit', $html);
    }
}
