<?php

declare(strict_types=1);

namespace Station0\Plugin\Feed;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Station0\Plugin\BasePlugin;
use Station0\Plugin\Plugins;
use Station0\Plugin\Registrar;
use Station0\Service\AccessPolicy;
use Station0\Service\ContentQuery;
use Station0\Service\ContentRepository;
use Station0\Service\FileCache;
use Station0\Service\Languages;
use Station0\Service\MediaService;
use Station0\Service\Page;
use Station0\Service\PageRenderer;
use Station0\Service\ThumbService;
use Station0\Service\VisibilityHorizon;
use Station0\Service\Visitor;

/**
 * RSS 2.0 / Atom feeds — bundled plugin `feed` (docs/feed.md).
 *
 *   'plugins' => ['feed' => []],                       // a feed per stream + /feed.xml
 *   'plugins' => ['feed' => ['feeds' => [['source' => '/blog', 'format' => 'atom']]]],
 *
 * Feeds at `<stream>/feed.xml` (`/en/<stream>/feed.xml` per language),
 * `<link rel="alternate">` autodiscovery through `{{ head_tags() }}`, Twig
 * `feeds(page)`, ETag / Last-Modified with 304, console `feed:list` /
 * `feed:show`.
 */
final class Plugin extends BasePlugin
{
    public const FORMATS = ['rss', 'atom'];

    public function name(): string
    {
        return 'feed';
    }

    protected function defaults(): array
    {
        return [
            'feeds'           => 'auto',      // 'auto' (one per stream) | list of feeds (self::feedList())
            'site'            => true,        // also /feed.xml: the newest entries of every feed
            'format'          => 'rss',       // rss | atom — default of every feed
            'limit'           => 20,          // entries per feed
            'fullContent'     => false,       // the whole rendered text in each entry (else a summary only)
            'summary'         => ['perex', 'summary', 'excerpt', 'seo_description'],   // fields tried for the summary
            'summaryLength'   => 300,         // characters of a summary taken from the text
            'image'           => ['image', 'hero', 'cover', 'photo', 'seo_image'],     // fields tried for the image
            'includeUnlisted' => false,       // `Listing: unlisted` pages in feeds
            'autodiscovery'   => true,        // <link rel="alternate"> in head_tags()
            'siteName'        => null,        // string | [lang => string]; default: config `name`
            'baseUrl'         => null,        // origin of every URL; default: seo `canonicalBase`, else config `baseUrl`
            'language'        => null,        // language tag of a single-language site; default: config `locale`
        ];
    }

    protected function configure(array $config): array
    {
        $config['format'] = self::format($config['format'], 'format');
        $config['limit']  = max(1, min(500, (int) $config['limit']));
        $config['summaryLength'] = max(50, (int) $config['summaryLength']);
        foreach (['site', 'fullContent', 'includeUnlisted', 'autodiscovery'] as $key) {
            $config[$key] = (bool) $config[$key];
        }
        foreach (['summary', 'image'] as $key) {
            if (!is_array($config[$key])) {
                throw new \InvalidArgumentException("feed: '{$key}' must be a list of field names");
            }
            $config[$key] = array_values(array_map(fn ($f) => strtolower(trim((string) $f)), $config[$key]));
        }
        if ($config['siteName'] !== null && !is_string($config['siteName']) && !is_array($config['siteName'])) {
            throw new \InvalidArgumentException("feed: 'siteName' must be a string or a map of languages");
        }
        if ($config['baseUrl'] !== null && !preg_match('#^https?://[^/\s]+/?$#i', (string) $config['baseUrl'])) {
            throw new \InvalidArgumentException("feed: 'baseUrl' must be an origin such as https://example.com");
        }
        $config['feeds'] = $config['feeds'] === 'auto' ? 'auto' : self::feedList($config['feeds'], $config);
        return $config;
    }

    private static function format(mixed $value, string $key): string
    {
        $value = strtolower(trim((string) $value));
        if (!in_array($value, self::FORMATS, true)) {
            throw new \InvalidArgumentException("feed: '{$key}' must be 'rss' or 'atom'");
        }
        return $value;
    }

