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
    use HeadlessChrome;

    public function testStoredTextSurvivesTheEditor(): void
    {
        $dom = $this->dumpDom('file://' . dirname(__DIR__) . '/js/browser/hard-breaks.html');

        $this->assertSame(1, preg_match('~<pre id="result">(.*?)</pre>~s', $dom, $m), 'no result from Chrome');
        $rows = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        $this->assertIsArray($rows, $m[1]);
        $this->assertGreaterThan(50, count($rows));
        $failed = array_filter($rows, static fn (array $r): bool => !$r['ok']);
        $this->assertSame([], array_values($failed));
    }
}
