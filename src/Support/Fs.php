<?php

declare(strict_types=1);

namespace Station0\Support;

/** File-system helpers shared by the content repositories. */
final class Fs
{
    /** rm -r without following symlinks (a link is removed, never entered). */
    public static function removeTree(string $dir): bool
    {
        if (is_link($dir) || !is_dir($dir)) {
            return @unlink($dir);
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        $ok = true;
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $ok = ($item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname())) && $ok;
        }
        return @rmdir($dir) && $ok;
    }
}
