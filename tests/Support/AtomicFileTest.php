<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\AtomicFile;
use Station0\Tests\FullDisk;

final class AtomicFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-atomic-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        FullDisk::off();
        exec('chmod -R u+rwx ' . escapeshellarg($this->dir) . '; rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return list<string> everything in the folder, dot files too */
    private function files(string $dir = ''): array
    {
        return array_values(array_diff(scandir($this->dir . $dir), ['.', '..']));
    }

    private function refused(\Closure $write): string
    {
        try {
            $write();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        self::fail('the write reported success');
    }

    public function testWritesAndReplaces(): void
    {
        $file = $this->dir . '/a/b/file.txt';
        self::assertTrue(AtomicFile::write($file, 'one'), 'folders are created');
        self::assertTrue(AtomicFile::write($file, ''));
        self::assertSame('', file_get_contents($file));
        self::assertTrue(AtomicFile::tryWrite($file, 'two'));
        self::assertSame('two', file_get_contents($file));
        self::assertSame(['file.txt'], $this->files('/a/b'));
    }

    public function testAShortWriteLeavesTheOldFile(): void
    {
        $file = $this->dir . '/file.txt';
        AtomicFile::write($file, 'the old content');
        FullDisk::on($this->dir);
        $message = $this->refused(fn () => AtomicFile::write($file, 'the new and longer content'));
        $tried   = AtomicFile::tryWrite($file, 'the new and longer content');
        FullDisk::off();

        self::assertFalse($tried);
        self::assertStringStartsWith('Cannot write file.txt', $message);
        self::assertStringNotContainsString($this->dir, $message, 'no server path for the admin');
        self::assertSame('the old content', file_get_contents($file));
        self::assertSame(['file.txt'], $this->files());
    }

    public function testAFailedWriteLeavesNoNewFolder(): void
    {
        FullDisk::on($this->dir);
        $this->refused(fn () => AtomicFile::write($this->dir . '/new/page.txt', 'long enough to fail'));
        FullDisk::off();
        self::assertSame([], $this->files());
    }

    public function testAnUnwritableFolderLeavesTheOldFile(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes anywhere');
        }
        $file = $this->dir . '/file.txt';
        AtomicFile::write($file, 'old');
        chmod($this->dir, 0555);
        $message = $this->refused(fn () => AtomicFile::write($file, 'new'));
        $this->refused(fn () => AtomicFile::write($this->dir . '/sub/file.txt', 'new'));
        $this->refused(fn () => AtomicFile::locked($this->dir . '/x.lock', fn () => self::fail('ran without its lock')));
        chmod($this->dir, 0755);
        self::assertSame('Cannot write file.txt: Failed to open stream: Permission denied.', $message);
        self::assertSame('old', file_get_contents($file));
        self::assertSame(['file.txt'], $this->files());
    }

    public function testARefusedRenameLeavesNoTempFile(): void
    {
        mkdir($this->dir . '/taken');
        $this->refused(fn () => AtomicFile::write($this->dir . '/taken', 'data'));
        self::assertSame(['taken'], $this->files());
    }

    public function testPermissions(): void
    {
        $file  = $this->dir . '/file.txt';
        $perms = function () use ($file): int {
            clearstatcache();
            return fileperms($file) & 0777;
        };
        AtomicFile::write($file, 'a');
        self::assertSame(0666 & ~umask(), $perms(), 'a new file follows the umask');
        chmod($file, 0640);
        AtomicFile::write($file, 'b');
        self::assertSame(0640, $perms(), 'a replaced file keeps its permissions');
        AtomicFile::write($file, 'c', 0600);
        self::assertSame(0600, $perms());
    }

    public function testBeforeSeesTheWholeFileAndMayCallItOff(): void
    {
        $file = $this->dir . '/file.txt';
        AtomicFile::write($file, 'old');
        self::assertFalse(AtomicFile::write($file, 'new', before: fn (string $tmp): bool => file_get_contents($tmp) !== 'new'));
        self::assertSame('old', file_get_contents($file));
        self::assertSame(['file.txt'], $this->files());

        self::assertTrue(AtomicFile::write($file, 'new', before: fn (string $tmp): bool => touch($tmp, 1000000)));
        clearstatcache();
        self::assertSame(1000000, filemtime($file));
    }

    public function testLocked(): void
    {
        $lock = $this->dir . '/x.lock';
        self::assertSame('held', AtomicFile::locked($lock, function () use ($lock): string {
            self::assertNull(AtomicFile::locked($lock, fn () => 'second', wait: false));
            return 'held';
        }));
        try {
            AtomicFile::locked($lock, fn () => throw new \LogicException('inside'));
        } catch (\LogicException) {
        }
        self::assertSame('free', AtomicFile::locked($lock, fn () => 'free', wait: false), 'released after an exception');
    }
}
