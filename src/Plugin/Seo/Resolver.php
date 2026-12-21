<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Station0\Plugin\PluginFields;
use Station0\Service\AccessPolicy;
use Station0\Service\CollectionItem;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\MediaService;
use Station0\Service\Page;
use Station0\Service\PageFields;
use Station0\Service\ThumbService;
use Station0\Support\BodyBlocks;
use Station0\Support\Visibility;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Everything the SEO plugin says about a page, in one place: whether it is
 * indexable, its title, description, share image, canonical URL, robots
 * flags, language alternates and the facts behind its structured data
 * (breadcrumb trail, schema.org type, dates, author, FAQ). The head tags,
 * the JSON-LD graph, the sitemap and robots.txt all ask this class, so they
 * never disagree.
 */
final class Resolver
{
    public const OG_WIDTH  = 1200;
    public const OG_HEIGHT = 630;
    private const OG_TYPES = ['image/jpeg' => true, 'image/png' => true];

    /** @var \WeakMap<Page, array<string, mixed>> */
    private \WeakMap $valuesMemo;

    /**
     * @param array<string, mixed> $o  plugin options (Plugin::configure())
     */
    public function __construct(
        private readonly array $o,
        private readonly ContentRepository $pages,
        private readonly Languages $languages,
        private readonly AccessPolicy $access,
        private readonly PluginFields $fields,
        private readonly MediaService $media,
        private readonly ?ThumbService $thumbs = null,
        private readonly ?PageFields $pageFields = null,
        private readonly ?CollectionRepository $collections = null,
    ) {
        $this->valuesMemo = new \WeakMap();
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return $this->o[$key] ?? $default;
    }

    /** Global switch: off on staging (`indexing: false` or env STATION0_NOINDEX). */
    public function indexingEnabled(): bool
    {
        return (bool) $this->o['indexing'];
    }

    /** Production origin for every absolute URL: `https://example.com` (no slash). */
    public function base(): string
    {
        return (string) $this->o['canonicalBase'];
    }

    /** Absolute URL of a local path. */
    public function absolute(string $path): string
    {
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        return $this->base() . '/' . ltrim($path, '/');
    }

    /** Content language of $page ('' on a single-language site). */
    public function lang(Page $page): string
    {
        return $page->lang !== '' ? $page->lang : $this->languages->default();
    }

    /** A per-language option: a string, or a map keyed by language code. */
    public function pick(mixed $value, string $lang): string
    {
        if (!is_array($value)) {
            return (string) ($value ?? '');
        }
        $default = $this->languages->default();
        return (string) ($value[$lang] ?? $value[$default] ?? reset($value) ?: '');
    }

    public function siteName(string $lang): string
    {
        return $this->pick($this->o['siteName'], $lang);
    }

    /** The plugin's page fields of $page (Seo_*), typed. */
    public function values(Page $page): array
    {
        return $this->valuesMemo[$page] ??= $this->fields->values('seo', $page);
    }

    // ── Indexability ─────────────────────────────────────────────────────

