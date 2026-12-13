<?php

declare(strict_types=1);

namespace Station0\Support;

use Psr\Http\Message\StreamInterface;

/**
 * Read-only stream over bytes $start … $start + $length - 1 of a file, read
 * as the response is sent (Slim's emitter reads it in small chunks) — a large
 * video never sits in memory or in a temp copy. rewind() returns to $start,
 * so the emitter's rewind does not widen the range.
 */
final class FileRangeStream implements StreamInterface
{
    /** @var resource|null */
    private $handle;
    private int $pos = 0;

    public function __construct(string $path, private readonly int $start, private readonly int $length)
    {
        $h = fopen($path, 'rb');
        if ($h === false) {
            throw new \RuntimeException('Cannot open ' . $path);
        }
        $this->handle = $h;
        fseek($h, $start);
    }

    public function __toString(): string
    {
        try {
            $this->rewind();
            return $this->getContents();
        } catch (\Throwable) {
            return '';
        }
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function detach()
    {
        $h = $this->handle;
        $this->handle = null;
        return $h;
    }

    public function getSize(): ?int
    {
        return $this->length;
    }

    public function tell(): int
    {
        return $this->pos;
    }

    public function eof(): bool
    {
        return $this->handle === null || $this->pos >= $this->length;
    }

    public function isSeekable(): bool
    {
        return $this->handle !== null;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $target = match ($whence) {
            SEEK_CUR => $this->pos + $offset,
            SEEK_END => $this->length + $offset,
            default  => $offset,
        };
        if ($this->handle === null || $target < 0 || $target > $this->length) {
            throw new \RuntimeException('Cannot seek to ' . $target);
        }
        fseek($this->handle, $this->start + $target);
        $this->pos = $target;
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('Read-only stream');
    }

    public function isReadable(): bool
    {
        return $this->handle !== null;
    }

    public function read(int $length): string
    {
        if ($this->handle === null) {
            throw new \RuntimeException('Stream is closed');
        }
        $length = min($length, $this->length - $this->pos);
        if ($length <= 0) {
            return '';
        }
        $data = (string) fread($this->handle, $length);
        $this->pos += strlen($data);
        if ($data === '' && feof($this->handle)) {
            $this->pos = $this->length; // file shrank under us: stop
        }
        return $data;
    }

    public function getContents(): string
    {
        $out = '';
        while (!$this->eof()) {
            $chunk = $this->read(65536);
            if ($chunk === '') {
                break;
            }
            $out .= $chunk;
        }
        return $out;
    }

    public function getMetadata(?string $key = null)
    {
        $meta = $this->handle !== null ? stream_get_meta_data($this->handle) : [];
        return $key === null ? $meta : ($meta[$key] ?? null);
    }
}
