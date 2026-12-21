<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Station0\Plugin\BasePlugin;
use Station0\Plugin\PluginFields;
use Station0\Plugin\Registrar;
use Station0\Plugin\Plugins;
use Station0\Service\AccessPolicy;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentRepository;
use Station0\Service\FileCache;
use Station0\Service\Languages;
use Station0\Service\MediaService;
use Station0\Service\Page;
use Station0\Service\PageFields;
use Station0\Service\ThumbService;
use Station0\Service\VisibilityHorizon;
use Station0\Service\BlockRegistry;
use Station0\Service\PageRenderer;
use Station0\Service\Visitor;
use Station0\Support\AfterResponse;
use Slim\Views\Twig;

/**
 * Search, social and AI discoverability — bundled plugin `seo` (docs/seo.md).
 *
 *   'plugins' => ['seo' => ['canonicalBase' => 'https://example.com']],
 *
 * Head tags and a JSON-LD graph through `{{ head_tags() }}`, page fields `Seo_*` in the page
 * form, `/sitemap.xml`, `/robots.txt` with an AI crawler policy, `/llms.txt`,
 * `/llms-full.txt` and a Markdown version of every page (`/about.md`). One
 * Resolver decides everything, so the outputs never disagree.
 */
final class Plugin extends BasePlugin
{
    public function name(): string
    {
        return 'seo';
    }

    protected function defaults(): array
    {
        return [
            'siteName'          => null,                  // string | [lang => string]; default: config `name`
            'canonicalBase'     => null,                  // production origin; default: config `baseUrl`
            'indexing'          => true,                  // false on staging (also env STATION0_NOINDEX=1)
            'title'             => '{title} · {site}',    // string | [lang => string]
            'titleHome'         => null,                  // pattern for the home page (null = `title`)
            'titleTag'          => true,                  // print <title> (the layout then skips its own)
            'description'       => '',                    // site default, string | [lang => string]
            'descriptionLength' => 160,
            'image'             => '',                    // default share image: /media/… or /assets/og.jpg
            'imageCrop'         => true,                  // crop share images to 1200×630
            'locale'            => '',                    // og:locale of a single-language site (cs_CZ)
            'twitter'           => '',                    // X account, @name
            'verification'      => [],                    // google|bing|seznam|yandex|facebook|pinterest|<meta name> => code or <meta> tag
            'noindexTemplates'  => [],
            'unlistedIndex'     => true,                  // false: `Listing: unlisted` pages are noindex
            'articleTemplates'  => ['article'],           // og:type article + dates
            'paginationParams'  => ['page'],              // other query parameters make a variant (noindex)
            'hreflang'          => true,
            'xDefault'          => null,                  // language for x-default (default language)
            'maxImagePreview'   => 'large',
            'sitemap'           => true,
            'sitemapExclude'    => [],                    // templates
            'robots'            => true,                  // serve /robots.txt
            'robotsLines'       => [],                    // extra lines in the `User-agent: *` group
            'disallow'          => [],                    // extra Disallow paths
            'ai'                => [],                    // training, search, agents, contentSignal, tdmPolicy
            // Structured data (JSON-LD)
            'jsonld'            => true,                  // one @graph script on indexable pages
            'organization'      => null,                  // publisher: [type, name, logo, …]; null = Organization named siteName; false = none
            'social'            => [],                    // profile URLs: sameAs + <link rel="me">
            'searchUrl'         => '',                    // site search for WebSite SearchAction: /search?q={query}
            'schema'            => [],                    // template => schema.org type | [type, image, author, map]
            'faq'               => [],                    // FAQ block: [block, items, question, answer]; false = off
            'workTranslation'   => false,                 // link language versions (workTranslation / translationOfWork)
            // AI readers: Markdown versions and llms.txt
            'markdown'          => true,                  // /{path}.md, Accept: text/markdown, <link rel="alternate" type="text/markdown">
            'llms'              => [],                    // /llms.txt + /llms-full.txt options (self::llms()); false = off
            // IndexNow (Bing, Yandex, Seznam …): ping on publish / rename / move / delete
            'indexnow'          => false,                 // true | [endpoint, batchSize, timeout, parents, logLimit] (self::indexnow())
        ];
    }

