<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Which `*.twig` files in the templates folder are page templates: a plain
 * name (letters, digits, `-`, `_`), never `layout`. Companion files such as
 * `<template>.markdown.twig` (SEO plugin) are not — a dotted name could not
 * be stored either (`page.en.txt` is a translation).
 */
final class PageTemplates
{
    public static function isName(string $name): bool
    {
        return $name !== 'layout' && preg_match('/^[A-Za-z0-9_-]+$/', $name) === 1;
    }

    /** @return list<string> sorted names */
    public static function in(string $dir): array
    {
        if ($dir === '' || !is_dir($dir)) {
            return [];
        }
        $names = [];
        foreach (glob(rtrim($dir, '/') . '/*.twig') ?: [] as $file) {
            $name = basename($file, '.twig');
            if (self::isName($name)) {
                $names[] = $name;
            }
        }
        sort($names);
        return $names;
    }
}
