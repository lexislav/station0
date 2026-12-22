<?php

declare(strict_types=1);

namespace Station0\Plugin\Feed;

use Station0\Service\AccessPolicy;
use Station0\Service\ContentQuery;
use Station0\Service\ContentRepository;
use Station0\Service\FileCache;
use Station0\Service\Languages;
use Station0\Service\MediaService;
use Station0\Service\Page;
use Station0\Service\PageRenderer;
use Station0\Service\ThumbService;
use Station0\Support\PageOrder;
use Station0\Support\Text;

/**
 * The feeds of a site (bundled plugin `feed`, docs/feed.md): which exist,
 * which one a request path asks for, their entries and their XML.
 *
 * A feed definition: `path` (folder path of the feed, `/blog/feed.xml`),
 * `sources` (parent pages whose children it lists), `deep`, `templates`
 * (per source; [] = any), `limit`, `format`, `title`, `description`,
 * `fullContent`, `site` (the site-wide feed).
 *
 * `feeds: auto` = one feed per live stream (a page with
 * `AllowedChildTemplates`) at `<stream>/feed.xml`, listing its children of
 * the allowed templates; `site: true` adds `/feed.xml` with the newest
 * entries of every feed. Entries come from ContentQuery::pages() as an
 * anonymous visitor sees them: live, listed, in the current language
 * (fallback rules included), never members-only. Newest first by the
 * stream's date (`PublishedAt` → `PublishAt` → `Updated` → file mtime).
 *
 * Every definition is resolved in the current language, so a stream
 * untranslated in "404" mode has no feed in that language.
 */
final class Feeds
{
    public const GENERATOR = 'Station0';

    /** @var array<string, list<array<string, mixed>>> definitions per language */
    private array $memo = [];

    /**
     * @param array<string, mixed> $o normalized plugin options (Plugin::configure())
     * @param string $base origin of every URL
     * @param ?string $idBase origin in the ids (`<guid>`, Atom `<id>`) when it differs from
     *        $base: readers know an entry by its id, so a new URL host must not change it
     */
    public function __construct(
        private readonly array $o,
        private readonly ContentQuery $query,
        private readonly ContentRepository $pages,
        private readonly Languages $languages,
        private readonly PageRenderer $renderer,
        private readonly MediaService $media,
        private readonly AccessPolicy $access,
        private readonly ?ThumbService $thumbs,
        private readonly ?FileCache $cache,
        private readonly string $siteName,
        private readonly string $base,
        private readonly ?string $idBase = null,
    ) {}

    /** Current language ('' on a single-language site). */
    public function lang(): string
    {
        return $this->languages->enabled() ? $this->languages->current() : '';
    }

    // ── Definitions ──────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> the feeds that exist in the current language */
    public function definitions(): array
    {
        return $this->memo[$this->lang()] ??= $this->build();
    }

    /** @return list<array<string, mixed>> */
    private function build(): array
    {
        $feeds = [];
        if ($this->o['feeds'] === 'auto') {
            $streams = array_filter(
                $this->query->pages(['deep' => true, 'includeUnlisted' => true])->items,
                fn (Page $p): bool => $p->allowedChildTemplates !== [],
            );
            foreach ($streams as $stream) {
                $feeds[] = [
                    'path'        => self::defaultPath($stream->urlPath),
                    'sources'     => [['path' => $stream->urlPath, 'deep' => false, 'templates' => $stream->allowedChildTemplates]],
                    'limit'       => $this->o['limit'],
                    'format'      => $this->o['format'],
                    'title'       => null,
                    'description' => null,
                    'fullContent' => $this->o['fullContent'],
                    'site'        => false,
                ];
            }
        } else {
            foreach ($this->o['feeds'] as $def) {
                // A feed of a page that is not live here (draft, untranslated, members-only) does not exist.
                if ($def['sources'][0]['path'] !== '/' && $this->livePage($def['sources'][0]['path']) === null) {
                    continue;
                }
                $feeds[] = $def;
            }
        }
        if ($this->o['site'] && $feeds !== []) {
            $taken = in_array('/feed.xml', array_column($feeds, 'path'), true);
            if (!$taken) {
                $sources = [];
                foreach ($feeds as $f) {
                    array_push($sources, ...$f['sources']);
                }
                $feeds[] = [
                    'path'        => '/feed.xml',
                    'sources'     => $sources,
                    'limit'       => $this->o['limit'],
                    'format'      => $this->o['format'],
                    'title'       => null,
                    'description' => null,
                    'fullContent' => $this->o['fullContent'],
                    'site'        => true,
                ];
            }
        }
        return $feeds;
    }

