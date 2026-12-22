<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;

/**
 * Hard line breaks and untouched text in the shared editor, against the real
 * ToastUI bundle: tests/js/browser/hard-breaks.html in a headless Chrome
 * (env CHROME_BIN or a usual install; skipped without one).
 */
final class HardBreaksBrowserTest extends TestCase
{
    public function testStoredTextSurvivesTheEditor(): void
    {
        $chrome = $this->chrome();
        if ($chrome === null) {
            $this->markTestSkipped('Chrome not installed');
        }
        $profile = sys_get_temp_dir() . '/s0-chrome-' . bin2hex(random_bytes(4));
        $page = 'file://' . dirname(__DIR__) . '/js/browser/hard-breaks.html';
        exec(escapeshellarg($chrome) . ' --headless --disable-gpu --no-first-run --no-sandbox --user-data-dir='
            . escapeshellarg($profile) . ' --virtual-time-budget=20000 --dump-dom ' . escapeshellarg($page) . ' 2>/dev/null', $out);
        \Station0\Support\Fs::removeTree($profile);

        $this->assertSame(1, preg_match('~<pre id="result">(.*?)</pre>~s', implode("\n", $out), $m), 'no result from Chrome');
        $rows = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        $this->assertIsArray($rows, $m[1]);
        $this->assertGreaterThan(50, count($rows));
        $failed = array_filter($rows, static fn (array $r): bool => !$r['ok']);
        $this->assertSame([], array_values($failed));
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
