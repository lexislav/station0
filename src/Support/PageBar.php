<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * A bar the core puts on top of a public page (preview, "signed in as"):
 * right after <body>, styled inline, so the site's templates need nothing.
 */
final class PageBar
{
    /** @param string $inner escaped HTML: a text and one action */
    public static function inject(string $html, string $id, string $color, string $inner): string
    {
        $bar = '<div id="' . $id . '" role="status" style="position:sticky;top:0;z-index:2147483647;'
            . 'display:flex;gap:1rem;align-items:center;justify-content:space-between;padding:.5rem 1rem;'
            . 'background:' . $color . ';color:#fff;font:14px/1.4 system-ui,sans-serif">' . $inner . '</div>';
        $count = 0;
        $html  = (string) preg_replace('/<body\b[^>]*>/i', '$0' . str_replace(['\\', '$'], ['\\\\', '\\$'], $bar), $html, 1, $count);
        return $count > 0 ? $html : $bar . $html;
    }
}