    /** `/blog` ⇒ `/blog/feed.xml`, `/` ⇒ `/feed.xml`. */
    public static function defaultPath(string $source): string
    {
        return rtrim($source, '/') . '/feed.xml';
    }

    /**
     * The feed a request path asks for (language prefix stripped; may carry
     * translated slugs), or null.
     *
     * @return array<string, mixed>|null
     */
    public function match(string $path): ?array
    {
        $path = '/' . trim(rawurldecode($path), '/');
        $dir  = dirname($path);
        $file = basename($path);
        $folder = $dir === '/' ? '/' : ($this->pages->resolvePublicPath($dir) ?? $dir);
        $candidates = [$path, ($folder === '/' ? '' : $folder) . '/' . $file];
        foreach ($this->definitions() as $def) {
            if (in_array($def['path'], $candidates, true)) {
                return $def;
            }
        }
        return null;
    }

    /** Absolute URL of a feed in the current language (`/en/news/feed.xml`). */
    public function url(array $def): string
    {
        $dir  = dirname($def['path']);
        $file = basename($def['path']);
        $public = $dir === '/' ? '' : rtrim($this->pages->publicPathOf($dir), '/');
        return $this->absolute($this->languages->url($public . '/' . $file, $this->lang() ?: null));
    }

    /**
     * Feeds to announce on $page (`<link rel="alternate">`, Twig `feeds()`):
     * on the home page every feed, elsewhere the feeds whose source is the
     * page or one of its ancestors.
     *
     * @return list<array{title: string, url: string, type: string, format: string, path: string}>
     */
    public function linksFor(?Page $page): array
    {
        $out = [];
        foreach ($this->definitions() as $def) {
            if ($page !== null && $page->urlPath !== '/' && !$this->covers($def, $page->urlPath)) {
                continue;
            }
            $out[] = [
                'title'  => $this->title($def),
                'url'    => $this->url($def),
                'type'   => Xml::TYPES[$def['format']],
                'format' => $def['format'],
                'path'   => $def['path'],
            ];
        }
        return $out;
    }

    private function covers(array $def, string $urlPath): bool
    {
        if ($def['site']) {
            return false;
        }
        foreach ($def['sources'] as $s) {
            if ($s['path'] !== '/' && ($urlPath === $s['path'] || str_starts_with($urlPath, $s['path'] . '/'))) {
                return true;
            }
        }
        return false;
    }

    public function title(array $def): string
    {
        $own = $this->pick($def['title']);
        if ($own !== '') {
            return $own;
        }
        if ($def['site'] || count($def['sources']) !== 1 || $def['sources'][0]['path'] === '/') {
            return $this->siteName;
        }
        $page = $this->livePage($def['sources'][0]['path']);
        $name = $page !== null ? $page->title : '';
        return $name === '' ? $this->siteName : ($this->siteName === '' ? $name : $name . ' – ' . $this->siteName);
    }

    // ── Entries ──────────────────────────────────────────────────────────

    /** @return list<Page> newest first, at most `limit` */
    public function entries(array $def): array
    {
        $all = [];
        foreach ($def['sources'] as $s) {
            $options = [
                'parent'          => $s['path'],
                'deep'            => $s['deep'],
                'sort'            => PageOrder::DATE_DESC,
                'limit'           => $def['limit'],
                'includeUnlisted' => $this->o['includeUnlisted'],
            ];
            if ($s['templates'] !== []) {
                $options['template'] = $s['templates'];
            }
            foreach ($this->query->pages($options)->items as $page) {
                $all[$page->urlPath] ??= $page;
            }
        }
        $all = array_values($all);
        if (count($def['sources']) > 1) {
            $all = PageOrder::sort($all, PageOrder::DATE_DESC, '', fn (Page $p): ?int => $this->pages->indexedMtime($p));
        }
        return array_slice($all, 0, $def['limit']);
    }

    // ── Document ─────────────────────────────────────────────────────────

