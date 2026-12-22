<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Psr\Http\Message\ServerRequestInterface;
use Station0\Service\Page;
use Station0\Support\Text;

/**
 * The plugin's `head_tags()` contribution: title, description, robots,
 * canonical, hreflang, Open Graph, Twitter / X card, verification and TDM
 * tags, `rel="me"` links and the JSON-LD graph (Schema), all from the
 * Resolver.
 */
final class Head
{
    /** Verification option keys ⇒ meta names. */
    public const VERIFICATION = [
        'google'    => 'google-site-verification',
        'bing'      => 'msvalidate.01',
        'seznam'    => 'seznam-wmt',
        'yandex'    => 'yandex-verification',
        'facebook'  => 'facebook-domain-verification',
        'pinterest' => 'p:domain_verify',
    ];

    public function __construct(
        private readonly Resolver $seo,
        private readonly ?Schema $schema = null,
    ) {}

    /** @param array<string, mixed> $c head_tags() context (Registrar::head()) */
    public function render(array $c): string
    {
        $page = $c['page'] ?? null;
        if (!$page instanceof Page || ($c['status'] ?? 200) !== 200) {
            // Error pages: never indexed; the template keeps its own <title>.
            return '<meta name="robots" content="noindex">';
        }
        $html    = is_string($c['vars']['content'] ?? null) ? $c['vars']['content'] : null;
        $preview = (bool) ($c['preview'] ?? false);
        $variant = $this->isVariant($c['request'] ?? null);
        $lang    = $this->seo->lang($page);
        $out     = [];

        if ($this->seo->option('titleTag')) {
            $out[] = '<title>' . Text::attr($this->seo->title($page)) . '</title>';
        }
        $description = $this->seo->description($page, $html);
        if ($description !== '') {
            $out[] = $this->meta('name', 'description', $description);
        }
        $out[] = $this->meta('name', 'robots', $preview
            ? 'noindex, nofollow'
            : $this->seo->robots($page, $variant));

        $canonical = $this->seo->canonical($page);
        if (!$preview) {
            $out[] = '<link rel="canonical" href="' . Text::attr($this->canonicalFor($canonical, $c['request'] ?? null, $variant)) . '">';
        }

        // Alternates only on the canonical request of an indexable page.
        $alternates = !$preview && !$variant && $this->seo->indexable($page) && !$this->seo->canonicalElsewhere($page)
            ? $this->seo->alternates($page)
            : [];
        foreach ($alternates as $a) {
            $out[] = '<link rel="alternate" hreflang="' . Text::attr($a['hreflang']) . '" href="' . Text::attr($a['url']) . '">';
        }
        if ($alternates !== [] && ($xDefault = $this->seo->xDefault($alternates)) !== null) {
            $out[] = '<link rel="alternate" hreflang="x-default" href="' . Text::attr($xDefault) . '">';
        }
        // The page as Markdown (/about.md) — same conditions as the alternates.
        if ($this->seo->option('markdown') && !$preview && !$variant && $this->seo->indexable($page) && !$this->seo->canonicalElsewhere($page)) {
            $out[] = '<link rel="alternate" type="text/markdown" href="' . Text::attr($this->seo->markdownUrl($page)) . '">';
        }

        // ── Open Graph ────────────────────────────────────────────────────
        $article = in_array($page->template, $this->seo->option('articleTemplates'), true);
        $title   = $this->seo->shareTitle($page);
        $shareDescription = $this->seo->shareDescription($page, $html);
        $out[] = $this->meta('property', 'og:type', $article ? 'article' : 'website');
        if (($site = $this->seo->siteName($lang)) !== '') {
            $out[] = $this->meta('property', 'og:site_name', $site);
        }
        $out[] = $this->meta('property', 'og:title', $title);
        if ($shareDescription !== '') {
            $out[] = $this->meta('property', 'og:description', $shareDescription);
        }
        $out[] = $this->meta('property', 'og:url', $canonical);
        if (($locale = $this->seo->locale($page)) !== '') {
            $out[] = $this->meta('property', 'og:locale', $locale);
            foreach ($alternates as $a) {
                if ($a['code'] !== $lang && $a['locale'] !== '') {
                    $out[] = $this->meta('property', 'og:locale:alternate', $a['locale']);
                }
            }
        }
        $image = $this->seo->image($page, $html);
        if ($image !== null) {
            $out[] = $this->meta('property', 'og:image', $image['url']);
            if ($image['type'] !== null) {
                $out[] = $this->meta('property', 'og:image:type', $image['type']);
            }
            if ($image['width'] !== null) {
                $out[] = $this->meta('property', 'og:image:width', (string) $image['width']);
                $out[] = $this->meta('property', 'og:image:height', (string) $image['height']);
            }
            $out[] = $this->meta('property', 'og:image:alt', $image['alt']);
        }
        if ($article) {
            foreach (['article:published_time' => $page->publishedAt, 'article:modified_time' => $page->updated] as $prop => $date) {
                if (($iso = self::iso($date)) !== null) {
                    $out[] = $this->meta('property', $prop, $iso);
                }
            }
        }

        // ── Twitter / X ───────────────────────────────────────────────────
        $out[] = $this->meta('name', 'twitter:card', $image !== null ? 'summary_large_image' : 'summary');
        if (($handle = (string) $this->seo->option('twitter')) !== '') {
            $out[] = $this->meta('name', 'twitter:site', $handle);
        }
        $out[] = $this->meta('name', 'twitter:title', $title);
        if ($shareDescription !== '') {
            $out[] = $this->meta('name', 'twitter:description', $shareDescription);
        }
        if ($image !== null) {
            $out[] = $this->meta('name', 'twitter:image', $image['url']);
            $out[] = $this->meta('name', 'twitter:image:alt', $image['alt']);
        }

        // ── Site-wide: verification (home page), TDM opt-out ──────────────
        if ($page->urlPath === '/') {
            foreach ($this->seo->option('verification') as $name => $code) {
                $out[] = $this->meta('name', $name, $code);
            }
        }
        if (!$this->seo->option('ai')['training']) {
            $out[] = $this->meta('name', 'tdm-reservation', '1');
        }
        if (!$preview) {
            foreach ($this->seo->option('social', []) as $url) {
                $out[] = '<link rel="me" href="' . Text::attr($url) . '">';
            }
        }

        // ── Structured data: canonical requests of indexable pages only ───
        if (!$preview && !$variant && $this->schema !== null && ($script = $this->schema->script($page, $c, $html)) !== '') {
            $out[] = $script;
        }

        return implode("\n", $out);
    }

