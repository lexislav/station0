<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Whole-file writes that never leave a damaged file behind: the data goes
 * to a temp file in the same folder, and only a completely written one is
 * renamed over the target. A full disk, a quota or missing permissions
 * leave the old file as it was.
 *
 * Every "temp file + rename" in the code goes through here.
 */
final class AtomicFile
{
    /**
     * Write $data to $path. Creates the folder when missing (and removes it
     * again when the write fails).
     *
     * $mode: permissions of the result; null = those of the file being
     * replaced, umask for a new one. $opcache: drop the compiled copy of a
     * PHP file. $before gets the finished temp file right before the
     * rename (to set its mtime, to check the target once more); false from
     * it calls the write off.
     *
     * @param (\Closure(string $tmp): mixed)|null $before
     * @return bool false only when $before called it off
     * @throws \RuntimeException the target is unchanged, no temp file is left
     */
    public static function write(string $path, string $data, ?int $mode = null, bool $opcache = false, ?\Closure $before = null): bool
    {
        $dir  = dirname($path);
        $made = self::makeDir($dir);
        $tmp  = null;
        $done = false;
        try {
            if ($mode === null && is_file($path)) {
                $perms = @fileperms($path);
                $mode  = $perms !== false ? $perms & 0777 : null;
            }
            $tmp = self::temp($dir, $data, $mode, basename($path));
            if ($before !== null && $before($tmp) === false) {
                return false;
            }
            error_clear_last();
            if (!@rename($tmp, $path)) {
                throw self::failure(basename($path));
            }
            $done = true;
        } finally {
            if (!$done) {
                if ($tmp !== null) {
                    @unlink($tmp);
                }
                if ($made) {
                    @rmdir($dir);   // an empty folder would take the slug
                }
            }
        }
        if ($opcache && function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        return true;
    }

    /** write() for caches, logs and records that must not break what they serve: false instead of an exception. */
    public static function tryWrite(string $path, string $data, ?int $mode = null, bool $opcache = false): bool
    {
        try {
            return self::write($path, $data, $mode, $opcache);
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * Run $fn while holding an exclusive lock on $lockFile (created, never
     * removed) — for a read-modify-write of a file, whose own inode changes
     * with every write. $wait false: null at once when another process
     * holds it. A file system without locks runs $fn unlocked when waiting.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return T|null
     * @throws \RuntimeException the lock file cannot be opened
     */
    public static function locked(string $lockFile, \Closure $fn, bool $wait = true): mixed
    {
        self::makeDir(dirname($lockFile));
        error_clear_last();
        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            throw self::failure(basename($lockFile));
        }
        try {
            if (!flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB) && !$wait) {
                return null;
            }
            return $fn();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * A complete temp file with $data in $dir (dot-prefixed: no listing or
     * glob sees it); the caller moves or removes it. $mode is set before
     * the data goes in, so a secret is never readable by others.
     *
     * @throws \RuntimeException nothing is left behind
     */
    public static function temp(string $dir, string $data, ?int $mode = null, string $for = ''): string
    {
        $tmp = $dir . '/.s0-' . bin2hex(random_bytes(8)) . '.tmp';
        error_clear_last();
        $fh = @fopen($tmp, 'xb');
        if ($fh === false) {
            throw self::failure($for);
        }
        if ($mode !== null) {
            @chmod($tmp, $mode);
        }
        $ok = @fwrite($fh, $data) === strlen($data) && @fflush($fh);
        $ok = @fclose($fh) && $ok;
        if (!$ok) {
            $failure = self::failure($for);
            @unlink($tmp);
            throw $failure;
        }
        return $tmp;
    }

    /** True when the folder was created now. */
    private static function makeDir(string $dir): bool
    {
        if (is_dir($dir)) {
            return false;
        }
        error_clear_last();
        if (@mkdir($dir, 0775, true)) {
            return true;
        }
        if (!is_dir($dir)) {
            throw self::failure(basename($dir));
        }
        return false;   // another request was faster
    }

    /** The reason PHP gave, without the function call and its server path. */
    private static function failure(string $name): \RuntimeException
    {
        $reason = (string) preg_replace('/^\w+\(.*?\): /', '', (string) (error_get_last()['message'] ?? ''));
        return new \RuntimeException("Cannot write {$name}" . ($reason !== '' ? ": {$reason}" : '') . '.');
    }
}