    /**
     * The `feeds` option as definitions (Feeds): each feed has `source` (a
     * page path or a list of them) and optionally `path` (default
     * `<source>/feed.xml`), `template` (name or list), `deep` (all
     * descendants, default false), `limit`, `format`, `title`,
     * `description` (string or language map), `fullContent`.
     *
     * @return list<array<string, mixed>>
     */
    public static function feedList(mixed $raw, array $defaults): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new \InvalidArgumentException("feed: 'feeds' must be 'auto' or a list of feeds");
        }
        $out = [];
        $paths = [];
        foreach ($raw as $i => $feed) {
            if (!is_array($feed)) {
                throw new \InvalidArgumentException("feed: feeds[{$i}] must be an array");
            }
            $sources = is_array($feed['source'] ?? null) ? $feed['source'] : [$feed['source'] ?? null];
            $sources = array_values(array_map(
                fn ($s) => '/' . trim((string) $s, '/'),
                array_filter($sources, fn ($s) => is_string($s) && trim($s) !== ''),
            ));
            if ($sources === []) {
                throw new \InvalidArgumentException("feed: feeds[{$i}] needs a 'source' page path");
            }
            $templates = $feed['template'] ?? [];
            $templates = is_array($templates) ? array_values(array_map('strval', $templates)) : array_filter([trim((string) $templates)]);
            $path = isset($feed['path']) ? '/' . trim((string) $feed['path'], '/') : Feeds::defaultPath($sources[0]);
            if (!preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $path) || !preg_match('/\.[a-z0-9]+$/i', $path) || str_contains($path, '/.')) {
                throw new \InvalidArgumentException("feed: feeds[{$i}].path '{$path}' must be a path ending in a file name (/blog/feed.xml)");
            }
            if (isset($paths[$path])) {
                throw new \InvalidArgumentException("feed: two feeds at '{$path}'");
            }
            $paths[$path] = true;
            foreach (['title', 'description'] as $key) {
                if (isset($feed[$key]) && !is_string($feed[$key]) && !is_array($feed[$key])) {
                    throw new \InvalidArgumentException("feed: feeds[{$i}].{$key} must be a string or a map of languages");
                }
            }
            $deep = (bool) ($feed['deep'] ?? false);
            $out[] = [
                'path'        => $path,
                'sources'     => array_map(fn (string $s) => ['path' => $s, 'deep' => $deep || $s === '/' && !isset($feed['deep']), 'templates' => array_values($templates)], $sources),
                'limit'       => max(1, min(500, (int) ($feed['limit'] ?? $defaults['limit']))),
                'format'      => self::format($feed['format'] ?? $defaults['format'], "feeds[{$i}].format"),
                'title'       => $feed['title'] ?? null,
                'description' => $feed['description'] ?? null,
                'fullContent' => (bool) ($feed['fullContent'] ?? $defaults['fullContent']),
                'site'        => false,
            ];
        }
        return $out;
    }

    /** File names feeds may have (`feed.xml`, own `path` names) — the route pattern. */
    private function fileNames(): array
    {
        $names = ['feed.xml' => true];
        if ($this->config('feeds') !== 'auto') {
            foreach ($this->config('feeds') as $def) {
                $names[basename($def['path'])] = true;
            }
        }
        return array_keys($names);
    }

    public function register(Registrar $r): void
    {
        $options = $this->config();

        // ── Admin settings (Site Settings → Plugins → feed) ────────────────
        $r->settings([
            'limit'       => ['type' => 'number', 'label' => 'feed_setting_limit', 'help' => 'feed_setting_limit_help', 'default' => 20, 'min' => 1, 'max' => 500],
            'fullContent' => ['type' => 'boolean', 'label' => 'feed_setting_full', 'help' => 'feed_setting_full_help', 'default' => false],
        ], 'admin', 'feed_settings');

        $r->service(Feeds::class, function (ContainerInterface $c) use ($options) {
            $config = $c->get('config');
            $languages = $c->get(Languages::class);
            $siteName = $options['siteName'] ?? (string) ($config['name'] ?? '');
            $siteName = $languages->pick($siteName, $languages->current());
            $options['language'] ??= (string) ($config['locale'] ?? '');
            // URLs on the same host as the pages' canonicals; ids stay on
            // `baseUrl`, where they were before the SEO plugin named a host.
            $idBase = rtrim((string) ($options['baseUrl'] ?? $config['baseUrl'] ?? ''), '/');
            $base   = $idBase;
            $seo    = $c->has(Plugins::class) ? $c->get(Plugins::class)->get('seo') : null;
            if ($options['baseUrl'] === null && $seo instanceof BasePlugin) {
                $base = rtrim((string) $seo->config('canonicalBase'), '/') ?: $idBase;
            }
            return new Feeds(
                $options,
                $c->get(ContentQuery::class),
                $c->get(ContentRepository::class),
                $languages,
                $c->get(PageRenderer::class),
                $c->get(MediaService::class),
                $c->get(AccessPolicy::class),
                $c->has(ThumbService::class) ? $c->get(ThumbService::class) : null,
                $c->has(FileCache::class) ? $c->get(FileCache::class) : null,
                trim($siteName),
                $base,
                $idBase === $base ? null : $idBase,
            );
        });

        // ── Public side ───────────────────────────────────────────────────
        $serve = function (ServerRequestInterface $request, ResponseInterface $response) use ($r): ResponseInterface {
            if ($r->container()->has(VisibilityHorizon::class)) {
                $r->get(VisibilityHorizon::class)->check();   // scheduled pages on time
            }
            $feeds = $r->get(Feeds::class);
            $path  = $request->getUri()->getPath();
            $def   = $feeds->match($path);
            if ($def === null) {
                $resolved = $r->container()->has(Plugins::class)
                    ? $r->get(Plugins::class)->resolveNotFound($request, $response, $path, 404)
                    : null;
                if ($resolved !== null) {
                    return $resolved;
                }
                $response->getBody()->write('Not found');
                return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8');
            }
            $signedIn = $r->container()->has(Visitor::class) && $r->get(Visitor::class)->isAuthenticated();
            $doc = $feeds->document($def, $signedIn);
            $response = $response
                ->withHeader('Content-Type', Xml::TYPES[$def['format']] . '; charset=utf-8')
                ->withHeader('ETag', $doc['etag'])
                ->withHeader('Last-Modified', gmdate('D, d M Y H:i:s', $doc['modified']) . ' GMT')
                ->withHeader('Cache-Control', $signedIn ? 'private, no-store' : 'public, max-age=300');
            if (self::notModified($request, $doc['etag'], $doc['modified'])) {
                return $response->withStatus(304);
            }
            if ($request->getMethod() !== 'HEAD') {
                $response->getBody()->write($doc['xml']);
            }
            return $response;
        };
        $names = implode('|', array_map(fn (string $n) => preg_quote($n, '#'), $this->fileNames()));
        $r->publicRoutes(function ($app) use ($serve, $names) {
            $app->map(['GET', 'HEAD'], '/{file:(?:' . $names . ')}', $serve);
            $app->map(['GET', 'HEAD'], '/{dir:.+}/{file:(?:' . $names . ')}', $serve);
        });
        // Only the feeds that exist: `/feed` (an old WordPress address) stays free for a redirect rule.
        $r->reservePaths(fn () => array_column($r->get(Feeds::class)->definitions(), 'path'));

        if ($options['autodiscovery']) {
            $r->head(function (array $c) use ($r): string {
                $page = $c['page'] ?? null;
                if (!$page instanceof Page || ($c['status'] ?? 200) !== 200 || ($c['preview'] ?? false)) {
                    return '';
                }
                $out = [];
                foreach ($r->get(Feeds::class)->linksFor($page) as $link) {
                    $out[] = '<link rel="alternate" type="' . $link['type'] . '" title="'
                        . htmlspecialchars($link['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '" href="'
                        . htmlspecialchars($link['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '">';
                }
                return implode("\n", $out);
            });
        }
        // {% for f in feeds(page) %}<a href="{{ f.url }}">{{ f.title }}</a>{% endfor %} — no page: every feed.
        $r->twigFunction('feeds', fn (mixed $page = null): array => $r->get(Feeds::class)->linksFor($page instanceof Page ? $page : null));

        // ── Console ───────────────────────────────────────────────────────
        $r->command('feed:list', function (array $args) use ($r): int {
            $feeds = self::forLanguage($r, $args);
            if ($feeds === null) {
                return 1;
            }
            foreach ($feeds->definitions() as $def) {
                printf("%-28s %-4s %s  (%d entries)\n", $def['path'], $def['format'], $feeds->url($def), count($feeds->entries($def)));
            }
            return 0;
        }, 'List the feeds (--lang=<code>)');
        $r->command('feed:show', function (array $args) use ($r): int {
            $feeds = self::forLanguage($r, $args);
            $path  = array_values(array_filter($args, fn (string $a) => !str_starts_with($a, '--')))[0] ?? '/feed.xml';
            $def   = $feeds?->match($path);
            if ($def === null) {
                fwrite(STDERR, "No feed at '{$path}' (see feed:list).\n");
                return 1;
            }
            echo $feeds->document($def)['xml'];
            return 0;
        }, 'Print a feed: feed:show [/blog/feed.xml] [--lang=<code>]');

        $r->translations([
            'en' => require __DIR__ . '/lang/en.php',
            'cs' => require __DIR__ . '/lang/cs.php',
        ]);
    }

    /** The Feeds service in the language of `--lang=` (default language without it). */
    private static function forLanguage(Registrar $r, array $args): ?Feeds
    {
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--lang=')) {
                $lang = substr($arg, 7);
                $languages = $r->get(Languages::class);
                if (!$languages->has($lang)) {
                    fwrite(STDERR, "Unknown language '{$lang}'.\n");
                    return null;
                }
                $languages->setCurrent($lang);
            }
        }
        return $r->get(Feeds::class);
    }

    /** If-None-Match wins over If-Modified-Since (RFC 9110 13.2.2). */
    public static function notModified(ServerRequestInterface $request, string $etag, int $modified): bool
    {
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return false;
        }
        $match = $request->getHeaderLine('If-None-Match');
        if ($match !== '') {
            $tags = array_map(fn (string $t) => preg_replace('#^W/#', '', trim($t)), explode(',', $match));
            return in_array('*', $tags, true) || in_array($etag, $tags, true);
        }
        $since = $request->getHeaderLine('If-Modified-Since');
        if ($since !== '') {
            $time = strtotime($since);
            return $time !== false && $time >= $modified;
        }
        return false;
    }
}
