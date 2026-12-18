<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;

/** Runs the Node tests of admin/assets/markdown-field.js (tests/js): the shared editor toolbar when `node` exists. */
final class MarkdownFieldJsTest extends TestCase
{
    public function testSharedEditorToolbar(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node not installed');
        }
        exec(escapeshellarg($node) . ' --test ' . escapeshellarg(dirname(__DIR__) . '/js/markdown-field.test.mjs') . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
    }
}
