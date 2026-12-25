<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Station0\Support\Fs;

/**
 * A page in headless Firefox (env FIREFOX_BIN or a usual install) with real key
 * presses, driven through Marionette, the remote control built into Firefox
 * (`<length>:<json>` over a local socket): no driver to install. The test is
 * skipped without a Firefox.
 *
 * Copy and cut never reach the clipboard of the person at the machine: headless
 * Firefox keeps one of its own, and firefox() refuses to go on when it sees
 * anything on it at the start.
 */
trait HeadlessFirefox
{
    /** @var ?array{process: resource, socket: resource, profile: string, id: int, version: string} */
    private ?array $fox = null;

    /** Starts Firefox with a throw-away profile; returns its version. */
    private function firefox(): string
    {
        $bin = $this->firefoxBin();
        if ($bin === null) {
            $this->markTestSkipped('Firefox not installed');
        }
        $profile = sys_get_temp_dir() . '/s0-firefox-' . bin2hex(random_bytes(4));
        mkdir($profile, 0700);
        file_put_contents($profile . '/user.js', implode("\n", array_map(
            static fn (string $k, mixed $v): string => 'user_pref(' . json_encode($k) . ', ' . json_encode($v) . ');',
            array_keys($prefs = [
                'marionette.port'                                => 0,       // a free one, written to the profile
                'app.update.disabledForTesting'                  => true,
                'app.normandy.enabled'                           => false,
                'browser.shell.checkDefaultBrowser'              => false,
                'browser.startup.page'                           => 0,
                'datareporting.policy.dataSubmissionEnabled'     => false,
                'toolkit.telemetry.reportingpolicy.firstRun'     => false,
                'network.captive-portal-service.enabled'         => false,
                'network.connectivity-service.enabled'           => false,
                'services.settings.server'                       => 'data:,',
                'extensions.update.enabled'                      => false,
            ]),
            $prefs,
        )));
        $null    = ['file', '/dev/null', 'w'];
        $process = proc_open(
            [$bin, '--headless', '--marionette', '--no-remote', '--profile', $profile, 'about:blank'],
            [['file', '/dev/null', 'r'], $null, $null],
            $pipes,
            null,
            ['MOZ_HEADLESS' => '1', 'MOZ_REMOTE_ALLOW_SYSTEM_ACCESS' => '1', 'MOZ_CRASHREPORTER_DISABLE' => '1'] + getenv(),
        );
        self::assertIsResource($process);
        $this->fox = ['process' => $process, 'socket' => null, 'profile' => $profile, 'id' => 0, 'version' => ''];

        $port = $profile . '/MarionetteActivePort';
        for ($i = 0; $i < 300 && (int) @file_get_contents($port) === 0; $i++) {
            usleep(100_000);
        }
        $socket = @stream_socket_client('tcp://127.0.0.1:' . (int) @file_get_contents($port), $no, $error, 10);
        self::assertIsResource($socket, 'Firefox does not answer: ' . $error);
        stream_set_timeout($socket, 60);
        $this->fox['socket'] = $socket;
        $this->foxRead();   // hello
        $session = $this->fox('WebDriver:NewSession', ['strictFileInteractability' => false]);
        $this->fox('WebDriver:SetTimeouts', ['script' => 60_000]);

        $this->fox('Marionette:SetContext', ['value' => 'chrome']);
        $empty = $this->foxScript('return !Services.clipboard.hasDataMatchingFlavors(["text/plain", "text/html", "image/png", "application/x-moz-file"], Services.clipboard.kGlobalClipboard)');
        $this->fox('Marionette:SetContext', ['value' => 'content']);
        if ($empty !== true) {
            $this->markTestSkipped('this Firefox shares the clipboard of the desktop');
        }
        return $this->fox['version'] = (string) $session['capabilities']['browserVersion'];
    }

    /** Runs $js (the body of an async function) in the page. */
    private function foxScript(string $js, array $args = []): mixed
    {
        return $this->fox('WebDriver:ExecuteScript', ['script' => 'return (async () => {' . $js . '})();', 'args' => $args])['value'] ?? null;
    }

    /** One key press, with Cmd (macOS) or Ctrl held and `Shift` when asked. */
    private function foxShortcut(string $key, bool $shift = false): void
    {
        $held    = array_merge([PHP_OS_FAMILY === 'Darwin' ? "\u{E03D}" : "\u{E009}"], $shift ? ["\u{E008}"] : []);
        $actions = array_map(static fn (string $k): array => ['type' => 'keyDown', 'value' => $k], [...$held, $key]);
        foreach (array_reverse([...$held, $key]) as $k) {
            $actions[] = ['type' => 'keyUp', 'value' => $k];
        }
        $this->fox('WebDriver:PerformActions', ['actions' => [['type' => 'key', 'id' => 'keyboard', 'actions' => $actions]]]);
    }

    private function fox(string $command, array $params = []): array
    {
        $json = json_encode([0, ++$this->fox['id'], $command, (object) $params], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        fwrite($this->fox['socket'], strlen($json) . ':' . $json);
        [, , $error, $result] = $this->foxRead();
        self::assertNull($error, $command . ': ' . json_encode($error));
        return (array) $result;
    }

    private function foxRead(): array
    {
        $length = (string) stream_get_line($this->fox['socket'], 20, ':');
        self::assertTrue(ctype_digit($length), 'Firefox stopped answering');
        $json = (string) stream_get_contents($this->fox['socket'], (int) $length);
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    #[\PHPUnit\Framework\Attributes\After]
    protected function closeFirefox(): void
    {
        if ($this->fox === null) {
            return;
        }
        if (is_resource($this->fox['socket'])) {
            fclose($this->fox['socket']);
        }
        proc_terminate($this->fox['process']);
        for ($i = 0; $i < 100 && proc_get_status($this->fox['process'])['running']; $i++) {
            usleep(100_000);
        }
        if (proc_get_status($this->fox['process'])['running']) {
            proc_terminate($this->fox['process'], 9);
        }
        proc_close($this->fox['process']);
        Fs::removeTree($this->fox['profile']);
        $this->fox = null;
    }

    private function firefoxBin(): ?string
    {
        $env = (string) getenv('FIREFOX_BIN');
        if ($env !== '') {
            return is_executable($env) ? $env : null;
        }
        $mac = '/Applications/Firefox.app/Contents/MacOS/firefox';
        if (is_executable($mac)) {
            return $mac;
        }
        foreach (['firefox', 'firefox-esr'] as $name) {
            $path = trim((string) shell_exec('command -v ' . $name . ' 2>/dev/null'));
            if ($path !== '') {
                return $path;
            }
        }
        return null;
    }
}
