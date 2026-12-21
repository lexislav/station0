<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Station0\Service\ContentRepository;
use Station0\Service\FileCache;
use Station0\Service\Languages;
use Station0\Service\Page;

/**
 * `/sitemap.xml`: one `<url>` per indexable page and language, with
 * `xhtml:link` alternates on multilingual sites. Same rules as the head
 * (Resolver::indexable()). Cached in FileCache, so it is rebuilt after any
 * content save, `cache:clear` or scheduled visibility change.
 */
final class Sitemap
{
    public function __construct(
        private readonly Resolver $seo,
        private readonly ContentRepository $pages,
        private readonly Languages $languages,
        private readonly ?FileCache $cache = null,
    ) {}

    public function xml(): string
    {
        $key = 'seo:sitemap:' . $this->seo->base();
        $cached = $this->cache?->get($key);
        if ($cached !== null) {
            return $cached;
        }
        $xml = $this->build();
        $this->cache?->set($key, $xml);
        return $xml;
    }

    /** @return list<array{loc: string, lastmod: ?string, alternates: list<array{hreflang: string, url: string}>}> */
    public function entries(): array
    {
        $codes = $this->languages->enabled() ? $this->languages->codes() : [''];
        $out   = [];
        // Every page, live or not: status and dates are per translation, so a
        // draft in the default language can be live in another. included()
        // decides per language.
        foreach ($this->pages->in('')->all() as $default) {
            $group = [];
            foreach ($codes as $code) {
                $page = $code === '' || $this->languages->isDefault($code)
                    ? $default
                    : $this->pages->in($code)->find($default->urlPath);
                if ($page === null || !$this->included($page)) {
                    continue;
                }
                $group[$code] = ['page' => $page, 'loc' => $this->seo->url($page)];
            }
            $alternates = [];
            if (count($group) > 1) {
                foreach ($group as $code => $g) {
                    $alternates[] = ['hreflang' => Resolver::hreflang($code), 'url' => $g['loc']];
                }
                $xDefault = $this->seo->xDefault(array_map(
                    fn (string $code, array $g) => ['code' => $code, 'url' => $g['loc']],
                    array_keys($group),
                    $group,
                ));
                if ($xDefault !== null) {
                    $alternates[] = ['hreflang' => 'x-default', 'url' => $xDefault];
                }
            }
            foreach ($group as $g) {
                $out[] = ['loc' => $g['loc'], 'lastmod' => self::lastmod($g['page']), 'alternates' => $alternates];
            }
        }
        return $out;
    }

    private function included(Page $page): bool
    {
        return $this->seo->discoverable($page);
    }

    /** `Updated:` of the page (translation), else its file's mtime — never "now". */
    public static function lastmod(Page $page): ?string
    {
        if (($iso = Head::iso($page->updated)) !== null) {
            return $iso;
        }
        $file = $page->translationFile !== null && $page->translated ? $page->translationFile : $page->filePath;
        if ($file === '' || !is_file($file)) {
            return null;
        }
        return date('c', (int) filemtime($file));
    }

    private function build(): string
    {
        $entries = $this->entries();
        $xhtml   = false;
        foreach ($entries as $e) {
            $xhtml = $xhtml || $e['alternates'] !== [];
        }
        $esc = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $out = ['<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
            . ($xhtml ? ' xmlns:xhtml="http://www.w3.org/1999/xhtml"' : '') . '>'];
        foreach ($entries as $e) {
            $out[] = '  <url>';
            $out[] = '    <loc>' . $esc($e['loc']) . '</loc>';
            if ($e['lastmod'] !== null) {
                $out[] = '    <lastmod>' . $esc($e['lastmod']) . '</lastmod>';
            }
            foreach ($e['alternates'] as $a) {
                $out[] = '    <xhtml:link rel="alternate" hreflang="' . $esc($a['hreflang']) . '" href="' . $esc($a['url']) . '"/>';
            }
            $out[] = '  </url>';
        }
        $out[] = '</urlset>';
        return implode("\n", $out) . "\n";
    }
}
