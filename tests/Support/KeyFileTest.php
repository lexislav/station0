<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\KeyFile;
use Station0\Tests\FullDisk;

final class KeyFileTest extends TestCase
{
    private string $dir;
    private string $file;

    protected function setUp(): void
    {
        $this->dir  = sys_get_temp_dir() . '/s0-key-' . bin2hex(random_bytes(5));
        $this->file = $this->dir . '/writable/x.key';
    }

    protected function tearDown(): void
    {
        FullDisk::off();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testCreatesOnceAndPrivate(): void
    {
        $key = KeyFile::loadOrCreate($this->file);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
        self::assertSame($key, KeyFile::loadOrCreate($this->file));
        self::assertSame(0600, fileperms($this->file) & 0777);
        self::assertSame(['x.key'], array_values(array_diff(scandir(dirname($this->file)), ['.', '..'])));
    }

    public function testAnEmptyFileGetsAKey(): void
    {
        mkdir(dirname($this->file), 0775, true);
        touch($this->file);
        $key = KeyFile::loadOrCreate($this->file);
        self::assertSame(64, strlen($key));
        self::assertSame($key, trim((string) file_get_contents($this->file)));
    }

    public function testAnUnreadableKeyIsNotReplaced(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root reads anything');
        }
        $key = KeyFile::loadOrCreate($this->file);
        chmod($this->file, 0000);
        try {
            KeyFile::loadOrCreate($this->file);
            self::fail('read an unreadable key');
        } catch (\RuntimeException $e) {
            self::assertSame('Cannot read x.key.', $e->getMessage());
        }
        chmod($this->file, 0600);
        self::assertSame($key, KeyFile::loadOrCreate($this->file));
    }

    public function testAFullDiskCreatesNoKey(): void
    {
        mkdir(dirname($this->file), 0775, true);
        FullDisk::on($this->dir);
        try {
            KeyFile::loadOrCreate($this->file);
            $created = true;
        } catch (\RuntimeException) {
            $created = false;
        }
        FullDisk::off();
        self::assertFalse($created);
        self::assertFileDoesNotExist($this->file, 'a truncated key would be used for ever');
    }

    public function testConcurrentFirstRequestsAgree(): void
    {
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'class_exists(\Station0\Support\KeyFile::class); class_exists(\Station0\Support\AtomicFile::class);'
            . 'while (microtime(true) < (float) $argv[2]) {} echo \Station0\Support\KeyFile::loadOrCreate($argv[1]);';
        for ($round = 0; $round < 3; $round++) {
            $file  = $this->dir . "/r{$round}/x.key";
            $start = (string) (microtime(true) + 0.4);
            $procs = $pipes = [];
            for ($i = 0; $i < 6; $i++) {
                $procs[$i] = proc_open([PHP_BINARY, '-r', $code, '--', $file, $start], [1 => ['pipe', 'w']], $pipes[$i]);
            }
            $keys = array_map(static fn (array $p): string => (string) stream_get_contents($p[1]), $pipes);
            array_map('proc_close', $procs);
            self::assertCount(1, array_unique($keys));
            self::assertSame(64, strlen($keys[0]));
        }
    }
}
