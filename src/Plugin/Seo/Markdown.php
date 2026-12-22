<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;
use Station0\Middleware\LanguageMiddleware;
use Station0\Service\AccessPolicy;
use Station0\Service\BlockRegistry;
use Station0\Service\ContentRepository;
use Station0\Service\FileCache;
use Station0\Service\Languages;
use Station0\Service\MediaService;
use Station0\Service\Page;
use Station0\Service\PageRenderer;
use Station0\Support\BodyBlocks;
use Station0\Support\FieldSchema;
use Station0\Support\Text;

/**
 * The Markdown version of a page — `/about.md` and `Accept: text/markdown`,
 * and each page of `/llms-full.txt`. A header (title, own description, URL,
 * dates), then the body: text blocks as stored Markdown, other blocks
 * through their `markdown.twig` (beside `template.twig`) or as their
 * rendered HTML converted to Markdown; an optional `<template>.markdown.twig`
 * beside the page template lays out page fields and the body. Every link and image is absolute on
 * `canonicalBase`. Whether a page may be shown is the Resolver's and the
 * page rules' answer (live, access), never decided here.
 */
final class Markdown
{
    public const TYPE = 'text/markdown; charset=utf-8';

    /** @var (\Closure(): bool)|null */
    private ?\Closure $signedIn;

    /**
     * @param ?\Closure(): bool $signedIn  is the visitor signed in (members-only pages)
     * @param ?\Closure(): void $beforeServe  e.g. VisibilityHorizon::check()
     */
    public function __construct(
        private readonly Resolver $seo,
        private readonly ContentRepository $pages,
        private readonly Languages $languages,
        private readonly PageRenderer $renderer,
        private readonly BlockRegistry $blocks,
        private readonly MediaService $media,
        private readonly AccessPolicy $access,
        private readonly ?Twig $twig = null,
        private readonly ?FileCache $cache = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly string $adminPath = '/admin',
        ?\Closure $signedIn = null,
        private readonly ?\Closure $beforeServe = null,
    ) {
        $this->signedIn = $signedIn;
    }

    // ── HTTP ─────────────────────────────────────────────────────────────

    /**
     * Answer a request for the Markdown version of the page at $path (as
     * requested, without the language prefix and the `.md`; `/index` is the
     * home page). Same rules as the HTML page: 404 / 410 for missing and
     * non-live pages, the members gate, the canonical slug of a translation.
     *
     * With $negotiated (an `Accept: text/markdown` request for the page URL
     * itself) every case but a servable page returns null, so the HTML
     * route answers as usual (404 page, redirects, sign-in).
     */
    public function serve(ServerRequestInterface $request, ResponseInterface $response, string $path, bool $negotiated = false): ?ResponseInterface
    {
        $path = '/' . trim($path, '/');
        if ($path === '/index') {
            $path = '/';
        }
        $admin = rtrim($this->adminPath, '/');
        if ($admin !== '' && ($path === $admin || str_starts_with($path, $admin . '/'))) {
            return $negotiated ? null : $this->plain($response, 404, 'Not found');
        }
        $this->beforeServe?->__invoke();

        $lang   = $this->languages->current();
        $folder = $path;
        if (!$negotiated && $lang !== '' && !$this->languages->isDefault($lang)) {
            // Translated slugs (`/en/about-us.md` ⇒ folder `/o-nas`); the
            // language middleware does not know `.md` paths.
            $folder = $this->pages->in($lang, true)->resolvePublicPath($path) ?? $path;
        }
        $page = $this->pages->find($folder);
        if ($page === null) {
            return $negotiated ? null : $this->plain($response, 404, 'Not found');
        }
        if (!$page->isLive()) {
            return $negotiated ? null : $this->plain($response, $page->httpStatus(), $page->httpStatus() === 410 ? 'Gone' : 'Not found');
        }
        $gated = $this->access->pageRequiresMember($page->urlPath);
        if ($gated && !$this->isSignedIn()) {
            if ($negotiated) {
                return null;
            }
            return $response->withStatus(302)
                ->withHeader('Location', LanguageMiddleware::localize($request, $this->access->redirect()))
                ->withHeader('Cache-Control', 'no-store');
        }
        // A translation asked by its folder slug: 301 to its own `.md` URL.
        $prefix = $this->languages->prefix($lang);
        if (!$negotiated && $prefix !== '' && $page->publicPath !== '' && $page->publicPath !== $path && $page->urlPath !== '/') {
            return $response->withStatus(301)->withHeader('Location', $prefix . $page->publicPath . '.md');
        }

        try {
            $body = $this->cached($page, $gated);
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('seo: Markdown of %s failed: %s', $page->urlPath, $e->getMessage()), ['exception' => $e]);
            return $this->plain($response, 500, 'The Markdown version of this page is not available.');
        }

