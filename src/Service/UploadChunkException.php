<?php

declare(strict_types=1);

namespace Station0\Service;

/** A refused chunk (UploadChunks): HTTP status + where the upload stands. */
final class UploadChunkException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?string $uploadId = null,
        public readonly ?int $received = null,
    ) {
        parent::__construct($message);
    }
}
