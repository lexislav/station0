<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\Sqlite;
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
        self::assertTrue($two['verified']);
        self::assertSame(2, $two['processes']);

        // One process (PHP-FPM without a CLI): passes, but proves nothing.
        $one = (new SqliteCheck($this->dir . '/cache', php: null))->wal();
        self::assertTrue($one['ok'], $one['detail']);
        self::assertFalse($one['verified']);
        self::assertSame(1, $one['processes']);
        // A binary that is not a PHP CLI counts the same.
        self::assertFalse((new SqliteCheck($this->dir . '/cache', php: '/bin/echo'))->wal()['verified']);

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

        // From a moment on (the journal switch): earlier errors only counted apart.
        $r = (new SqliteCheck($this->dir, logFile: $log))->log(7, (int) strtotime('2026-12-17 12:00'), (int) strtotime('2026-12-16T09:00:01+01:00'));
        self::assertSame(2, $r['total']);
        self::assertSame(['damaged' => 1, 'rollback' => 1], $r['kinds']);
        self::assertSame(2, $r['before']);
    }

    public function testErrorsBeforeTheSwitchSuggestNothing(): void
    {
        $cache = $this->dir . '/writable/cache';
        mkdir($cache, 0775, true);
        $log = $this->dir . '/app.log';
        $line = fn (int $t, string $msg): string => '[' . date('Y-m-d\TH:i:s.000000P', $t) . '] station0.WARNING: Relation index unavailable: SQLSTATE[HY000]: General error: ' . $msg . " [] []\n";
        $now = time();
        file_put_contents($log, $line($now - 7200, '5 database is locked') . $line($now - 7100, '10 disk I/O error'));

        // Switched to delete an hour ago: the errors were WAL's.
        file_put_contents($cache . '/' . Sqlite::SWITCH_MARKER, json_encode(['journal' => 'delete', 'from' => 'wal', 'at' => $now - 3600]));
        $check = new SqliteCheck($cache, ['journal' => 'delete'], $log, php: null);
        $r = $check->run(7, $now);
        self::assertSame($now - 3600, $r['switched']['at']);
        self::assertSame(0, $r['log']['total']);
        self::assertSame(2, $r['log']['before']);
        self::assertSame([], $r['advice']);

        // The same errors after the switch still count.
        file_put_contents($log, $line($now - 60, '5 database is locked') . $line($now - 50, '10 disk I/O error'), FILE_APPEND);
        $r = $check->run(7, $now);
        self::assertSame(2, $r['log']['total']);
        self::assertSame(['busy-ms', 'ask-host'], $r['advice']);

        // --since overrides the note.
        self::assertSame(4, $check->run(7, $now, $now - 86400)['log']['total']);

        // A note for another mode (switched back to WAL since) is not used.
        self::assertNull((new SqliteCheck($cache, ['journal' => 'wal'], $log, php: null))->switched());
    }

    public function testPendingSwitchSuggestsNothing(): void
    {
        $cache = $this->dir . '/writable/cache';
        $pdo = Sqlite::open($cache . '/relations.sqlite', ['journal' => 'wal']);
        $pdo->exec('CREATE TABLE t (a INTEGER)');
        Sqlite::open($this->dir . '/writable/analytics.sqlite', ['journal' => 'delete'])->exec('CREATE TABLE t (a INTEGER)');
        touch($this->dir . '/writable/db.sqlite');
        $log = $this->dir . '/app.log';
        file_put_contents($log, '[' . date('Y-m-d\TH:i:s.000000P', time() - 5) . '] station0.WARNING: x: SQLSTATE[HY000]: General error: 10 disk I/O error [] []' . "\n");

        $r = (new SqliteCheck($cache, ['journal' => 'delete'], $log, php: null))->run();
        self::assertSame(['analytics.sqlite' => 'rollback', 'relations.sqlite' => 'wal'], $r['stores']);
        self::assertTrue($r['pending']);
        self::assertSame(1, $r['log']['total']);
        self::assertSame([], $r['advice']);

        $pdo = null;
        Sqlite::open($cache . '/relations.sqlite', ['journal' => 'delete']);
        $r = (new SqliteCheck($cache, ['journal' => 'delete'], $log, php: null))->run();
        self::assertFalse($r['pending']);
        self::assertNotNull($r['switched']);
        self::assertSame(1, $r['log']['before'], 'logged before the switch');
        self::assertSame([], $r['advice']);
    }

    public function testAdvice(): void
    {
        $ok = ['journal' => 'wal', 'wal' => ['ok' => true], 'storage' => ['network' => false], 'log' => ['total' => 0, 'kinds' => []]];
        self::assertSame([], SqliteCheck::advice($ok));
        self::assertSame(['journal-delete'], SqliteCheck::advice(['wal' => ['ok' => false]] + $ok));
        self::assertSame(['journal-delete'], SqliteCheck::advice(['storage' => ['network' => true]] + $ok));
        self::assertSame(['journal-delete'], SqliteCheck::advice(['log' => ['total' => 3, 'kinds' => ['io' => 3]]] + $ok));
        // A pass of one process is no pass on network storage.
        self::assertSame(['journal-delete'], SqliteCheck::advice(['wal' => ['ok' => true, 'verified' => false], 'storage' => ['network' => true]] + $ok));
        // Already off WAL.
        self::assertSame([], SqliteCheck::advice(['journal' => 'delete', 'storage' => ['network' => true]] + $ok));
        self::assertSame(['busy-ms', 'ask-host'], SqliteCheck::advice(['journal' => 'delete', 'log' => ['total' => 2, 'kinds' => ['locked' => 1, 'io' => 1]]] + $ok));
        self::assertSame([], SqliteCheck::advice(['journal' => 'delete', 'pending' => true, 'log' => ['total' => 2, 'kinds' => ['locked' => 1, 'io' => 1]]] + $ok));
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

            // Switched to delete after that error: nothing to judge, the error is reported apart.
            $at = (int) strtotime(date('Y-m-d') . 'T09:00:01+01:00');
            file_put_contents($site->dir . '/writable/cache/' . Sqlite::SWITCH_MARKER, json_encode(['journal' => 'delete', 'from' => 'wal', 'at' => $at]));
            [$code, $out] = $this->console($site, 'sqlite:check', '--days=0');
            self::assertSame(0, $code, $out);
            self::assertStringContainsString('Přepnutí:   wal → delete ' . date('Y-m-d H:i', $at), $out);
            self::assertStringContainsString('(přepnutí na delete): žádné chyby SQLite', $out);
            self::assertStringContainsString('Před tím:   1 chyb SQLite', $out);
            self::assertStringContainsString('Nastavení odpovídá úložišti', $out);

            [$code, $out] = $this->console($site, 'sqlite:check', '--since=' . date('Y-m-d'));
            self::assertSame(1, $code, $out);
            self::assertStringContainsString('1 chyb SQLite (io 1×)', $out);
            [$code] = $this->console($site, 'sqlite:check', '--since=nonsense');
            self::assertSame(2, $code);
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
