<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;

/** Runs the Node tests of admin/assets/chips.js (tests/js): the multiple-select type-ahead picker when `node` exists. */
final class ChipsJsTest extends TestCase
{
    public function testTypeAheadPicker(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node not installed');
        }
        exec(escapeshellarg($node) . ' --test ' . escapeshellarg(dirname(__DIR__) . '/js/chips.test.mjs') . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
    }
}