    /**
     * A query string other than pagination (`utm_*`, filters, sort …) makes
     * the request a variant of the page: canonical → the page URL, noindex,
     * no alternates. Pagination keeps a self-referencing canonical.
     */
    private function isVariant(?ServerRequestInterface $request): bool
    {
        if ($request === null) {
            return false;
        }
        $keep = $this->seo->option('paginationParams');
        foreach (array_keys($request->getQueryParams()) as $key) {
            if (!in_array((string) $key, $keep, true)) {
                return true;
            }
        }
        return false;
    }

    /** Canonical with the pagination parameters of a paginated request (not page 1). */
    private function canonicalFor(string $canonical, ?ServerRequestInterface $request, bool $variant): string
    {
        if ($request === null || $variant) {
            return $canonical;
        }
        $query = [];
        foreach ($request->getQueryParams() as $key => $value) {
            if (is_scalar($value) && (string) $value !== '' && (string) $value !== '1') {
                $query[$key] = (string) $value;
            }
        }
        return $query === [] || str_contains($canonical, '?') ? $canonical : $canonical . '?' . http_build_query($query);
    }

    private function meta(string $attr, string $name, string $content): string
    {
        return '<meta ' . $attr . '="' . Text::attr($name) . '" content="' . Text::attr($content) . '">';
    }

    /** A stored date (`2026-11-30`, `2026-11-30 10:00:00`) as ISO 8601. */
    public static function iso(?string $date): ?string
    {
        if ($date === null || trim($date) === '' || ($ts = strtotime($date)) === false) {
            return null;
        }
        return date('c', $ts);
    }
}
