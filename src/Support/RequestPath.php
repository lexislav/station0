<?php

declare(strict_types=1);

namespace Station0\Support;

use Psr\Http\Message\UriInterface;

/**
 * The request path exactly as sent. Slim's Uri::getPath() reduces leading
 * slashes to one (`//about` ⇒ `/about`, so it cannot be mistaken for an
 * authority), which would hide the non-canonical form from PageController's
 * one-URL-per-page check; the string form keeps them.
 */
final class RequestPath
{
    public static function raw(UriInterface $uri): string
    {
        $path = $uri->getPath();
        if (!str_starts_with($path, '/')) {
            return $path;
        }
        $full  = (string) $uri;
        $start = $uri->getAuthority() !== '' ? strpos($full, '/', strlen($uri->getScheme()) + 3) : 0;
        if ($start === false) {
            return $path;
        }
        $raw = substr($full, $start, strcspn($full, '?#', $start));
        return $raw !== '' && ltrim($raw, '/') === ltrim($path, '/') ? $raw : $path;
    }
}
