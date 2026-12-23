<?php

declare(strict_types=1);

namespace Station0\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;
use Station0\Plugin\Plugins;
use Station0\Service\ContentRepository;
use Station0\Service\Page;
use Station0\Service\PageCache;
use Station0\Service\PageFields;
use Station0\Service\PageRenderer;
use Station0\Support\LocalFormat;
use Station0\Support\Visibility;

final class PageController
{
    /** @var \Closure(string): bool */
    private readonly \Closure $canPreview;

    /**
     * @param ?callable(string): bool $canPreview  true for a signed-in admin / editor who may
     *        open the page (its folder path is passed); only called for a page that is not live
     * @param array<string, string> $lang    admin translations (preview bar)
     * @param ?Plugins $plugins              their notFound() resolvers run before a 404 / 410 page
     */
    public function __construct(
        private readonly ContentRepository $content,
        private readonly PageRenderer $renderer,
        private readonly Twig $twig,
        private readonly PageFields $fields,
        ?callable $canPreview = null,
        private readonly string $adminPath = '/admin',
        private readonly array $lang = [],
        private readonly ?Plugins $plugins = null,
        private readonly ?LoggerInterface $logger = null,
        /** Cache-Control / Last-Modified / 304 of a rendered page; null = no headers (tests). */
        private readonly ?PageCache $pageCache = null,
        /** Dates of the preview bar, in the admin's language. */
        private readonly LocalFormat $format = new LocalFormat(),
    ) {
        $this->canPreview = $canPreview !== null ? \Closure::fromCallable($canPreview) : static fn (): bool => false;
    }

    public function home(Request $request, Response $response): Response
    {
        return $this->renderPage($request, $response, '/');
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        // $args['slug'] contains the full path, e.g. "about/team" (no leading /)
        $urlPath = '/' . ltrim($args['slug'], '/');
        return $this->renderPage($request, $response, $urlPath);
    }

    private function renderPage(Request $request, Response $response, string $urlPath): Response
    {
        $read = in_array($request->getMethod(), ['GET', 'HEAD'], true);
        $page = ($read ? $this->findCaseless($request) : null) ?? $this->content->find($urlPath);

        if ($page === null) {
            return $this->notFound($request, $response, $urlPath, 404);
        }

        // A non-live page: signed-in editors get a preview, everyone else
        // 404 — or 410 when it (or the hiding ancestor) is archived / expired.
        $preview = !$page->isLive();
        if ($preview && !($this->canPreview)($page->urlPath)) {
            return $this->notFound($request, $response, $urlPath, $page->httpStatus());
        }

        // One URL per page: anything else that found it (`/guide/`, `/GUIDE`,
        // `//guide`, `/EN/About/`, a folder slug with a translated one) gets a
        // single 301 to the canonical URL, query kept.
        if ($read) {
            $canonical = $this->canonicalPath($request, $page);
            $asked     = (string) ($request->getAttribute(\Station0\Middleware\LanguageMiddleware::ATTR_REQUEST_PATH)
                ?? \Station0\Support\RequestPath::raw($request->getUri()));
            if (rawurldecode($asked) !== $canonical) {
                $query = $request->getUri()->getQuery();
                return $response->withStatus(301)->withHeader(
                    'Location',
                    implode('/', array_map('rawurlencode', explode('/', $canonical))) . ($query !== '' ? '?' . $query : ''),
                );
            }
        }

        $mtime    = $this->content->mtime($page->urlPath);
        $html     = $this->renderer->render($page, $mtime);
        $template = $page->template ?: 'page';

        $out = $this->twig->fetch($template . '.twig', [
            'page'    => $page,
            'content' => $html,
            'fields'  => $this->fields->resolved($page),
            'preview' => $preview,
            // GET parameters, strings only (a search page: search(query.q)).
            'query'   => array_filter($request->getQueryParams(), 'is_string'),
        ]);

        if ($preview) {
            // A translation's preview opens its own tab in the editor.
            $editLang = (string) $request->getAttribute(\Station0\Middleware\LanguageMiddleware::ATTR_PREFIX, '') !== ''
                ? $page->lang
                : null;
            $out = $this->injectPreviewBar($out, $page, $editLang);
            $response = $response
                ->withHeader('Cache-Control', 'private, no-store')
                ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        } elseif ($this->pageCache !== null) {
            // After the render: a form on the page has started the session by now.
            $response = $this->pageCache->respond($request, $response, $mtime);
            if ($response->getStatusCode() === 304) {
                return $response;
            }
        }

        $response->getBody()->write($out);
        return $response;
    }