        $response->getBody()->write($body);
        $response = $response
            ->withHeader('Content-Type', self::TYPE)
            ->withHeader('Link', '<' . $this->seo->canonical($page) . '>; rel="canonical"')
            ->withHeader('Cache-Control', $gated ? 'private, no-store' : 'public, max-age=3600');
        if (!$this->seo->indexable($page)) {
            $response = $response->withHeader('X-Robots-Tag', 'noindex');
        }
        return $negotiated ? $response->withHeader('Vary', 'Accept') : $response;
    }

    /**
     * Does the `Accept` header prefer Markdown? `text/markdown` with a
     * quality above zero and at least that of `text/html`.
     */
    public static function prefersMarkdown(string $accept): bool
    {
        $md = $html = 0.0;
        foreach (explode(',', $accept) as $part) {
            $bits = array_map('trim', explode(';', $part));
            $type = strtolower(array_shift($bits));
            $q    = 1.0;
            foreach ($bits as $bit) {
                if (preg_match('/^q=([0-9.]+)$/i', $bit, $m)) {
                    $q = (float) $m[1];
                }
            }
            if ($type === 'text/markdown' || $type === 'text/x-markdown') {
                $md = max($md, $q);
            } elseif ($type === 'text/html' || $type === 'application/xhtml+xml') {
                $html = max($html, $q);
            }
        }
        return $md > 0 && $md >= $html;
    }

    private function isSignedIn(): bool
    {
        return $this->signedIn !== null && ($this->signedIn)();
    }

    /** Cached per page, language and visitor kind (blocks may list members-only pages). */
    private function cached(Page $page, bool $gated): string
    {
        $key = 'seo:md:' . $this->seo->base() . ':' . $page->lang . ':' . $page->urlPath
            . ':' . ($this->isSignedIn() ? 'signed-in' : 'anonymous') . $this->renderSignature($page->template);
        if (($hit = $this->cache?->get($key)) !== null) {
            return $hit;
        }
        $md = $this->page($page);
        if (!$gated) {
            $this->cache?->set($key, $md);
        }
        return $md;
    }

    /** Part of cache keys of converted pages: a block schema edit is seen without a cache:clear. */
    public function renderSignature(string $template = ''): string
    {
        return $this->renderer->signature($template);
    }

    private function plain(ResponseInterface $response, int $status, string $text): ResponseInterface
    {
        $response->getBody()->write($text . "\n");
        return $response->withStatus($status)->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    // ── Page → Markdown ──────────────────────────────────────────────────

    /**
     * The whole Markdown version of $page. Throws when a block's
     * `markdown.twig` or template fails (callers log and skip the page).
     *
     * @param int $level heading level of the page title (2 inside a larger file)
     */
    public function page(Page $page, int $level = 1): string
    {
        $out = [str_repeat('#', $level) . ' ' . Text::plain($page->title)];
        if (($description = $this->seo->ownDescription($page)) !== '') {
            $out[] = '> ' . $description;
        }
        $meta = ['- URL: ' . $this->seo->canonical($page)];
        if (($published = $this->seo->published($page)) !== null) {
            $meta[] = '- Published: ' . substr($published, 0, 10);
        }
        if (($modified = $this->seo->modified($page)) !== null) {
            $meta[] = '- Updated: ' . substr($modified, 0, 10);
        }
        if ($this->languages->enabled()) {
            $meta[] = '- Language: ' . Resolver::hreflang($this->seo->lang($page));
        }
        $out[] = implode("\n", $meta);
        $body = $this->body($page);
        // `<template>.markdown.twig` beside the page template: page fields
        // (`fields`), the body (`content`, Markdown) in its own layout.
        $template = ($page->template ?: 'page') . '.markdown.twig';
        if ($this->twig !== null && $this->twig->getLoader()->exists($template)) {
            $md = $this->twig->fetch($template, [
                'page'    => $page,
                'fields'  => $this->seo->templateFields($page),
                'content' => $body,
            ]);
            $body = self::tidy($this->absolutize(html_entity_decode($md, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $page));
        }
        if ($body !== '') {
            $out[] = self::demote($body, $level + 1);
        }
        return self::tidy(implode("\n\n", $out)) . "\n";
    }

    /**
     * The body of $page as Markdown, block by block; a Layout block (0.60)
     * as its blocks in column order (reading order = phone order), without
     * those the site does not show in columns.
     */
    public function body(Page $page): string
    {
        $parts = [];
        $blocks = BodyBlocks::flatten($this->renderer->parseBlocks($page->body), $this->renderer->columnsOf($page->template));
        foreach ($blocks as $block) {
            $md = $this->block($block, $page);
            if (trim($md) !== '') {
                $parts[] = trim($md);
            }
        }
        return self::tidy(implode("\n\n", $parts));
    }

    /** @param array<string, mixed> $block */
    private function block(array $block, Page $page): string
    {
        $type = (string) ($block['type'] ?? 'text');
        if ($type === 'text') {
            return $this->absolutize((string) ($block['body'] ?? ''), $page);
        }
        if (!$this->blocks->exists($type)) {
            return '';
        }
        $schema = $this->blocks->schema($type);
        if ($this->blocks->unreadable($type) !== null) {
            throw new \RuntimeException("block '{$type}' failed to render");   // as in BlockRegistry::render()
        }
        if ($schema !== null) {
            // `markdown` fields as RichText (`block.x.markdown` = the source in markdown.twig).
            $block = $this->renderer->resolveFields($block, FieldSchema::normalize($schema['fields'] ?? []), $page->urlPath);
        }
        $template = 'blocks/' . $type . '/markdown.twig';
        if ($this->twig !== null && $this->twig->getLoader()->exists($template)) {
            // Autoescaping is for HTML: entities are decoded, Markdown stays as written.
            $md = $this->twig->fetch($template, ['block' => $block, 'page_path' => $page->urlPath, 'page' => $page]);
            return $this->absolutize(html_entity_decode($md, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $page);
        }
        $html = $this->blocks->render($type, $block, $page->urlPath);
        if (str_contains($html, '<!-- block:' . htmlspecialchars($type) . ' render error')) {
            throw new \RuntimeException("block '{$type}' failed to render");
        }
        return HtmlToMarkdown::convert($html, fn (string $url): string => $this->link($url, $page));
    }

    // ── Links ────────────────────────────────────────────────────────────

    /**
     * Every link target in Markdown $md made absolute: inline links and
     * images, reference definitions, `href` / `src` of inline HTML. Code
     * (fenced blocks) is left alone.
     */
    public function absolutize(string $md, Page $page): string
    {
        $link = fn (string $url): string => $this->link($url, $page);
        return self::outsideCode($md, static function (string $text) use ($link): string {
            $text = (string) preg_replace_callback(
                '/(!?\[(?:[^\[\]]|\[[^\]]*\])*\])\(\s*(<[^>]*>|[^)\s]+)((?:\s+(?:"[^"]*"|\'[^\']*\'))?\s*)\)/u',
                static function (array $m) use ($link): string {
                    $url = $m[2];
                    $angle = str_starts_with($url, '<');
                    $url = $angle ? substr($url, 1, -1) : $url;
                    $abs = $link($url);
                    return $m[1] . '(' . ($angle ? '<' . $abs . '>' : $abs) . $m[3] . ')';
                },
                $text,
            );
            $text = (string) preg_replace_callback('/^( {0,3}\[[^\]]+\]:[ \t]*)(<[^>]*>|\S+)/mu',
                static fn (array $m): string => $m[1] . (str_starts_with($m[2], '<') ? '<' . $link(substr($m[2], 1, -1)) . '>' : $link($m[2])),
                $text);
            return (string) preg_replace_callback('/\b(href|src)=(["\'])(.*?)\2/i',
                static fn (array $m): string => $m[1] . '=' . $m[2] . htmlspecialchars($link(html_entity_decode($m[3], ENT_QUOTES)), ENT_QUOTES) . $m[2],
                $text);
        });
    }

    /**
     * One URL of $page's content as an absolute URL: `/media` and `/thumb`
     * on the base, a site path in the page's language (prefix, translated
     * slugs), a page-local file name through MediaService. External URLs,
     * `#fragments`, `mailto:` / `tel:` stay.
     */
    public function link(string $url, Page $page): string
    {
        $url = trim($url);
        if ($url === '' || str_starts_with($url, '#') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }
        if (str_starts_with($url, '/')) {
            if (str_starts_with($url, '/media/') || str_starts_with($url, '/thumb/')) {
                return $this->seo->absolute($url);
            }
            return $this->seo->absolute(LanguageMiddleware::localizeTo(
                $this->languages, $this->pages, $this->adminPath, $url, $this->seo->lang($page)));
        }
        if (str_starts_with($url, '?')) {
            return $this->seo->url($page) . $url;
        }
        $file = strtok($url, '?#') ?: $url;
        if (!str_contains($file, '/') && preg_match('/\.[A-Za-z0-9]{1,5}$/', $file)) {
            return $this->seo->absolute($this->media->resolveRef($url, $page->urlPath));
        }
        // A relative page path: against the page's own URL, like a browser would.
        $base = $this->seo->url($page);
        return rtrim(substr($base, 0, (int) strrpos($base, '/') + 1), '/') . '/' . ltrim(preg_replace('#^\./#', '', $url) ?? $url, '/');
    }

    // ── Text helpers ─────────────────────────────────────────────────────

    /**
     * Shift ATX headings so the highest one is at least $min (`#` → `###`
     * for $min 3), capped at six. Code blocks are left alone.
     */
    public static function demote(string $md, int $min): string
    {
        $top = 7;
        self::outsideCode($md, static function (string $text) use (&$top): string {
            if (preg_match_all('/^ {0,3}(#{1,6})[ \t]/m', $text, $m)) {
                $top = min($top, ...array_map('strlen', $m[1]));
            }
            return $text;
        });
        $shift = $top === 7 ? 0 : max(0, $min - $top);
        if ($shift === 0) {
            return $md;
        }
        return self::outsideCode($md, static fn (string $text): string => (string) preg_replace_callback(
            '/^( {0,3})(#{1,6})(?=[ \t])/m',
            static fn (array $m): string => $m[1] . str_repeat('#', min(6, strlen($m[2]) + $shift)),
            $text,
        ));
    }

    /**
     * Line endings normalized, trailing spaces dropped (a hard break's two
     * spaces kept), a line that repeats the line before it (blank lines
     * aside) dropped, runs of blank lines collapsed to one. Code blocks keep
     * their lines.
     */
    public static function tidy(string $md): string
    {
        $md = str_replace(["\r\n", "\r"], "\n", $md);
        $md = self::outsideCode($md, static function (string $text): string {
            $out  = [];
            $last = null;
            foreach (explode("\n", $text) as $line) {
                $line = preg_match('/\S {2}$/', $line) ? $line : rtrim($line);
                $key  = trim($line);
                if ($key !== '' && $key === $last && !preg_match('/^[-*_=|:>\s]+$/', $key)) {
                    continue;
                }
                if ($key !== '') {
                    $last = $key;
                }
                $out[] = $line;
            }
            return implode("\n", $out);
        });
        return trim(preg_replace("/\n{3,}/", "\n\n", $md) ?? $md);
    }

    /** Apply $fn to the parts of $md outside fenced code blocks. */
    private static function outsideCode(string $md, \Closure $fn): string
    {
        $parts = preg_split('/^( {0,3}(?:```|~~~).*?^ {0,3}(?:```|~~~)[ \t]*$)/ms', $md, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $fn($md);
        }
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = $fn($part);
            }
        }
        return implode('', $parts);
    }
}