    /**
     * noindex / nofollow of a page: its own switches, plus those of an
     * ancestor that applies them to its subpages (`Seo_subtree`).
     *
     * @return array{noindex: bool, nofollow: bool, noarchive: bool, nosnippet: bool, noimageindex: bool}
     */
    public function robotsFlags(Page $page): array
    {
        $v     = $this->values($page);
        $flags = [];
        foreach (['noindex', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex'] as $k) {
            $flags[$k] = (bool) ($v[$k] ?? false);
        }
        for ($p = $page->parent; $p !== null; $p = $p->parent) {
            $pv = $this->values($p);
            if (!empty($pv['subtree'])) {
                $flags['noindex']  = $flags['noindex'] || !empty($pv['noindex']);
                $flags['nofollow'] = $flags['nofollow'] || !empty($pv['nofollow']);
            }
        }
        return $flags;
    }

    /**
     * May search engines index this page (in its language)? Live, translated,
     * public for anonymous visitors, not a noindex template, not switched off
     * on the page or a parent, and indexing on site-wide. $now judges the
     * publication state at another moment (IndexNow: just before an expiry).
     */
    public function indexable(Page $page, ?int $now = null): bool
    {
        return $this->indexingEnabled()
            && $page->isLive($now)
            && $page->translated
            && !$this->access->pageRequiresMember($page->urlPath)
            && !in_array($page->template, $this->o['noindexTemplates'], true)
            && ($this->o['unlistedIndex'] || $page->listing !== Visibility::UNLISTED)
            && !$this->robotsFlags($page)['noindex'];
    }

    /**
     * Can an anonymous visitor open $page (live, not members-only)? The test
     * for text taken from it into public files even when indexing is off.
     */
    public function isPublic(Page $page): bool
    {
        return $page->isLive() && !$this->access->pageRequiresMember($page->urlPath);
    }

    /**
     * Is $page listed in the site's discovery files — sitemap.xml, llms.txt,
     * llms-full.txt? Indexable, its own canonical, and not a template the
     * sitemap leaves out (`sitemapExclude`).
     */
    public function discoverable(Page $page): bool
    {
        return $this->indexable($page)
            && !in_array($page->template, $this->o['sitemapExclude'], true)
            && !$this->canonicalElsewhere($page);
    }

    /** The robots meta value for a page shown at its canonical URL. */
    public function robots(Page $page, bool $forceNoindex = false): string
    {
        $flags = $this->robotsFlags($page);
        $index = !$forceNoindex && $this->indexable($page);
        $out   = [$index ? 'index' : 'noindex', $flags['nofollow'] ? 'nofollow' : 'follow'];
        foreach (['noarchive', 'nosnippet', 'noimageindex'] as $k) {
            if ($flags[$k]) {
                $out[] = $k;
            }
        }
        if ($index && !$flags['nosnippet'] && $this->o['maxImagePreview'] !== '') {
            $out[] = 'max-image-preview:' . $this->o['maxImagePreview'];
        }
        return implode(', ', $out);
    }

    // ── URLs ─────────────────────────────────────────────────────────────

    /** Absolute public URL of $page in its language. */
    public function url(Page $page): string
    {
        $path = $page->publicPath !== '' ? $page->publicPath : $page->urlPath;
        return $this->absolute($this->languages->url($path, $this->lang($page)));
    }

    /**
     * The canonical URL: the page field override, else the page's own URL —
     * an untranslated page served with the default text points to the default
     * language's URL.
     */
    public function canonical(Page $page): string
    {
        $override = trim((string) ($this->values($page)['canonical'] ?? ''));
        if ($override !== '' && (str_starts_with($override, '/') || preg_match('#^https?://#i', $override))) {
            return $this->absolute($override);
        }
        if (!$page->translated && $this->languages->enabled()) {
            $default = $this->pages->in('')->find($page->urlPath);
            if ($default !== null) {
                return $this->url($default);
            }
        }
        return $this->url($page);
    }

    /**
     * Absolute URL of the Markdown version of $page in its language:
     * `/about.md`, `/en/about-us.md`; the home page is `/index.md`
     * (`/en/index.md`).
     */
    public function markdownUrl(Page $page): string
    {
        $path = $page->publicPath !== '' ? $page->publicPath : $page->urlPath;
        if ($path === '/') {
            return $this->absolute($this->languages->prefix($this->lang($page)) . '/index.md');
        }
        return $this->absolute($this->languages->url($path, $this->lang($page)) . '.md');
    }

    /** Is the canonical URL somewhere else (override)? Such pages stay out of the sitemap. */
    public function canonicalElsewhere(Page $page): bool
    {
        return $this->canonical($page) !== $this->url($page);
    }

    /**
     * Indexable translations of $page, itself included, in site language
     * order: [{code, hreflang, locale, url}]. Empty on a single-language site
     * or when fewer than two qualify.
     *
     * @return list<array{code: string, hreflang: string, locale: string, url: string}>
     */
    public function alternates(Page $page): array
    {
        if (!$this->o['hreflang']) {
            return [];
        }
        $out = [];
        foreach ($this->translations($page) as $code => $p) {
            $out[] = [
                'code'     => $code,
                'hreflang' => self::hreflang($code),
                'locale'   => self::ogLocale($this->languages->locale($code)),
                'url'      => $this->url($p),
            ];
        }
        return count($out) > 1 ? $out : [];
    }

    /**
     * Indexable translations of $page that are their own canonical, itself
     * included, in site language order. Empty on a single-language site.
     *
     * @return array<string, Page> language code ⇒ page
     */
    public function translations(Page $page): array
    {
        if (!$this->languages->enabled()) {
            return [];
        }
        $out = [];
        foreach ($this->languages->codes() as $code) {
            $p = $code === $this->lang($page) ? $page : $this->pages->in($code)->find($page->urlPath);
            if ($p !== null && $this->indexable($p) && !$this->canonicalElsewhere($p)) {
                $out[$code] = $p;
            }
        }
        return $out;
    }

    /** `x-default` target among the alternates (option `xDefault`, else the default language). */
    public function xDefault(array $alternates): ?string
    {
        $want = (string) ($this->o['xDefault'] ?? '') ?: $this->languages->default();
        foreach ($alternates as $a) {
            if ($a['code'] === $want) {
                return $a['url'];
            }
        }
        return null;
    }

    /** `pt-br` ⇒ `pt-BR` (BCP 47 for hreflang). */
    public static function hreflang(string $code): string
    {
        $parts = explode('-', strtolower($code), 2);
        return isset($parts[1]) ? $parts[0] . '-' . (strlen($parts[1]) === 2 ? strtoupper($parts[1]) : $parts[1]) : $parts[0];
    }

    /** `cs-CZ` / `cs_cz` ⇒ `cs_CZ`; a bare `cs` stays (Open Graph form). */
    public static function ogLocale(string $locale): string
    {
        $parts = preg_split('/[-_]/', trim($locale), 2) ?: [''];
        return strtolower($parts[0]) . (isset($parts[1]) && $parts[1] !== '' ? '_' . strtoupper($parts[1]) : '');
    }

    /** og:locale of a page: its language's `locale`, or option `locale` on a single-language site. */
    public function locale(Page $page): string
    {
        $locale = $this->languages->enabled()
            ? $this->languages->locale($this->lang($page))
            : (string) $this->o['locale'];
        return $locale === '' ? '' : self::ogLocale($locale);
    }

    // ── Text ─────────────────────────────────────────────────────────────

    /** The page's own title for search: `Metatitle`, else `Title`. */
    public function pageTitle(Page $page): string
    {
        return Text::plain($page->metatitle ?: $page->title);
    }

    /** `<title>`: the page title in the title pattern (option `title`, `titleHome`), unless the page turns it off. */
    public function title(Page $page): string
    {
        $title = $this->pageTitle($page);
        if (!empty($this->values($page)['title_raw'])) {
            return $title;
        }
        $lang    = $this->lang($page);
        $pattern = $page->urlPath === '/' && $this->o['titleHome'] !== null
            ? $this->pick($this->o['titleHome'], $lang)
            : $this->pick($this->o['title'], $lang);
        $out = strtr($pattern, ['{title}' => $title, '{site}' => $this->siteName($lang)]);
        $out = trim(preg_replace('/\s+/u', ' ', $out) ?? $out);
        return $out !== '' ? $out : $title;
    }

    /**
     * Meta description: the page field, else `Summary`, else the start of
     * the rendered text ($html), else the site default.
     */
    public function description(Page $page, ?string $html = null): string
    {
        $max = (int) $this->o['descriptionLength'];
        foreach ([$this->values($page)['description'] ?? '', $page->extra['summary'] ?? ''] as $candidate) {
            if (is_string($candidate) && ($text = Text::plain($candidate, $max)) !== '') {
                return $text;
            }
        }
        if ($html !== null && ($text = Text::plain(self::withoutHeadings($html), $max)) !== '') {
            return $text;
        }
        return Text::plain($this->pick($this->o['description'], $this->lang($page)), $max);
    }

    /** Was a description written for this page (field or Summary)? */
    public function hasOwnDescription(Page $page): bool
    {
        return Text::plain((string) ($this->values($page)['description'] ?? '')) !== ''
            || Text::plain(is_string($page->extra['summary'] ?? null) ? $page->extra['summary'] : '') !== '';
    }

    public function shareTitle(Page $page): string
    {
        $own = Text::plain((string) ($this->values($page)['og_title'] ?? ''));
        return $own !== '' ? $own : $this->pageTitle($page);
    }

    public function shareDescription(Page $page, ?string $html = null): string
    {
        $own = Text::plain((string) ($this->values($page)['og_description'] ?? ''), (int) $this->o['descriptionLength']);
        return $own !== '' ? $own : $this->description($page, $html);
    }

    // ── Share image ──────────────────────────────────────────────────────

    /**
     * Share image: the page field, else the first image in the rendered text,
     * else the site default (option `image`). Page-local images are cropped
     * to 1200×630 (option `imageCrop`; else at most 1200 wide) in their own
     * format — only JPEG and PNG qualify, social parsers often reject WebP.
     * Members-only media are never used.
     *
     * `source` is the candidate it came from (`/media/…`, a site path or URL).
     *
     * @return array{url: string, width: ?int, height: ?int, type: ?string, alt: string, source: string}|null
     */
    public function image(Page $page, ?string $html = null): ?array
    {
        $v   = $this->fields->resolved('seo', $page);
        $alt = Text::plain((string) ($v['image_alt'] ?? '')) ?: $this->shareTitle($page);

        $candidates = [(string) ($v['image'] ?? '')];
        if ($html !== null && preg_match_all('/<img\b[^>]*\bsrc="([^"]+)"/i', $html, $m)) {
            foreach ($m[1] as $src) {
                $candidates[] = self::mediaFromThumb(html_entity_decode($src, ENT_QUOTES));
            }
        }
        $candidates[] = $this->pick($this->o['image'], $this->lang($page));

        foreach ($candidates as $src) {
            if (($image = $this->imageOf($src)) !== null) {
                return $image + ['alt' => $alt, 'source' => trim($src)];
            }
        }
        return null;
    }

    /**
     * One image source as a share image (`/media/…` cropped like image(),
     * a site path or an absolute URL); null when it does not qualify.
     *
     * @return array{url: string, width: ?int, height: ?int, type: ?string}|null
     */
    public function imageOf(string $src): ?array
    {
        $src = trim($src);
        if ($src === '') {
            return null;
        }
        return str_starts_with($src, '/media/') ? $this->mediaImage($src) : $this->staticImage($src);
    }

    /** `/thumb/1200x0/{sig}/blog/a.jpg(.webp)` ⇒ `/media/blog/a.jpg`. */
    private static function mediaFromThumb(string $src): string
    {
        if (preg_match('#^/thumb/(\d+x\d+(?:-c)?(-webp)?)/[a-f0-9]{12}/(.+)$#', $src, $m)) {
            $rel = $m[2] !== '' ? preg_replace('/\.webp$/', '', $m[3]) : $m[3];
            return '/media/' . $rel;
        }
        return $src;
    }

    /** @return array{url: string, width: ?int, height: ?int, type: ?string}|null */
    private function mediaImage(string $src): ?array
    {
        $rel = substr(strtok($src, '?#') ?: $src, strlen('/media/'));
        if ($this->access->mediaRequiresMember($rel)) {
            return null;
        }
        $asset = $this->media->resolveAsset($rel);
        if ($asset === null || !isset(self::OG_TYPES[$asset['mime']])) {
            return null;
        }
        $size = @getimagesize($asset['path']);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return null;
        }
        $crop = (bool) $this->o['imageCrop'];
        $w    = self::OG_WIDTH;
        $h    = $crop ? self::OG_HEIGHT : 0;
        $url  = $this->thumbs?->url($src, $w, $h, $crop ? 'cover' : 'contain', 'original') ?? $src;
        $plan = ThumbService::plan($size[0], $size[1], $w, $h, $crop);
        $dims = $url === $src ? [$size[0], $size[1]] : [$plan['dw'], $plan['dh']];
        return ['url' => $this->absolute($url), 'width' => $dims[0], 'height' => $dims[1], 'type' => $asset['mime']];
    }

