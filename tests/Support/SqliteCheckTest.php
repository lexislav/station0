<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\SqliteCheck;
use Station0\Tests\Plugin\TestSite;

/** `console sqlite:check`: the WAL test, the file system, SQLite errors in app.log, the advice. */
final class SqliteCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-sqlitecheck-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testWalWorksOnLocalDiskAndLeavesNothingBehind(): void
    {
        $two = (new SqliteCheck($this->dir . '/cache'))->wal();
        self::assertTrue($two['ok'], $two['detail']);
        self::assertSame(2, $two['processes']);

        $one = (new SqliteCheck($this->dir . '/cache', php: null))->wal();
        self::assertTrue($one['ok'], $one['detail']);
        self::assertSame(1, $one['processes']);

        self::assertSame([], array_values(array_diff(scandir($this->dir . '/cache'), ['.', '..'])));
    }

    public function testWalFailureIsReported(): void
    {
        // A directory that cannot hold files: the test fails with SQLite's message.
        touch($this->dir . '/file');
        $r = (new SqliteCheck($this->dir . '/file/cache'))->wal();
        self::assertFalse($r['ok']);
        self::assertNotSame('', $r['detail']);
    }

    public function testStorageFromMounts(): void
    {
        file_put_contents($this->dir . '/mounts', implode("\n", [
            '/dev/sda1 / ext4 rw,relatime 0 0',
            'proc /proc proc rw 0 0',
            'nas:/export/web /web/htdocs nfs4 rw,vers=4.1 0 0',
            '/dev/sdb1 /srv/my\\040sites xfs rw 0 0',
        ]) . "\n");
        $at = fn (string $dir): array => (new SqliteCheck($dir, mountsFile: $this->dir . '/mounts'))->storage();
        self::assertSame(['fs' => 'nfs4', 'mount' => '/web/htdocs', 'network' => true], $at('/web/htdocs/site/writable/cache'));
        self::assertSame(['fs' => 'ext4', 'mount' => '/', 'network' => false], $at('/web/htdocsx/cache'));
        self::assertSame(['fs' => 'xfs', 'mount' => '/srv/my sites', 'network' => false], $at('/srv/my sites/writable/cache'));
        self::assertSame(['fs' => null, 'mount' => null, 'network' => false], (new SqliteCheck($this->dir, mountsFile: $this->dir . '/none'))->storage());
    }

    public function testLogCountsRecentSqliteErrors(): void
    {
        $log = $this->dir . '/app.log';
        file_put_contents($log, implode("\n", [
            '[2026-12-01T10:00:00.000000+01:00] station0.WARNING: Relation index unavailable: SQLSTATE[HY000]: General error: 5 database is locked [] []',
            '[2026-12-15T10:00:00.000000+01:00] station0.WARNING: Relation index unavailable: SQLSTATE[HY000]: General error: 5 database is locked [] []',
            '[2026-12-16T09:00:00.000000+01:00] station0.NOTICE: Search index not updated: SQLSTATE[HY000]: General error: 10 disk I/O error [] []',
            '[2026-12-16T09:00:01.000000+01:00] station0.WARNING: Relation index damaged, replacing: SQLSTATE[HY000]: General error: 26 file is not a database [] []',
            '[2026-12-16T09:00:02.000000+01:00] station0.ERROR: Analytics: cannot rollback - no transaction is active [] []',
            '[2026-12-16T09:00:03.000000+01:00] station0.INFO: Page saved [] []',
            'a continuation line without a date: database is locked',
        ]) . "\n");
        $r = (new SqliteCheck($this->dir, logFile: $log))->log(7, (int) strtotime('2026-12-17 12:00'));
        self::assertSame('2026-12-10', $r['since']);
        self::assertSame(4, $r['total']);
        self::assertSame(['locked' => 1, 'io' => 1, 'damaged' => 1, 'rollback' => 1], $r['kinds']);
        self::assertSame('2026-12-16T09:00:02', $r['last']);
        self::assertSame(0, (new SqliteCheck($this->dir, logFile: $this->dir . '/missing.log'))->log()['total']);
    }

    public function testAdvice(): void
    {
        $ok = ['journal' => 'wal', 'wal' => ['ok' => true], 'storage' => ['network' => false], 'log' => ['total' => 0, 'kinds' => []]];
        self::assertSame([], SqliteCheck::advice($ok));
        self::assertSame(['journal-delete'], SqliteCheck::advice(['wal' => ['ok' => false]] + $ok));
        self::assertSame(['journal-delete'], SqliteCheck::advice(['storage' => ['network' => true]] + $ok));
        self::assertSame(['journal-delete'], SqliteCheck::advice(['log' => ['total' => 3, 'kinds' => ['io' => 3]]] + $ok));
        // Already off WAL.
        self::assertSame([], SqliteCheck::advice(['journal' => 'delete', 'storage' => ['network' => true]] + $ok));
        self::assertSame(['busy-ms', 'ask-host'], SqliteCheck::advice(['journal' => 'delete', 'log' => ['total' => 2, 'kinds' => ['locked' => 1, 'io' => 1]]] + $ok));
    }

    public function testConsoleCommand(): void
    {
        $site = new TestSite();
        try {
            [$code, $out] = $this->console($site, 'sqlite:check');
            self::assertSame(0, $code, $out);
            self::assertStringContainsString('SQLite: journal wal', $out);
            self::assertStringContainsString('WAL test:   OK', $out);
            self::assertStringContainsString('Nastavení odpovídá úložišti', $out);

            @mkdir($site->dir . '/writable/logs', 0775, true);
            file_put_contents($site->dir . '/writable/logs/app.log', '[' . date('Y-m-d') . 'T09:00:00.000000+01:00] station0.WARNING: Relation index unavailable: SQLSTATE[HY000]: General error: 10 disk I/O error [] []' . "\n", FILE_APPEND);
            [$code, $out] = $this->console($site, 'sqlite:check');
            self::assertSame(1, $code, $out);
            self::assertStringContainsString('1 chyb SQLite (io 1×)', $out);
            self::assertStringContainsString("'sqlite' => ['journal' => 'delete']", $out);

            $site->configure(['sqlite' => ['journal' => 'delete']]);
            [$code, $out] = $this->console($site, 'sqlite:check', '--days=0');
            self::assertStringContainsString('SQLite: journal delete', $out);
            self::assertStringContainsString('ask-host', strtr($out, ['zeptejte se hostingu' => 'ask-host']));
            self::assertSame(1, $code);
        } finally {
            $site->remove();
        }
    }

    /** @return array{int, string} */
    private function console(TestSite $site, string ...$args): array
    {
        $root = dirname(__DIR__, 2);
        $cmd  = 'SITE_PATH=' . escapeshellarg($site->dir . '/site') . ' ' . escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg($root . '/bin/console') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        $out = [];
        exec('cd ' . escapeshellarg($root) . ' && ' . $cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }
}
