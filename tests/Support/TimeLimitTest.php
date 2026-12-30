<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\SqliteRepair;
use Station0\Support\TimeLimit;

/** A time limit set for one piece of work does not outlive it. */
final class TimeLimitTest extends TestCase
{
    private int $before;

    protected function setUp(): void
    {
        $this->before = (int) ini_get('max_execution_time');
    }

    protected function tearDown(): void
    {
        set_time_limit($this->before);
    }

    public function testStartAndRestoreNest(): void
    {
        set_time_limit(0);
        $outer = TimeLimit::start(300);
        $inner = TimeLimit::start(600);
        self::assertSame('600', ini_get('max_execution_time'));
        TimeLimit::restore($inner);
        self::assertSame('300', ini_get('max_execution_time'));
        TimeLimit::restore($outer);
        self::assertSame('0', ini_get('max_execution_time'));
    }

    public function testDatabaseCheckAndRepairLeaveTheLimitAlone(): void
    {
        $dir = sys_get_temp_dir() . '/s0-limit-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $pdo = new \PDO('sqlite:' . $dir . '/x.sqlite');
            $pdo->exec('CREATE TABLE t (a)');
            $pdo = null;
            set_time_limit(0);
            $repair = new SqliteRepair($dir . '/x.sqlite', ['journal' => 'delete', 'busyMs' => null], null, 'Test', graceMs: 0, network: false);
            self::assertFalse($repair->check(true));
            self::assertSame('0', ini_get('max_execution_time'));
            self::assertSame(SqliteRepair::SOUND, $repair->run());
            self::assertSame('0', ini_get('max_execution_time'));
        } finally {
            \Station0\Support\Fs::removeTree($dir);
        }
    }

    public function testNothingElseSetsALimit(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/\bset_time_limit\(/', (string) preg_replace('~^\s*(\*|//).*$~m', '', (string) file_get_contents($file->getPathname())))) {
                $found[] = $file->getFilename();
            }
        }
        self::assertSame(['TimeLimit.php'], $found);
    }
}
