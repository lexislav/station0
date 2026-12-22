<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\AtomicFile;

final class FileCache
{
    public function __construct(private readonly string $dir)
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
    }

    public function get(string $key): ?string
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return null;
        }
        $data = file_get_contents($path);
        return $data === false ? null : $data;
    }

    /** Best effort: what cannot be written is a miss next time, never an error (nor an older value). */
    public function set(string $key, string $value): void
    {
        if (!AtomicFile::tryWrite($this->path($key), $value)) {
            $this->forget($key);
        }
    }

    public function forget(string $key): void
    {
        $path = $this->path($key);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function flush(): int
    {
        @touch($this->dir . '/.flushed');
        clearstatcache(true, $this->dir . '/.flushed');
        $count = 0;
        foreach (glob($this->dir . '/*.cache') ?: [] as $file) {
            if (@unlink($file)) {
                $count++;
            }
        }
        return $count;
    }

    /** When flush() last ran (any content change through the app, cache:clear, a passed schedule); 0 = never. */
    public function flushedAt(): int
    {
        return (int) @filemtime($this->dir . '/.flushed');
    }

    private function path(string $key): string
    {
        return $this->dir . '/' . sha1($key) . '.cache';
    }
}
