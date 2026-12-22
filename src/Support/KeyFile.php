<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * A random secret kept in a file (mode 0600), created on first use: the
 * thumbnail signing key, the two-factor box key, the IndexNow key.
 *
 * The file appears complete or not at all, and concurrent first requests
 * agree on one key — nobody ever gets an empty one.
 */
final class KeyFile
{
    /**
     * The key in $file (64 hex characters when generated here). An empty
     * file — a creation cut short — gets a new key; one that cannot be
     * read is never replaced.
     *
     * @throws \RuntimeException the file cannot be read or created
     */
    public static function loadOrCreate(string $file): string
    {
        $key = self::read($file);
        if ($key !== '') {
            return $key;
        }
        $key = bin2hex(random_bytes(32));
        if (!is_file($file) && self::create($file, $key)) {
            return $key;
        }
        // Another request was faster, the file is empty, or the file system
        // has no hard links.
        return AtomicFile::locked($file . '.lock', static function () use ($file, $key): string {
            clearstatcache(true, $file);
            $current = self::read($file);
            if ($current !== '') {
                return $current;
            }
            AtomicFile::write($file, $key . "\n", 0600);
            return $key;
        });
    }

    private static function read(string $file): string
    {
        if (!is_file($file)) {
            return '';
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException('Cannot read ' . basename($file) . '.');
        }
        return trim($raw);
    }

    /** Create-if-absent in one step: link() never replaces an existing file. */
    private static function create(string $file, string $key): bool
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = AtomicFile::temp($dir, $key . "\n", 0600, basename($file));
        try {
            return function_exists('link') && @link($tmp, $file);
        } finally {
            @unlink($tmp);
        }
    }
}