    /**
     * The feed's XML with its validators. The entry list is read from the
     * content index on every request (cheap); the XML is built only when
     * that list, a file in it or the way it renders (PageRenderer::signature())
     * changed (key = signature).
     *
     * @return array{xml: string, etag: string, modified: int}
     */
    public function document(array $def, bool $signedIn = false): array
    {
        $entries  = $this->entries($def);
        $flushed  = $this->cache?->flushedAt() ?? 0;
        $modified = $flushed;
        $sig      = [$def, $this->lang(), $this->base, $this->idBase, $signedIn, $flushed, $this->o['summary'], $this->o['image'],
            $this->o['summaryLength'], $this->siteName, $this->renderer->signature()];
        foreach ($entries as $page) {
            $mtime = $this->mtime($page);
            $modified = max($modified, $mtime, min(time(), PageOrder::dateOf($page) ?? 0));
            $sig[] = [$page->urlPath, $mtime, $page->title, $this->renderer->signature($page->template)];
        }
        $hash = sha1(serialize($sig));
        $etag = '"' . substr($hash, 0, 24) . '"';
        $modified = $modified > 0 ? $modified : time();

        $key = 'feed:' . $hash;
        $xml = $signedIn ? null : $this->cache?->get($key);
        if ($xml === null) {
            $xml = Xml::render($def['format'], $this->feedData($def, $entries, $modified), array_map(
                fn (Page $p): array => $this->entryData($p, $def['fullContent']),
                $entries,
            ));
            if (!$signedIn) {
                $this->cache?->set($key, $xml);
            }
        }
        return ['xml' => $xml, 'etag' => $etag, 'modified' => $modified];
    }

    /** @param list<Page> $entries */
    private function feedData(array $def, array $entries, int $modified): array
    {
        $source = !$def['site'] && count($def['sources']) === 1 ? $this->livePage($def['sources'][0]['path']) : null;
        $link   = $source !== null ? $this->pageUrl($source) : $this->absolute($this->languages->url('/', $this->lang() ?: null));
        $description = $this->pick($def['description']);
        if ($description === '' && $source !== null) {
            $description = $this->summaryOf($source, false);
        }
        $updated = 0;
        foreach ($entries as $p) {
            $updated = max($updated, $this->updatedOf($p));
        }
        return [
            'title'       => $this->title($def),
            'link'        => $link,
            'self'        => $this->url($def),
            'id'          => $this->idOf($this->url($def)),
            'description' => $description,
            'language'    => $this->languageTag(),
            'updated'     => $updated ?: $modified,
            'author'      => $this->siteName !== '' ? $this->siteName : (string) parse_url($this->base, PHP_URL_HOST),
            'generator'   => self::GENERATOR,
        ];
    }

    /** @return array<string, mixed> */
    private function entryData(Page $page, bool $full): array
    {
        $html = null;
        try {
            $html = $this->renderer->render($page, $this->pages->mtime($page->urlPath));
        } catch (\Throwable) {
        }
        $url       = $this->pageUrl($page);
        $published = PageOrder::dateOf($page, fn (Page $p): ?int => $this->mtime($p)) ?? time();
        return [
            'title'     => trim((string) preg_replace('/\s+/u', ' ', $page->title)),
            'url'       => $url,
            'id'        => $this->idOf($url),
            'published' => $published,
            'updated'   => max($published, $this->updatedOf($page)),
            'author'    => trim((string) $page->author),
            'summary'   => $this->summaryOf($page, true, $html),
            'content'   => $full && $html !== null ? $this->absolutize($html) : null,
            'image'     => $this->imageOf($page, $html),
        ];
    }

    /** Plain-text summary: the first filled `summary` field, else (with $excerpt) the start of the text. */
    private function summaryOf(Page $page, bool $excerpt, ?string $html = null): string
    {
        $max = $this->o['summaryLength'];
        foreach ($this->o['summary'] as $field) {
            $value = $page->extra[strtolower($field)] ?? null;
            if (is_string($value) && ($text = Text::fromMarkdown($value, $max)) !== '') {
                return $text;
            }
        }
        if (!$excerpt || $html === null) {
            return '';
        }
        $html = (string) preg_replace('#<(h[1-6]|figure|figcaption|script|style)\b[^>]*>.*?</\1>#is', ' ', $html);
        return Text::plain($html, $max);
    }