    protected function configure(array $config): array
    {
        foreach (['noindexTemplates', 'articleTemplates', 'paginationParams', 'sitemapExclude', 'robotsLines', 'disallow', 'verification', 'ai', 'social', 'schema'] as $key) {
            if (!is_array($config[$key])) {
                throw new \InvalidArgumentException("seo: '{$key}' must be an array");
            }
        }
        foreach (['siteName', 'title', 'titleHome', 'description', 'image'] as $key) {
            if ($config[$key] !== null && !is_string($config[$key]) && !is_array($config[$key])) {
                throw new \InvalidArgumentException("seo: '{$key}' must be a string or a map of languages");
            }
        }
        foreach (['indexing', 'titleTag', 'imageCrop', 'unlistedIndex', 'hreflang', 'sitemap', 'robots', 'jsonld', 'workTranslation', 'markdown'] as $key) {
            $config[$key] = (bool) $config[$key];
        }
        foreach (['noindexTemplates', 'articleTemplates', 'paginationParams', 'sitemapExclude', 'robotsLines'] as $key) {
            $config[$key] = array_values(array_map('strval', $config[$key]));
        }
        $config['disallow'] = array_values(array_filter(array_map('strval', $config['disallow']), fn ($p) => str_starts_with($p, '/')));
        $config['descriptionLength'] = max(50, (int) $config['descriptionLength']);
        $config['maxImagePreview'] = in_array($config['maxImagePreview'], ['none', 'standard', 'large', ''], true) ? $config['maxImagePreview'] : 'large';
        $config['locale'] = (string) $config['locale'];
        $twitter = trim((string) $config['twitter']);
        $config['twitter'] = $twitter === '' ? '' : '@' . ltrim($twitter, '@');
        $config['verification'] = self::verification($config['verification']);
        $config['ai'] = [
            'training'      => (bool) ($config['ai']['training'] ?? true),
            'search'        => (bool) ($config['ai']['search'] ?? true),
            'agents'        => is_array($config['ai']['agents'] ?? null) ? $config['ai']['agents'] : [],
            'contentSignal' => (bool) ($config['ai']['contentSignal'] ?? true),
            'tdmPolicy'     => (string) ($config['ai']['tdmPolicy'] ?? ''),
        ];
        $config['social']    = array_values(array_filter(array_map(static fn ($u) => trim((string) $u), $config['social']),
            static fn (string $u): bool => (bool) preg_match('#^https?://#i', $u)));
        $config['searchUrl'] = trim((string) $config['searchUrl']);
        $config['schema']    = self::schemaMap($config['schema']);
        if ($config['organization'] !== null && $config['organization'] !== false && !is_array($config['organization'])) {
            throw new \InvalidArgumentException("seo: 'organization' must be an array, null or false");
        }
        if (is_array($config['organization']) && isset($config['organization']['type'])
            && !preg_match('/^[A-Z][A-Za-z]+$/', (string) $config['organization']['type'])) {
            throw new \InvalidArgumentException("seo: 'organization.type' must be a schema.org type (Organization, Person, LocalBusiness …)");
        }
        if ($config['faq'] !== false && !is_array($config['faq'])) {
            throw new \InvalidArgumentException("seo: 'faq' must be an array or false");
        }
        if ($config['faq'] !== false) {
            $config['faq'] = array_map('strval', $config['faq'] + ['block' => 'faq', 'items' => 'items', 'question' => 'question', 'answer' => 'answer']);
        }
        $config['llms'] = $config['llms'] === false ? false : self::llms($config['llms']);
        $config['indexnow'] = self::indexnow($config['indexnow']);
        return $config;
    }

    /**
     * The `indexnow` option: false (off), true (defaults) or an array —
     * `endpoint` (an IndexNow URL, default api.indexnow.org, which shares with
     * every participating engine), `batchSize` (URLs per POST, max 10,000),
     * `timeout` (seconds), `parents` (also the parent listing page),
     * `logLimit` (bytes of indexnow.log, or a size such as `256KB`).
     *
     * @return false|array{endpoint: string, batchSize: int, timeout: float, parents: bool, logLimit: int}
     */
    public static function indexnow(mixed $raw): false|array
    {
        if ($raw === false || $raw === null) {
            return false;
        }
        if ($raw === true) {
            $raw = [];
        }
        if (!is_array($raw)) {
            throw new \InvalidArgumentException("seo: 'indexnow' must be true, false or an array");
        }
        $endpoint = trim((string) ($raw['endpoint'] ?? IndexNow::ENDPOINT));
        if (!preg_match('#^https://[^/\s]+/\S*$#i', $endpoint)) {
            throw new \InvalidArgumentException("seo: 'indexnow.endpoint' must be an https:// URL");
        }
        $limit = $raw['logLimit'] ?? 262144;
        if (is_string($limit) && preg_match('/^\s*(\d+(?:\.\d+)?)\s*([km])i?b?\s*$/i', $limit, $m)) {
            $limit = (int) ((float) $m[1] * (strtolower($m[2]) === 'k' ? 1024 : 1024 * 1024));
        }
        return [
            'endpoint'  => $endpoint,
            'batchSize' => max(1, min(10000, (int) ($raw['batchSize'] ?? 10000))),
            'timeout'   => max(1.0, (float) ($raw['timeout'] ?? 5)),
            'parents'   => (bool) ($raw['parents'] ?? true),
            'logLimit'  => max(0, (int) $limit),
        ];
    }

