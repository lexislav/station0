<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Station0\Support\Deprecation;

/** The rare log line of a deprecated setting: once a day per id. */
final class DeprecationTest extends TestCase
{
    private string $dir;
    private TestHandler $log;
    private Logger $logger;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-depr-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->log    = new TestHandler();
        $this->logger = new Logger('test', [$this->log]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testLogsOncePerIdUntilADayPassed(): void
    {
        self::assertTrue(Deprecation::warn($this->logger, $this->dir, 'a', 'old thing'));
        self::assertFalse(Deprecation::warn($this->logger, $this->dir, 'a', 'old thing'));
        self::assertTrue(Deprecation::warn($this->logger, $this->dir, 'b', 'other thing'));

        touch($this->dir . '/.deprecated-a', time() - Deprecation::EVERY + 60);
        self::assertFalse(Deprecation::warn($this->logger, $this->dir, 'a', 'old thing'));
        touch($this->dir . '/.deprecated-a', time() - Deprecation::EVERY);
        self::assertTrue(Deprecation::warn($this->logger, $this->dir, 'a', 'old thing'));

        self::assertSame(
            ['Deprecated: old thing', 'Deprecated: other thing', 'Deprecated: old thing'],
            array_map(fn ($r) => $r->message, $this->log->getRecords()),
        );
    }

    /** Without a marker the line would come on every request — better none. */
    public function testSilentWhenTheMarkerCannotBeWritten(): void
    {
        self::assertFalse(Deprecation::warn($this->logger, $this->dir . '/missing', 'a', 'old thing'));
        self::assertSame([], $this->log->getRecords());
    }
}
