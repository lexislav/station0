<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Http\Message\UploadedFileInterface;
use Slim\Psr7\UploadedFile;

/**
 * Chunked admin uploads: a large file arrives as a series of requests, each
 * small enough for PHP's `post_max_size` and the web server's body limit.
 *
 *   {dir}/{id}/meta.json   owner, target, name, total, received, created
 *   {dir}/{id}/data        the bytes so far (appended in order)
 *
 * The first chunk (offset 0, no id) opens an upload and gets a random id;
 * later chunks name it and must come from the same owner (admin user) for
 * the same target (page / item + field). A chunk at the wrong offset is
 * refused with the offset the server has (`received`), so the browser can
 * resume after a dropped request. When `received` reaches `total` the file is
 * handed back as an UploadedFile for MediaService's usual checks; the caller
 * then calls discard(). Uploads untouched for TTL seconds are pruned when the
 * next one starts.
 */
final class UploadChunks
{
    public const TTL = 86400;
    /** Free disk space kept beyond the file being assembled. */
    private const DISK_RESERVE = 50 * 1024 * 1024;

    public function __construct(private readonly string $dir) {}

    /**
     * Take one chunk.
     *
     * @return array{done: bool, upload: string, received: int, file?: UploadedFileInterface}
     * @throws UploadChunkException
     */
    public function receive(
        string $owner,
        string $target,
        string $uploadId,
        int $offset,
        int $total,
        string $name,
        UploadedFileInterface $chunk,
        int $limit,
    ): array {
        if ($chunk->getError() !== UPLOAD_ERR_OK) {
            throw new UploadChunkException('The chunk did not arrive (PHP upload error ' . $chunk->getError() . ')', 400);
        }
        $src = $chunk->getStream()->getMetadata('uri');
        $len = (int) $chunk->getSize();
        if (!is_string($src) || $len <= 0) {
            throw new UploadChunkException('Empty chunk', 400);
        }

        if ($uploadId === '') {
            if ($offset !== 0 || $total <= 0 || trim($name) === '') {
                throw new UploadChunkException('A new upload starts at offset 0 with its total size and name', 400);
            }
            if ($total > $limit) {
                throw new UploadChunkException('File too large', 413);
            }
            $this->prune();
            $this->ensureDir();
            $free = @disk_free_space($this->dir);
            if (is_float($free) && $free < $total + self::DISK_RESERVE) {
                throw new UploadChunkException('Not enough disk space on the server for this file', 507);
            }
            $uploadId = bin2hex(random_bytes(16));
            mkdir($this->dir . '/' . $uploadId, 0775);
            $meta = [
                'owner' => $owner, 'target' => $target, 'name' => $name,
                'total' => $total, 'received' => 0, 'created' => time(),
            ];
            $this->writeMeta($uploadId, $meta);
        }

        $path = $this->pathOf($uploadId);
        $lock = $path === null ? false : @fopen($path . '/meta.json', 'r+');
        if ($lock === false) {
            throw new UploadChunkException('Unknown or expired upload — start again', 404);
        }
        try {
            flock($lock, LOCK_EX);
            $meta = json_decode((string) stream_get_contents($lock), true);
            if (!is_array($meta) || ($meta['owner'] ?? null) !== $owner || ($meta['target'] ?? null) !== $target) {
                throw new UploadChunkException('Unknown or expired upload — start again', 404);
            }
            $received = (int) $meta['received'];
            if ($offset !== $received || $total !== (int) $meta['total']) {
                throw new UploadChunkException('Chunk out of order', 409, $uploadId, $received);
            }
            if ($received + $len > $meta['total']) {
                throw new UploadChunkException('Chunk goes past the announced size', 400);
            }

            $in  = fopen($src, 'rb');
            $out = fopen($path . '/data', 'ab');
            if ($in === false || $out === false) {
                throw new UploadChunkException('Cannot store the chunk', 500);
            }
            $copied = stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            if ($copied !== $len) {
                // Cut the partial write back so a retry starts clean.
                $h = fopen($path . '/data', 'r+');
                if ($h !== false) {
                    ftruncate($h, $received);
                    fclose($h);
                }
                throw new UploadChunkException('Cannot store the chunk', 500, $uploadId, $received);
            }

            $meta['received'] = $received + $len;
            ftruncate($lock, 0);
            rewind($lock);
            fwrite($lock, (string) json_encode($meta));
            fflush($lock);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $out = ['done' => $meta['received'] === $meta['total'], 'upload' => $uploadId, 'received' => $meta['received']];
        if ($out['done']) {
            clearstatcache(true, $path . '/data');
            $out['file'] = new UploadedFile($path . '/data', (string) $meta['name'], null, (int) filesize($path . '/data'), UPLOAD_ERR_OK);
        }
        return $out;
    }

    /** Remove an upload (cancelled, finished, or refused after assembly). Owner checked when given. */
    public function discard(string $uploadId, ?string $owner = null): bool
    {
        $path = $this->pathOf($uploadId);
        if ($path === null) {
            return false;
        }
        if ($owner !== null) {
            $meta = json_decode((string) @file_get_contents($path . '/meta.json'), true);
            if (!is_array($meta) || ($meta['owner'] ?? null) !== $owner) {
                return false;
            }
        }
        $this->removeDir($path);
        return true;
    }

    /** Delete uploads untouched for TTL seconds. Returns how many. */
    public function prune(?int $now = null): int
    {
        $now ??= time();
        $count = 0;
        foreach (glob($this->dir . '/*', GLOB_ONLYDIR) ?: [] as $path) {
            if (!preg_match('/^[a-f0-9]{32}$/', basename($path))) {
                continue;
            }
            $touched = max((int) @filemtime($path . '/data'), (int) @filemtime($path . '/meta.json'), (int) @filemtime($path));
            if ($touched < $now - self::TTL) {
                $this->removeDir($path);
                $count++;
            }
        }
        return $count;
    }

    private function pathOf(string $uploadId): ?string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) {
            return null;
        }
        $path = $this->dir . '/' . $uploadId;
        return is_dir($path) ? $path : null;
    }

    private function writeMeta(string $uploadId, array $meta): void
    {
        file_put_contents($this->dir . '/' . $uploadId . '/meta.json', json_encode($meta));
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new UploadChunkException('Cannot create the upload directory', 500);
        }
    }

    private function removeDir(string $path): void
    {
        foreach (scandir($path) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                @unlink($path . '/' . $f);
            }
        }
        @rmdir($path);
    }
}