    /**
     * The entry's image: the first filled `image` field, else the first
     * image of the text. Page-local (`/media`) JPEG / PNG / GIF / WebP only,
     * never members-only media.
     *
     * @return array{url: string, length: int, type: string, thumb: ?string, width: ?int, height: ?int}|null
     */
    private function imageOf(Page $page, ?string $html): ?array
    {
        $candidates = [];
        foreach ($this->o['image'] as $field) {
            $value = $page->extra[strtolower($field)] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $candidates[] = $this->media->resolveRef($value, $page->urlPath);
            }
        }
        if ($html !== null && preg_match_all('/<img\b[^>]*\bsrc="([^"]+)"/i', $html, $m)) {
            foreach ($m[1] as $src) {
                $candidates[] = ThumbService::sourceOf(html_entity_decode($src, ENT_QUOTES));
            }
        }
        foreach ($candidates as $src) {
            if (!str_starts_with($src, '/media/')) {
                continue;
            }
            $rel = substr(strtok($src, '?#') ?: $src, strlen('/media/'));
            if ($this->access->mediaRequiresMember($rel)) {
                continue;
            }
            $asset = $this->media->resolveAsset($rel);
            if ($asset === null || !in_array($asset['mime'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                continue;
            }
            $thumb = $width = $height = null;
            $size  = @getimagesize($asset['path']);
            if ($this->thumbs !== null && $size !== false && $size[0] > 0) {
                $url = $this->thumbs->url($src, 1200, 0, 'contain', 'original');
                $plan = ThumbService::plan($size[0], $size[1], 1200, 0, false);
                $thumb = $this->absolute($url);
                [$width, $height] = $url === $src ? [$size[0], $size[1]] : [$plan['dw'], $plan['dh']];
            }
            return [
                'url'    => $this->absolute($src),
                'length' => (int) @filesize($asset['path']),
                'type'   => $asset['mime'],
                'thumb'  => $thumb,
                'width'  => $width,
                'height' => $height,
            ];
        }
        return null;
    }

    /** Site-relative `href` / `src` / `poster` / `srcset` URLs made absolute (feed readers have no base). */
    public function absolutize(string $html): string
    {
        $html = (string) preg_replace_callback(
            '#\b(href|src|poster)=(["\'])(/(?!/)[^"\']*)\2#i',
            fn (array $m): string => $m[1] . '=' . $m[2] . $this->base . $m[3] . $m[2],
            $html,
        );
        return (string) preg_replace_callback(
            '#\bsrcset=(["\'])([^"\']*)\1#i',
            fn (array $m): string => 'srcset=' . $m[1] . preg_replace_callback(
                '#(^|,\s*)(/(?!/)\S+)#',
                fn (array $s): string => $s[1] . $this->base . $s[2],
                $m[2],
            ) . $m[1],
            $html,
        );
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function livePage(string $path): ?Page
    {
        $page = $this->pages->find($path);
        if ($page === null || !$page->isLive() || $this->access->pageRequiresMember($page->urlPath, $page)) {
            return null;
        }
        return $page;
    }

    public function pageUrl(Page $page): string
    {
        $path = $page->publicPath !== '' ? $page->publicPath : $page->urlPath;
        return $this->absolute($this->languages->url($path, $this->languages->enabled() ? ($page->lang ?: $this->lang()) : null));
    }

    private function absolute(string $path): string
    {
        return $this->base . '/' . ltrim($path, '/');
    }

    /** The permanent id of one of our URLs: the same address on $idBase. */
    private function idOf(string $url): string
    {
        return $this->idBase === null ? $url : $this->idBase . substr($url, strlen($this->base));
    }

    /** `Updated:` of the page, else the newest of its files. */
    private function updatedOf(Page $page): int
    {
        $ts = $page->updated !== null && trim($page->updated) !== '' ? strtotime($page->updated) : false;
        return $ts !== false ? $ts : $this->mtime($page);
    }

    private function mtime(Page $page): int
    {
        $mtime = $this->pages->indexedMtime($page) ?? 0;
        if ($page->translationFile !== null && $page->translated && is_file($page->translationFile)) {
            $mtime = max($mtime, (int) filemtime($page->translationFile));
        }
        return $mtime;
    }

    private function languageTag(): string
    {
        $lang = $this->lang();
        if ($lang === '') {
            $lang = (string) ($this->o['language'] ?? '');   // config `locale` of a single-language site
        } else {
            $locale = $this->languages->locale($lang);
            $lang   = str_starts_with(strtolower($locale), strtolower($lang)) ? $locale : $lang;
        }
        return strtolower(str_replace('_', '-', trim($lang)));
    }

    /** A per-language option: a string, or a map keyed by language code. */
    private function pick(mixed $value): string
    {
        return trim($this->languages->pick($value, $this->lang()));
    }
}
