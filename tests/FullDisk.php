<?php

declare(strict_types=1);

namespace Station0\Tests;

/**
 * A disk that fills up: while on, every write to a file under $root stops
 * after $free bytes, the way ENOSPC does (short write, the file stays
 * truncated). Renames, deletes, mkdir and reads work, as on a real full
 * disk. Replaces PHP's `file` wrapper, so any code under test is affected.
 *
 * Always switch it off in a finally / tearDown.
 */
final class FullDisk
{
    private static string $root = '';
    private static int $free = 0;
    private static ?string $only = null;
    /** Writes that go through before the disk is full (counted per opened file). */
    private static int $skip = 0;

    /** @var resource|null */
    public $context;
    /** @var resource|null */
    private $fh = null;
    /** @var resource|null */
    private $dh = null;
    private bool $limited = false;
    private int $written = 0;

    /** $only: regex a path must match to be affected; $skip: files that can still be written first. */
    public static function on(string $root, int $free = 10, ?string $only = null, int $skip = 0): void
    {
        self::$root = $root;
        self::$free = $free;
        self::$only = $only;
        self::$skip = $skip;
        self::hook();
    }

    public static function off(): void
    {
        self::$root = '';
        @stream_wrapper_restore('file');
    }

    private static function hook(): void
    {
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
    }

    private static function native(\Closure $fn): mixed
    {
        stream_wrapper_restore('file');
        try {
            return $fn();
        } finally {
            self::hook();
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->fh = self::native(fn () => ($options & STREAM_REPORT_ERRORS) !== 0
            ? fopen($path, $mode, (bool) ($options & STREAM_USE_PATH))
            : @fopen($path, $mode, (bool) ($options & STREAM_USE_PATH))) ?: null;
        $writes = strpbrk($mode, 'waxc+') !== false && !str_ends_with($path, '.lock');
        if ($this->fh !== null && $writes && str_starts_with($path, self::$root)
            && (self::$only === null || preg_match(self::$only, $path))) {
            $this->limited = self::$skip-- <= 0;
        }
        return $this->fh !== null;
    }

    public function stream_write(string $data): int
    {
        if ($this->limited) {
            $data = substr($data, 0, max(0, self::$free - $this->written));
        }
        $n = $data === '' ? 0 : (int) fwrite($this->fh, $data);
        $this->written += $n;
        return $n;
    }

    public function stream_read(int $count): string|false { return fread($this->fh, $count); }
    public function stream_eof(): bool { return feof($this->fh); }
    public function stream_tell(): int { return (int) ftell($this->fh); }
    public function stream_seek(int $offset, int $whence = SEEK_SET): bool { return fseek($this->fh, $offset, $whence) === 0; }
    public function stream_flush(): bool { return fflush($this->fh); }
    public function stream_close(): void { fclose($this->fh); }
    public function stream_stat(): array|false { return fstat($this->fh); }
    public function stream_truncate(int $size): bool { return ftruncate($this->fh, $size); }
    public function stream_lock(int $op): bool { return $op === 0 || flock($this->fh, $op); }
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool { return false; }
    public function stream_cast(int $as) { return $this->fh; }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return self::native(fn (): bool => match ($option) {
            STREAM_META_TOUCH  => touch($path, ...$value),
            STREAM_META_ACCESS => chmod($path, $value),
            default            => false,
        });
    }

    public function url_stat(string $path, int $flags): array|false
    {
        return self::native(fn () => ($flags & STREAM_URL_STAT_LINK) !== 0 ? @lstat($path) : @stat($path));
    }

    public function unlink(string $path): bool { return self::native(fn (): bool => unlink($path)); }
    public function rename(string $from, string $to): bool { return self::native(fn (): bool => rename($from, $to)); }
    public function rmdir(string $path, int $options): bool { return self::native(fn (): bool => rmdir($path)); }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return self::native(fn (): bool => mkdir($path, $mode, (bool) ($options & STREAM_MKDIR_RECURSIVE)));
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $this->dh = self::native(fn () => opendir($path)) ?: null;
        return $this->dh !== null;
    }

    public function dir_readdir(): string|false { return readdir($this->dh); }
    public function dir_rewinddir(): bool { rewinddir($this->dh); return true; }
    public function dir_closedir(): bool { closedir($this->dh); return true; }
}