    /**
     * The `llms` option, normalized: `summary` / `intro` (string or language
     * map), `sections` (list of paths or path ⇒ heading), `newestFirst`
     * (paths), `full`, `fullExclude` (templates), `fullLimit` (a page count,
     * or a size such as `2MB`; 0 = none), `perLanguage`, `links`
     * (`markdown` | `html`).
     *
     * @return array{summary: mixed, intro: mixed, sections: array<string, ?string>, newestFirst: list<string>,
     *   full: bool, fullExclude: list<string>, fullPages: ?int, fullBytes: ?int, perLanguage: bool, links: string}
     */
    public static function llms(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new \InvalidArgumentException("seo: 'llms' must be an array or false");
        }
        foreach (['summary', 'intro'] as $key) {
            if (isset($raw[$key]) && !is_string($raw[$key]) && !is_array($raw[$key])) {
                throw new \InvalidArgumentException("seo: 'llms.{$key}' must be a string or a map of languages");
            }
        }
        foreach (['sections', 'newestFirst', 'fullExclude'] as $key) {
            if (isset($raw[$key]) && !is_array($raw[$key])) {
                throw new \InvalidArgumentException("seo: 'llms.{$key}' must be an array");
            }
        }
        $path = static fn (mixed $p): string => '/' . trim((string) $p, '/');
        $sections = [];
        foreach ($raw['sections'] ?? [] as $key => $value) {
            if (is_int($key)) {
                $sections[$path($value)] = null;
            } else {
                $sections[$path($key)] = is_string($value) && trim($value) !== '' ? trim($value) : null;
            }
        }
        $pages = $bytes = null;
        $limit = $raw['fullLimit'] ?? '5MB';
        if (is_int($limit) || (is_string($limit) && ctype_digit(trim($limit)))) {
            $pages = (int) $limit > 0 ? (int) $limit : null;
        } elseif (is_string($limit) && preg_match('/^\s*(\d+(?:\.\d+)?)\s*([km])i?b?\s*$/i', $limit, $m)) {
            $bytes = (int) ((float) $m[1] * (strtolower($m[2]) === 'k' ? 1024 : 1024 * 1024)) ?: null;
        } elseif ($limit !== null && $limit !== false) {
            throw new \InvalidArgumentException("seo: 'llms.fullLimit' must be a page count or a size such as '2MB'");
        }
        $links = (string) ($raw['links'] ?? 'markdown');
        return [
            'summary'     => $raw['summary'] ?? null,
            'intro'       => $raw['intro'] ?? null,
            'sections'    => $sections,
            'newestFirst' => array_values(array_map($path, $raw['newestFirst'] ?? [])),
            'full'        => (bool) ($raw['full'] ?? true),
            'fullExclude' => array_values(array_map('strval', $raw['fullExclude'] ?? [])),
            'fullPages'   => $pages,
            'fullBytes'   => $bytes,
            'perLanguage' => (bool) ($raw['perLanguage'] ?? false),
            'links'       => in_array($links, ['markdown', 'html'], true) ? $links : 'markdown',
        ];
    }

    /**
     * The `schema` option: template ⇒ `Type` or `[type, image?, author?, map?]`.
     *
     * @param array<mixed> $raw
     * @return array<string, array{type: string, image: ?string, author: string|false|null, map: array<string, mixed>}>
     */
    public static function schemaMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $template => $spec) {
            $spec = is_string($spec) ? ['type' => $spec] : $spec;
            $type = is_array($spec) ? (string) ($spec['type'] ?? '') : '';
            if (!preg_match('/^[A-Z][A-Za-z]+$/', $type)) {
                throw new \InvalidArgumentException("seo: 'schema.{$template}' needs a schema.org type (e.g. 'BlogPosting')");
            }
            $map = $spec['map'] ?? [];
            if (!is_array($map)) {
                throw new \InvalidArgumentException("seo: 'schema.{$template}.map' must be an array");
            }
            foreach (array_keys($map) as $path) {
                if (!preg_match('/^[A-Za-z@][A-Za-z0-9-]*(\.[A-Za-z@][A-Za-z0-9-]*)*$/', (string) $path)) {
                    throw new \InvalidArgumentException("seo: invalid property path '{$path}' in 'schema.{$template}.map'");
                }
            }
            $author = $spec['author'] ?? null;
            $out[(string) $template] = [
                'type'   => $type,
                'image'  => isset($spec['image']) && $spec['image'] !== '' ? (string) $spec['image'] : null,
                'author' => $author === false ? false : ($author === null ? null : (string) $author),
                'map'    => $map,
            ];
        }
        return $out;
    }

    /**
     * Verification codes ⇒ [meta name ⇒ content]. A value may be the bare
     * code or the whole `<meta …>` tag a search console gives you.
     *
     * @param array<string, mixed> $raw
     * @return array<string, string>
     */
    public static function verification(array $raw): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            $value = trim((string) $value);
            $name  = Head::VERIFICATION[strtolower((string) $key)] ?? (string) $key;
            if (str_starts_with($value, '<')) {
                if (!preg_match('/\bcontent\s*=\s*["\']([^"\']+)["\']/i', $value, $m)) {
                    continue;
                }
                if (preg_match('/\bname\s*=\s*["\']([^"\']+)["\']/i', $value, $n) && !isset(Head::VERIFICATION[strtolower((string) $key)])) {
                    $name = $n[1];
                }
                $value = $m[1];
            }
            if ($value !== '' && preg_match('/^[A-Za-z0-9:._-]+$/', $name)) {
                $out[$name] = $value;
            }
        }
        return $out;
    }

    public function register(Registrar $r): void
    {
        $options = $this->config();

        // ── Admin settings (Site Settings → Plugins → seo) ─────────────────
        // The AI crawler policy; a key set in site/config.php wins (read-only).
        $r->settings([
            'ai.training' => ['type' => 'boolean', 'label' => 'seo_setting_ai_training', 'help' => 'seo_setting_ai_training_help', 'default' => true],
            'ai.search'   => ['type' => 'boolean', 'label' => 'seo_setting_ai_search', 'help' => 'seo_setting_ai_search_help', 'default' => true],
        ], 'admin', 'seo_settings');

        // ── Services ──────────────────────────────────────────────────────
        $r->service(Resolver::class, function (ContainerInterface $c) use ($options) {
            $config = $c->get('config');
            $env    = getenv('STATION0_NOINDEX') ?: ($_ENV['STATION0_NOINDEX'] ?? '');
            $options['siteName']      ??= (string) ($config['name'] ?? '');
            $options['canonicalBase'] = rtrim((string) ($options['canonicalBase'] ?? $config['baseUrl'] ?? ''), '/');
            $options['indexing']      = $options['indexing'] && !filter_var($env, FILTER_VALIDATE_BOOLEAN);
            $options['publicDir']     = \Station0\Bootstrap::publicDir($config);
            return new Resolver(
                $options,
                $c->get(ContentRepository::class),
                $c->get(Languages::class),
                $c->get(AccessPolicy::class),
                $c->get(PluginFields::class),
                $c->get(MediaService::class),
                $c->has(ThumbService::class) ? $c->get(ThumbService::class) : null,
                $c->has(PageFields::class) ? $c->get(PageFields::class) : null,
                $c->has(CollectionRepository::class) ? $c->get(CollectionRepository::class) : null,
            );
        });
        $r->service(Schema::class, fn (ContainerInterface $c) => new Schema(
            $c->get(Resolver::class),
            // Other enabled plugins that implement SchemaExtension, in config order.
            function () use ($c): array {
                if (!$c->has(Plugins::class)) {
                    return [];
                }
                $plugins = $c->get(Plugins::class);
                return array_values(array_filter(
                    array_map(fn (string $name) => $plugins->get($name), $plugins->names()),
                    fn ($p) => $p instanceof SchemaExtension,
                ));
            },
            $c->has(\Monolog\Logger::class) ? $c->get(\Monolog\Logger::class) : null,
        ));
        $r->service(Head::class, fn (ContainerInterface $c) => new Head($c->get(Resolver::class), $c->get(Schema::class)));
        $r->service(Preview::class, fn (ContainerInterface $c) => new Preview(
            $c->get(Resolver::class),
            $c->get(ContentRepository::class),
            $c->get(Languages::class),
            $c->get(PageRenderer::class),
            $c->get(PluginFields::class),
        ));
        $r->service(Sitemap::class, fn (ContainerInterface $c) => new Sitemap(
            $c->get(Resolver::class),
            $c->get(ContentRepository::class),
            $c->get(Languages::class),
            $c->get(FileCache::class),
        ));
        $r->service(Markdown::class, fn (ContainerInterface $c) => new Markdown(
            $c->get(Resolver::class),
            $c->get(ContentRepository::class),
            $c->get(Languages::class),
            $c->get(PageRenderer::class),
            $c->get(BlockRegistry::class),
            $c->get(MediaService::class),
            $c->get(AccessPolicy::class),
            $c->has(Twig::class) ? $c->get(Twig::class) : null,
            $c->get(FileCache::class),
            $c->has(\Monolog\Logger::class) ? $c->get(\Monolog\Logger::class) : null,
            (string) ($c->get('config')['adminPath'] ?? '/admin'),
            $c->has(Visitor::class) ? fn (): bool => $c->get(Visitor::class)->isAuthenticated() : null,
            $c->has(VisibilityHorizon::class) ? fn () => $c->get(VisibilityHorizon::class)->check() : null,
        ));
        $r->service(Llms::class, fn (ContainerInterface $c) => new Llms(
            $options['llms'] ?: self::llms([]),
            $c->get(Resolver::class),
            $c->get(ContentRepository::class),
            $c->get(Languages::class),
            $c->get(Markdown::class),
            $c->get(FileCache::class),
            $c->has(\Monolog\Logger::class) ? $c->get(\Monolog\Logger::class) : null,
        ));
        $r->service(Robots::class, function (ContainerInterface $c) use ($options) {
            $access   = $c->get(AccessPolicy::class);
            $disallow = [rtrim((string) $c->get('config')['adminPath'], '/') . '/'];
            if (($login = $access->loginPath()) !== null) {
                $disallow[] = $login;
            }
            return new Robots($c->get(Resolver::class), [...$disallow, ...$options['disallow']], $access->mode() === AccessPolicy::MEMBERS);
        });

        if ($options['indexnow'] !== false) {
            $r->service(HttpClient::class, fn () => new StreamHttpClient());
            $r->service(IndexNow::class, function (ContainerInterface $c) use ($options) {
                $config = $c->get('config');
                return new IndexNow(
                    $options['indexnow'],
                    $c->get(Resolver::class),
                    $c->get(ContentRepository::class),
                    $c->get(Languages::class),
                    $c->get(AccessPolicy::class),
                    $c->get(HttpClient::class),
                    IndexNow::keyFor($config),
                    $config['paths']['logs'] . '/indexnow.log',
                    fn (callable $job) => $c->get(AfterResponse::class)->defer($job),
                    $c->has(\Monolog\Logger::class) ? $c->get(\Monolog\Logger::class) : null,
                );
            });
        }

        // ── Page form ─────────────────────────────────────────────────────
        $r->pageFields('page', 'seo', 'seo_section', [
            'description'    => ['type' => 'textarea', 'label' => 'seo_field_description'],
            'og_title'       => ['type' => 'text', 'label' => 'seo_field_og_title'],
            'og_description' => ['type' => 'textarea', 'label' => 'seo_field_og_description'],
            'image'          => ['type' => 'image', 'label' => 'seo_field_image'],
            'image_alt'      => ['type' => 'text', 'label' => 'seo_field_image_alt'],
            'title_raw'      => ['type' => 'boolean', 'label' => 'seo_field_title_raw'],
            'noindex'        => ['type' => 'boolean', 'label' => 'seo_field_noindex'],
            'nofollow'       => ['type' => 'boolean', 'label' => 'seo_field_nofollow'],
            'subtree'        => ['type' => 'boolean', 'label' => 'seo_field_subtree', 'translate' => false],
        ], 'editor');
        $r->pageFields('page', 'seo-advanced', 'seo_section_advanced', [
            'canonical'    => ['type' => 'text', 'label' => 'seo_field_canonical', 'translate' => false],
            'noarchive'    => ['type' => 'boolean', 'label' => 'seo_field_noarchive'],
            'nosnippet'    => ['type' => 'boolean', 'label' => 'seo_field_nosnippet'],
            'noimageindex' => ['type' => 'boolean', 'label' => 'seo_field_noimageindex'],
            'jsonld'       => ['type' => 'textarea', 'label' => 'seo_field_jsonld'],
        ], 'admin');
        // llms.txt intro, edited on the home page (each language its own).
        if ($options['llms'] !== false) {
            $r->pageFields('page:=/', 'seo-llms', 'seo_section_llms', [
                'llms_intro' => ['type' => 'textarea', 'label' => 'seo_field_llms_intro'],
            ], 'editor');
        }
        // Admin hint: a Seo_jsonld the graph ignores (invalid JSON or nodes).
        $r->contentBadge('page', function (mixed $page) use ($r): ?array {
            if (!$page instanceof Page || trim((string) ($page->extra['seo_jsonld'] ?? '')) === '') {
                return null;
            }
            $error = $r->get(Resolver::class)->jsonLdError($page);
            return $error === null ? null : ['label' => 'JSON-LD ✕', 'title' => $error, 'tone' => 'danger'];
        }, 'admin');

        // Previews in the page form: SERP + share card, placeholders, counters.
        // Values come from /admin/seo/resolve (Preview, i.e. the Resolver).
        $r->templates('seo', __DIR__ . '/templates');
        $r->contentPanel('page', 'preview', 'seo_preview', '@seo/preview.twig',
            fn (?Page $page): ?array => $page === null ? null : ['path' => $page->urlPath, 'lang' => $page->lang],
            'editor');
        $r->adminRoutes(function ($group) use ($r) {
            $group->map(['GET', 'POST'], '/resolve', function (ServerRequestInterface $request, ResponseInterface $response) use ($r) {
                $query = $request->getQueryParams();
                // The page's group / own roles apply (NavGroups::canAccessPage()).
                if (!$r->get(\Station0\Service\NavGroups::class)->canAccessPage((string) ($query['path'] ?? ''))) {
                    $response->getBody()->write('{"error":"forbidden"}');
                    return $response->withStatus(403)->withHeader('Content-Type', 'application/json')
                        ->withHeader('Cache-Control', 'private, no-store');
                }
                $body  = $request->getMethod() === 'POST' ? (array) ($request->getParsedBody() ?? []) : [];
                $out   = $r->get(Preview::class)->resolve(
                    (string) ($query['path'] ?? ''),
                    (string) ($query['lang'] ?? ''),
                    array_intersect_key($body, ['title' => 1, 'metatitle' => 1, 'fields' => 1]),
                );
                $response->getBody()->write((string) json_encode(
                    $out ?? ['error' => 'not_found'],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                ));
                return $response->withStatus($out === null ? 404 : 200)
                    ->withHeader('Content-Type', 'application/json')
                    ->withHeader('Cache-Control', 'private, no-store');
            });
        }, 'editor');

        // ── Public side ───────────────────────────────────────────────────
        $r->head(fn (array $context): string => $r->get(Head::class)->render($context));
        // The layout prints its own <title> only when this is not set (`seo.title`).
        $r->twigGlobal('seo', ['title' => $options['titleTag']]);

        // Staging: noindex on every response, PDFs and images included.
        $r->middleware(
            function (ServerRequestInterface $request, $handler): ResponseInterface {
                return $handler->handle($request)->withHeader('X-Robots-Tag', 'noindex, nofollow');
            },
            fn (): bool => !$r->get(Resolver::class)->indexingEnabled(),
        );

        $text = function (ResponseInterface $response, string $body, string $type): ResponseInterface {
            $response->getBody()->write($body);
            return $response->withHeader('Content-Type', $type)->withHeader('Cache-Control', 'public, max-age=3600');
        };
        $reserved = ['/.well-known/tdmrep.json'];
        $llms = $options['llms'];
        $r->publicRoutes(function ($app) use ($r, $options, $text, $llms) {
            if ($llms !== false) {
                // `/en/llms.txt` reaches this route as `/llms.txt` in English (perLanguage).
                $serve = function ($response, bool $full) use ($r, $text) {
                    if ($r->container()->has(VisibilityHorizon::class)) {
                        $r->get(VisibilityHorizon::class)->check();
                    }
                    $llms = $r->get(Llms::class);
                    $lang = $llms->languageFor($r->get(Languages::class)->current());
                    if ($lang === null) {
                        return $response->withStatus(404);
                    }
                    if (!$full) {
                        return $text($response, $llms->text($lang), 'text/plain; charset=utf-8');
                    }
                    $signedIn = $r->container()->has(Visitor::class) && $r->get(Visitor::class)->isAuthenticated();
                    $out = $text($response, $llms->full($lang, $signedIn ? 'signed-in' : 'anonymous'), 'text/plain; charset=utf-8');
                    return $signedIn ? $out->withHeader('Cache-Control', 'private, no-store') : $out;
                };
                $app->get('/llms.txt', fn ($request, $response) => $serve($response, false));
                if ($llms['full']) {
                    $app->get('/llms-full.txt', fn ($request, $response) => $serve($response, true));
                }
            }
            if ($options['markdown']) {
                // Registered after /media and /thumb, so their files are never shadowed;
                // a page's own `page.md` file is no page and ends as 404.
                $app->get('/{path:.+}.md', fn ($request, $response, array $args) => $r->get(Markdown::class)
                    ->serve($request, $response, '/' . $args['path']));
            }
            if ($options['robots']) {
                $app->get('/robots.txt', fn ($request, $response) => $text(
                    $response, $r->get(Robots::class)->text(), 'text/plain; charset=utf-8'));
            }
            if ($options['sitemap']) {
                $app->get('/sitemap.xml', function ($request, $response) use ($r, $text) {
                    if ($r->container()->has(VisibilityHorizon::class)) {
                        $r->get(VisibilityHorizon::class)->check();   // scheduled pages on time
                    }
                    return $text($response, $r->get(Sitemap::class)->xml(), 'application/xml; charset=utf-8');
                });
                $app->get('/sitemap', fn ($request, $response) => $response->withStatus(301)->withHeader('Location', '/sitemap.xml'));
            }
            $app->get('/.well-known/tdmrep.json', function ($request, $response) use ($r, $text) {
                $json = $r->get(Robots::class)->tdmrep();
                return $json === null ? $response->withStatus(404) : $text($response, $json, 'application/json');
            });
        });
        if ($options['robots']) {
            $reserved[] = '/robots.txt';
        }
        if ($llms !== false) {
            array_push($reserved, '/llms.txt', ...($llms['full'] ? ['/llms-full.txt'] : []));
        }
        if ($options['markdown']) {
            $reserved[] = '*.md';
        }
        if ($options['sitemap']) {
            array_push($reserved, '/sitemap.xml', '/sitemap');
        }
        $r->reservePaths(...$reserved);

        // ── IndexNow ──────────────────────────────────────────────────────
        if ($options['indexnow'] !== false) {
            $this->registerIndexNow($r, $text);
        }

        // `Accept: text/markdown` on a page URL ⇒ its Markdown version.
        $r->middleware(
            function (ServerRequestInterface $request, $handler) use ($r): ResponseInterface {
                if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
                    return $handler->handle($request);
                }
                $path = rawurldecode($request->getUri()->getPath());
                if (!Markdown::prefersMarkdown($request->getHeaderLine('Accept'))) {
                    // The HTML answer of a page URL varies by Accept as well, or a
                    // shared cache could hand a browser the Markdown one stored for
                    // a crawler. (By the answer's type: negotiable() is not free.)
                    $response = $handler->handle($request);
                    $type     = $response->getHeaderLine('Content-Type');
                    return ($type === '' || str_starts_with($type, 'text/html')) && !str_contains(basename($path), '.')
                        ? $response->withAddedHeader('Vary', 'Accept')
                        : $response;
                }
                if (!self::negotiable($r->container(), $path)) {
                    return $handler->handle($request);
                }
                $response = $r->get(Markdown::class)->serve($request, new \Slim\Psr7\Response(), $path, true);
                return $response ?? $handler->handle($request)->withAddedHeader('Vary', 'Accept');
            },
            fn (): bool => $options['markdown'],
        );

        // ── Console ───────────────────────────────────────────────────────
        $r->command('seo:robots', function () use ($r): int {
            echo $r->get(Robots::class)->text();
            return 0;
        }, 'Print the effective robots.txt');
        $r->command('seo:sitemap', function () use ($r): int {
            echo $r->get(Sitemap::class)->xml();
            return 0;
        }, 'Print sitemap.xml');
        $r->command('seo:llms', function (array $args) use ($r, $llms): int {
            if ($llms === false) {
                fwrite(STDERR, "llms.txt is off ('llms' => false).\n");
                return 1;
            }
            $lang = '';
            foreach ($args as $arg) {
                if (str_starts_with($arg, '--lang=')) {
                    $lang = substr($arg, 7);
                }
            }
            $service = $r->get(Llms::class);
            if ($lang !== '' && !$r->get(Languages::class)->has($lang)) {
                fwrite(STDERR, "Unknown language '{$lang}'.\n");
                return 1;
            }
            if ($lang !== '') {
                $r->get(Languages::class)->setCurrent($lang);
            }
            $lang = $lang === '' ? '' : ($service->languageFor($lang) ?? $lang);
            echo in_array('--full', $args, true) ? $service->full($lang) : $service->text($lang);
            return 0;
        }, 'Print llms.txt (--full: llms-full.txt, --lang=<code>: one language)');

        $r->translations([
            'en' => require __DIR__ . '/lang/en.php',
            'cs' => require __DIR__ . '/lang/cs.php',
        ]);
    }

    /**
     * IndexNow: the key file route, event listeners, the delete snapshot
     * and `seo:indexnow`.
     */
    private function registerIndexNow(Registrar $r, \Closure $text): void
    {
        // `/{key}.txt` — only the real key answers; any other *.txt stays a 404.
        $key = fn (): ?string => IndexNow::keyFor($r->get('config'));
        $r->publicRoutes(function ($app) use ($key, $text) {
            if (($k = $key()) !== null) {
                $app->get('/' . $k . '.txt', fn ($request, $response) => $text($response, $k, 'text/plain; charset=utf-8'));
            }
        });
        $r->reservePaths(fn () => ($k = $key()) === null ? null : '/' . $k . '.txt');

        foreach (['page.saved', 'page.moved', 'page.deleted', 'page.translation.deleted', 'visibility.changed'] as $event) {
            $r->on($event, fn (array $payload, string $name) => $r->get(IndexNow::class)->onEvent($payload, $name));
        }

        // A deleted page is gone when `page.deleted` fires: note its URLs first.
        $r->middleware(function (ServerRequestInterface $request, $handler) use ($r): ResponseInterface {
            if ($request->getMethod() === 'POST') {
                $admin = rtrim((string) ($r->get('config')['adminPath'] ?? '/admin'), '/');
                $path  = $request->getUri()->getPath();
                if (preg_match('#^' . preg_quote($admin, '#') . '/pages/(.+)/delete$#', $path, $m)) {
                    $page = rawurldecode($m[1]);
                    $lang = (string) ($request->getQueryParams()['lang'] ?? '');
                    $languages = $r->get(Languages::class);
                    $lang = $languages->has($lang) && !$languages->isDefault($lang) ? $lang : null;
                    $r->get(IndexNow::class)->snapshot($page === '~' ? '/' : '/' . ltrim($page, '/'), $lang);
                }
            }
            return $handler->handle($request);
        });

        $r->command('seo:indexnow', function (array $args) use ($r): int {
            $indexNow = $r->get(IndexNow::class);
            $dryRun   = in_array('--dry-run', $args, true);
            $paths    = array_values(array_filter($args, fn (string $a) => !str_starts_with($a, '--')));
            if (in_array('--all', $args, true)) {
                $urls = array_column($r->get(Sitemap::class)->entries(), 'loc');
            } elseif ($paths !== []) {
                $urls = self::indexNowUrls($r, $paths);
            } else {
                fwrite(STDERR, "Usage: seo:indexnow <path>… | --all [--dry-run]\n");
                return 1;
            }
            if ($urls === []) {
                fwrite(STDERR, "No indexable URLs.\n");
                return 1;
            }
            $blocked = $indexNow->blocked();
            if ($dryRun) {
                echo implode("\n", $urls), "\n";
                echo count($urls) . ' URL(s) would be submitted to ' . $r->get(Resolver::class)->option('indexnow')['endpoint']
                    . ($blocked !== null ? " — but nothing is sent now: {$blocked}" : '') . ".\n";
                return 0;
            }
            if ($blocked !== null) {
                fwrite(STDERR, "Not submitted: {$blocked}.\n");
                return 1;
            }
            $result = $indexNow->submit($urls);
            echo "Submitted {$result['sent']} URL(s)" . ($result['failed'] ? ", {$result['failed']} failed (see writable/logs/indexnow.log)" : '') . ".\n";
            return $result['failed'] > 0 ? 1 : 0;
        }, 'Submit pages to IndexNow (<path>… | --all, --dry-run)');
    }

    /**
     * Indexable URLs of the pages at $paths (folder or public paths, with or
     * without a language prefix): every indexable translation.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private static function indexNowUrls(Registrar $r, array $paths): array
    {
        $languages = $r->get(Languages::class);
        $pages     = $r->get(ContentRepository::class);
        $seo       = $r->get(Resolver::class);
        $urls      = [];
        foreach ($paths as $path) {
            $path = '/' . trim((string) parse_url($path, PHP_URL_PATH), '/');
            [$lang, $rest] = $languages->split($path);
            $folder = $pages->in($lang)->resolvePublicPath($rest) ?? $rest;
            foreach ($languages->enabled() ? $languages->codes() : [''] as $code) {
                $page = $pages->in($code)->find($folder);
                if ($page !== null && $seo->indexable($page)) {
                    $urls[] = $seo->url($page);
                }
            }
        }
        return array_values(array_unique($urls));
    }

    /**
     * May an `Accept: text/markdown` request for $path (language prefix
     * already stripped) get the page's Markdown? Not the admin, `/media`,
     * `/thumb`, the sign-in routes, site actions, reserved plugin paths or
     * anything with a file extension.
     */
    private static function negotiable(ContainerInterface $c, string $path): bool
    {
        $last = basename($path);
        if (str_contains($last, '.')) {
            return false;
        }
        $roots = ['/media', '/thumb', rtrim((string) ($c->get('config')['adminPath'] ?? '/admin'), '/')];
        try {
            $roots[] = $c->get(AccessPolicy::class)->loginPath();
            array_push($roots, ...$c->get(Plugins::class)->reservedPaths());
            foreach ($c->get(\Station0\Service\ActionRegistry::class)->all() as $action) {
                $roots[] = $action['path'];
            }
        } catch (\Throwable) {
        }
        foreach ($roots as $root) {
            if (is_string($root) && $root !== '' && $root !== '/' && Plugins::isReserved($path, $root)) {
                return false;
            }
        }
        return true;
    }
}
