<?php

declare(strict_types=1);

namespace Station0\Support;

use Psr\Log\LoggerInterface;

/**
 * Log line for a deprecated setting or file a site still uses — at most once
 * a day per $id, however many requests run into it. The last time is the
 * mtime of an empty marker file `{$dir}/.deprecated-<id>` (the cache folder;
 * `cache:clear` keeps it), so a repeated call costs one stat.
 */
final class Deprecation
{
    public const EVERY = 86400;

    /** @return bool whether the line was logged now */
    public static function warn(?LoggerInterface $logger, string $dir, string $id, string $message): bool
    {
        if ($logger === null) {
            return false;
        }
        $marker = $dir . '/.deprecated-' . $id;
        $last   = @filemtime($marker);
        if ($last !== false && time() - $last < self::EVERY) {
            return false;
        }
        // Another user's file (CLI vs. web server) can be replaced, not touched.
        // A marker that cannot be written ⇒ no line: it would come on every request.
        if (!@touch($marker) && !(@unlink($marker) && @touch($marker))) {
            return false;
        }
        $logger->warning('Deprecated: ' . $message);
        return true;
    }
}
