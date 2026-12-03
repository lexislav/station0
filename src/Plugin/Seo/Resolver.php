<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Station0\Plugin\PluginFields;
use Station0\Service\AccessPolicy;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\MediaService;
use Station0\Service\Page;
use Station0\Service\ThumbService;
use Station0\Support\Visibility;

/**
 * Everything the SEO plugin says about a page, in one place: whether it is
 * indexable, its title, description, share image, canonical URL, robots
 * flags and language alternates. The head tags, the sitemap and robots.txt
 * all ask this class, so they never disagree.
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
     * on the page or a parent, and indexing on site-wide.
     */
    public function indexable(Page $page): bool
    {
        return $this->indexingEnabled()
            && $page->isLive()
            && $page->translated
            && !$this->access->pageRequiresMember($page->urlPath)
            && !in_array($page->template, $this->o['noindexTemplates'], true)
            && ($this->o['unlistedIndex'] || $page->listing !== Visibility::UNLISTED)
            && !$this->robotsFlags($page)['noindex'];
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
        if (!$this->languages->enabled() || !$this->o['hreflang']) {
            return [];
        }
        $out = [];
        foreach ($this->languages->codes() as $code) {
            $p = $code === $this->lang($page) ? $page : $this->pages->in($code)->find($page->urlPath);
            if ($p === null || !$this->indexable($p) || $this->canonicalElsewhere($p)) {
                continue;
            }
            $out[] = [
                'code'     => $code,
                'hreflang' => self::hreflang($code),
                'locale'   => self::ogLocale($this->languages->locale($code)),
                'url'      => $this->url($p),
            ];
        }
        return count($out) > 1 ? $out : [];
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
     * @return array{url: string, width: ?int, height: ?int, type: ?string, alt: string}|null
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
            $src = trim($src);
            if ($src === '') {
                continue;
            }
            $image = str_starts_with($src, '/media/') ? $this->mediaImage($src) : $this->staticImage($src);
            if ($image !== null) {
                return $image + ['alt' => $alt];
            }
        }
        return null;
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
}