    /**
     * The page a path with upper-case letters means once lower-cased, so
     * `/GUIDE` finds `/guide` on any filesystem (slugs are stored lower-case;
     * on a case-insensitive one the exact lookup would "find" `/GUIDE`
     * itself). Null when the path has none or nothing answers — the exact
     * lookup then runs, which still serves a hand-made `About` folder on
     * a case-sensitive filesystem.
     */
    private function findCaseless(Request $request): ?Page
    {
        $asked = $request->getAttribute(\Station0\Middleware\LanguageMiddleware::ATTR_PUBLIC_PATH)
            ?? rawurldecode($request->getUri()->getPath());
        $lower = mb_strtolower((string) $asked);
        if ($lower === $asked) {
            return null;
        }
        $folder = $this->content->resolvePublicPath($lower);
        return $folder !== null ? $this->content->find($folder) : null;
    }

    /**
     * The page's URL as a decoded path: language prefix + public path (with
     * translated slugs), no trailing slash, `/` for the home page (`/en` in
     * a prefixed language).
     */
    private function canonicalPath(Request $request, Page $page): string
    {
        $prefix = (string) $request->getAttribute(\Station0\Middleware\LanguageMiddleware::ATTR_PREFIX, '');
        $path   = $page->publicPath !== '' ? $page->publicPath : $page->urlPath;
        return $prefix === '' ? $path : ($path === '/' ? $prefix : $prefix . $path);
    }

    /**
     * 404 / 410 page; a 410 uses the site's `410.twig` when it has one.
     * A plugin resolver (e.g. a redirect rule) may answer first.
     */
    private function notFound(Request $request, Response $response, string $urlPath, int $status): Response
    {
        $resolved = $this->plugins?->resolveNotFound($request, $response, $urlPath, $status, $this->logger);
        if ($resolved !== null) {
            return $resolved;
        }
        $template = $status === 410 && $this->twig->getLoader()->exists('410.twig') ? '410.twig' : '404.twig';
        return $this->twig->render($response->withStatus($status), $template, [
            'urlPath' => $urlPath,
            'status'  => $status,
        ]);
    }

    /**
     * A fixed "not public" bar right after <body> — no site template changes
     * needed. Templates can also check the `preview` variable themselves.
     */
    private function injectPreviewBar(string $html, Page $page, ?string $editLang = null): string
    {
        $t     = fn (string $key): string => $this->lang[$key] ?? $key;
        $esc   = fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_HTML5);
        $state = $page->state();

        $label = $t('pages_status_' . $state);
        if ($state === Visibility::SCHEDULED && $page->publishTime() !== null) {
            $label .= ' — ' . sprintf($t('pages_status_scheduled_title'), $this->format->dateTime($page->publishTime()));
        } elseif ($state === Visibility::EXPIRED && $page->expireTime() !== null) {
            $label .= ' — ' . sprintf($t('pages_status_expires_title'), $this->format->dateTime($page->expireTime()));
        } elseif ($state === Visibility::HIDDEN && ($blocker = $page->blockingAncestor()) !== null) {
            $label .= ' — ' . sprintf($t('pages_status_hidden_title'), $blocker->title . ' (' . $blocker->urlPath . ')');
        }

        $editKey = $page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/');
        $bar = '<div id="station0-preview-bar" role="status" style="position:sticky;top:0;z-index:2147483647;'
            . 'display:flex;gap:1rem;align-items:center;justify-content:space-between;padding:.5rem 1rem;'
            . 'background:#7c2d12;color:#fff;font:14px/1.4 system-ui,sans-serif">'
            . '<span>' . $esc(sprintf($t('preview_bar_text'), $label)) . '</span>'
            . '<a href="' . $esc($this->adminPath . '/pages/' . $editKey . '/edit' . ($editLang ? '?lang=' . rawurlencode($editLang) : '')) . '" style="color:#fff;font-weight:600">'
            . $esc($t('preview_bar_edit')) . '</a></div>';

        $count = 0;
        $html  = (string) preg_replace('/<body\b[^>]*>/i', '$0' . str_replace(['\\', '$'], ['\\\\', '\\$'], $bar), $html, 1, $count);
        return $count > 0 ? $html : $bar . $html;
    }
}
