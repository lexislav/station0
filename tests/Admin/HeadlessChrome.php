<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

/** A page in headless Chrome (env CHROME_BIN or a usual install); the test is skipped without one. */
trait HeadlessChrome
{
    /** A form page opened from a file: the sign-in check before a submit (unsaved.js) says "signed in". */
    private static function signedInStub(): string
    {
        return '<script>window.fetch = () => Promise.resolve({ ok: true, json: () => Promise.resolve({ signedIn: true,'
            . ' user: document.querySelector("form[data-unsaved]").dataset.user, email: "ed@example.com", csrf: { name: "n", value: "v" } }) });</script>';
    }

    /** The DOM of $url after its scripts ran. */
    private function dumpDom(string $url): string
    {
        $chrome = $this->chrome();
        if ($chrome === null) {
            $this->markTestSkipped('Chrome not installed');
        }
        $profile = sys_get_temp_dir() . '/s0-chrome-' . bin2hex(random_bytes(4));
        exec(escapeshellarg($chrome) . ' --headless --disable-gpu --no-first-run --no-sandbox --use-mock-keychain --password-store=basic --user-data-dir='
            . escapeshellarg($profile) . ' --virtual-time-budget=20000 --dump-dom ' . escapeshellarg($url) . ' 2>/dev/null', $out);
        \Station0\Support\Fs::removeTree($profile);
        return implode("\n", $out);
    }

    private function chrome(): ?string
    {
        $env = (string) getenv('CHROME_BIN');
        if ($env !== '') {
            return is_executable($env) ? $env : null;
        }
        $mac = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
        if (is_executable($mac)) {
            return $mac;
        }
        foreach (['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'] as $name) {
            $path = trim((string) shell_exec('command -v ' . $name . ' 2>/dev/null'));
            if ($path !== '') {
                return $path;
            }
        }
        return null;
    }
}