    /** A site image outside /media (`/assets/og.jpg`) or an absolute URL. */
    private function staticImage(string $src): ?array
    {
        $ext  = strtolower(pathinfo((string) parse_url($src, PHP_URL_PATH), PATHINFO_EXTENSION));
        $type = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'][$ext] ?? null;
        if ($type === null) {
            return null;
        }
        $width = $height = null;
        $public = (string) ($this->o['publicDir'] ?? '');
        if ($public !== '' && str_starts_with($src, '/') && !str_contains($src, '..')
            && ($size = @getimagesize($public . $src)) !== false) {
            [$width, $height] = [$size[0], $size[1]];
        }
        return ['url' => $this->absolute($src), 'width' => $width, 'height' => $height, 'type' => $type];
    }

    private static function withoutHeadings(string $html): string
    {
        return preg_replace('#<(h[1-6]|figcaption|nav|form|button)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
    }

    // ── Structured data ──────────────────────────────────────────────────

    /** schema.org types that describe the page itself (they replace `WebPage`). */
    public const WEBPAGE_TYPES = [
        'WebPage', 'AboutPage', 'ContactPage', 'CollectionPage', 'FAQPage', 'ItemPage',
        'ProfilePage', 'QAPage', 'SearchResultsPage', 'CheckoutPage', 'MedicalWebPage', 'RealEstateListing',
    ];

    /** schema.org types that get headline, dates, author and publisher. */
    public const ARTICLE_TYPES = [
        'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'Report', 'ScholarlyArticle',
        'SocialMediaPosting', 'LiveBlogPosting', 'AnalysisNewsArticle', 'OpinionNewsArticle',
        'ReportageNewsArticle', 'ReviewNewsArticle', 'BackgroundNewsArticle', 'AdvertiserContentArticle',
        'SatiricalArticle',
    ];

    /** Does this page get a JSON-LD graph? Indexable, and its own canonical. */
    public function hasStructuredData(Page $page): bool
    {
        return (bool) $this->o['jsonld'] && $this->indexable($page) && !$this->canonicalElsewhere($page);
    }

    /** BCP 47 language of a page: its language, else option `locale` on a single-language site ('' unknown). */
    public function inLanguage(Page $page): string
    {
        if ($this->languages->enabled()) {
            return self::hreflang($this->lang($page));
        }
        $locale = (string) $this->o['locale'];
        return $locale === '' ? '' : self::hreflang(str_replace('_', '-', $locale));
    }

    /** @return list<string> BCP 47 codes of every site language ([] on a single-language site). */
    public function siteLanguages(): array
    {
        return array_map(self::hreflang(...), $this->languages->codes());
    }

    /**
     * The schema.org mapping of a page's template (option `schema`):
     * `type` plus optional `image` / `author` field names and a `map` of
     * dotted properties ⇒ sources. Templates without an entry: Article for
     * `articleTemplates`, CollectionPage for streams, else WebPage.
     *
     * @return array{type: string, image: ?string, author: string|false|null, map: array<string, mixed>}
     */
    public function schemaOf(Page $page): array
    {
        $spec = $this->o['schema'][$page->template] ?? null;
        if ($spec === null) {
            $type = match (true) {
                in_array($page->template, $this->o['articleTemplates'], true) => 'Article',
                $page->allowedChildTemplates !== []                          => 'CollectionPage',
                default                                                      => 'WebPage',
            };
            $spec = ['type' => $type];
        }
        return $spec + ['image' => null, 'author' => null, 'map' => []];
    }

    /**
     * Breadcrumb trail to $page: the home page, then every indexable ancestor,
     * then the page itself, each with its own search title (no site pattern).
     * Empty on the home page and when nothing but the page itself is left.
     *
     * @return list<array{name: string, url: string}>
     */
    public function breadcrumbs(Page $page): array
    {
        if ($page->urlPath === '/') {
            return [];
        }
        $chain = [];
        for ($p = $page->parent; $p !== null; $p = $p->parent) {
            array_unshift($chain, $p);
        }
        if (($chain[0]->urlPath ?? null) !== '/') {
            $home = $this->pages->in($this->languages->enabled() ? $this->lang($page) : '')->find('/');
            if ($home !== null) {
                array_unshift($chain, $home);
            }
        }
        $out = [];
        foreach ($chain as $p) {
            if ($this->indexable($p) && !$this->canonicalElsewhere($p)) {
                $out[] = ['name' => $this->pageTitle($p), 'url' => $this->url($p)];
            }
        }
        if ($out === []) {
            return [];
        }
        $out[] = ['name' => $this->pageTitle($page), 'url' => $this->canonical($page)];
        return $out;
    }

    /** Publication date (ISO 8601): `PublishedAt`, else `PublishAt`. */
    public function published(Page $page): ?string
    {
        return Head::iso($page->publishedAt) ?? Head::iso($page->publishAt);
    }

    /** Last change (ISO 8601): `Updated`, else the content file's mtime — never "now". */
    public function modified(Page $page): ?string
    {
        return Sitemap::lastmod($page);
    }

    /** The own description of a page (field or Summary), '' when it has none. */
    public function ownDescription(Page $page): string
    {
        return $this->hasOwnDescription($page) ? $this->description($page) : '';
    }

    /**
     * Template page fields of $page, typed, with image / file references
     * resolved to /media URLs ([] without page fields).
     *
     * @return array<string, mixed>
     */
    public function templateFields(Page $page): array
    {
        return $this->pageFields?->resolved($page) ?? [];
    }

    /**
     * The author of a page as a schema.org node. The mapping's `author` field
     * (a select with `options_from: collection:…` or `collections…` ⇒ the
     * collection item; any other value ⇒ a name), else `Author:` front
     * matter. `author: false` in the mapping turns it off.
     *
     * @param string|false|null $field mapping key `author`
     * @return array<string, mixed>|null
     */
    public function author(Page $page, string|false|null $field = null): ?array
    {
        if ($field === false) {
            return null;
        }
        if ($field !== null && $field !== '' && $this->pageFields !== null) {
            foreach ($this->pageFields->definitions($page->template) as $def) {
                if (strcasecmp((string) $def['name'], $field) !== 0) {
                    continue;
                }
                $value = trim((string) ($this->pageFields->values($page, [$def])[$def['name']] ?? ''));
                if ($value === '') {
                    return null;
                }
                $from = (string) ($def['options_from'] ?? '');
                if (preg_match('/^collection:\s*([A-Za-z0-9_-]+)/', $from, $m)) {
                    return $this->authorItem($m[1], $value);
                }
                if (str_starts_with($from, 'collections') && str_contains($value, '/')) {
                    [$name, $slug] = explode('/', $value, 2);
                    return $this->authorItem($name, $slug);
                }
                return ['@type' => 'Person', 'name' => Text::plain($value)];
            }
        }
        $name = Text::plain((string) $page->author);
        return $name === '' ? null : ['@type' => 'Person', 'name' => $name];
    }

    /** A live collection item as a Person: title, `url`, `same_as`, `job_title`, `description`, `image`. */
    private function authorItem(string $collection, string $slug): ?array
    {
        $item = $this->collections?->find($collection, $slug);
        if (!$item instanceof CollectionItem || !$item->isLive()) {
            return null;
        }
        $x     = $item->extra;
        $get   = static fn (string ...$keys): mixed => array_reduce($keys, static fn ($c, $k) => $c ?? ($x[$k] ?? null));
        $image = trim((string) $get('image', 'photo'));
        if ($image !== '' && !str_contains($image, '/')) {
            $image = $this->media->urlForCollection($collection, $slug, $image);
        }
        $sameAs = $get('same_as', 'sameas');
        if (is_string($sameAs)) {
            $sameAs = preg_split('/[\s,]+/', $sameAs, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        return [
            '@type'       => 'Person',
            '@id'         => $this->base() . '/#person-' . $collection . '-' . $slug,
            'name'        => Text::plain($item->title),
            'url'         => is_string($u = $get('url')) && $u !== '' ? $this->absolute($u) : null,
            'jobTitle'    => is_string($j = $get('job_title', 'jobtitle')) ? Text::plain($j) : null,
            'description' => is_string($d = $get('description')) ? Text::plain($d) : null,
            'image'       => $image !== '' ? $this->absolute($image) : null,
            'sameAs'      => is_array($sameAs) ? array_values(array_filter(array_map('strval', $sameAs))) : null,
        ];
    }

    /**
     * Questions and answers from the page's FAQ blocks (option `faq`: block
     * type and field names), answers as plain text.
     *
     * @return list<array{question: string, answer: string}>
     */
    public function faq(Page $page): array
    {
        $f = $this->o['faq'];
        if ($f === false || !str_contains($page->body, (string) $f['block'])) {
            return [];
        }
        try {
            $blocks = Yaml::parse(trim($page->body));
        } catch (ParseException) {
            return [];
        }
        if (!is_array($blocks) || !array_is_list($blocks)) {
            return [];
        }
        $out = [];
        // FAQ blocks in Layout columns count too (0.60).
        foreach (BodyBlocks::flatten($blocks) as $block) {
            if (!is_array($block) || ($block['type'] ?? null) !== $f['block'] || !is_array($block[$f['items']] ?? null)) {
                continue;
            }
            foreach ($block[$f['items']] as $item) {
                $q = Text::plain(is_array($item) ? (string) ($item[$f['question']] ?? '') : '');
                $a = Text::fromMarkdown(is_array($item) ? (string) ($item[$f['answer']] ?? '') : '');
                if ($q !== '' && $a !== '') {
                    $out[] = ['question' => $q, 'answer' => $a];
                }
            }
        }
        return $out;
    }

    /**
     * Nodes of the page's `Seo_jsonld` field: an object, a list of objects
     * or `{"@graph": […]}`; null when empty or invalid (see jsonLdError()).
     *
     * @return list<array<string, mixed>>|null
     */
    public function customJsonLd(Page $page): ?array
    {
        return Schema::parseCustom((string) ($this->values($page)['jsonld'] ?? ''))['nodes'];
    }

    /** Why the page's `Seo_jsonld` is ignored, null when it is fine or empty. */
    public function jsonLdError(Page $page): ?string
    {
        return Schema::parseCustom((string) ($this->values($page)['jsonld'] ?? ''))['error'];
    }

    /**
     * An image at its own size (logos): `/media/…`, a site path or an
     * absolute URL. Members-only media are skipped.
     *
     * @return array{url: string, width: ?int, height: ?int}|null
     */
    public function asset(string $src): ?array
    {
        $src = trim($src);
        if ($src === '') {
            return null;
        }
        if (str_starts_with($src, '/media/')) {
            $rel = substr(strtok($src, '?#') ?: $src, strlen('/media/'));
            if ($this->access->mediaRequiresMember($rel) || ($asset = $this->media->resolveAsset($rel)) === null) {
                return null;
            }
            $size = @getimagesize($asset['path']);
            return ['url' => $this->absolute($src), 'width' => $size[0] ?? null, 'height' => $size[1] ?? null];
        }
        $width = $height = null;
        $public = (string) ($this->o['publicDir'] ?? '');
        if ($public !== '' && str_starts_with($src, '/') && !str_contains($src, '..')
            && is_file($public . $src) && ($size = @getimagesize($public . $src)) !== false) {
            [$width, $height] = [$size[0], $size[1]];
        }
        return ['url' => $this->absolute($src), 'width' => $width, 'height' => $height];
    }
}
