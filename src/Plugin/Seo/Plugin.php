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

/**
 * Search, social and AI discoverability — bundled plugin `seo` (docs/seo.md).
 *
 *   'plugins' => ['seo' => ['canonicalBase' => 'https://example.com']],
 *
 * Head tags and a JSON-LD graph through `{{ head_tags() }}`, page fields `Seo_*` in the page
 * form, `/sitemap.xml`, `/robots.txt` with an AI crawler policy. One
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
        foreach (['indexing', 'titleTag', 'imageCrop', 'unlistedIndex', 'hreflang', 'sitemap', 'robots', 'jsonld', 'workTranslation'] as $key) {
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
        return $config;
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

        // ── Services ──────────────────────────────────────────────────────
        $r->service(Resolver::class, function (ContainerInterface $c) use ($options) {
            $config = $c->get('config');
            $env    = getenv('STATION0_NOINDEX') ?: ($_ENV['STATION0_NOINDEX'] ?? '');
            $options['siteName']      ??= (string) ($config['name'] ?? '');
            $options['canonicalBase'] = rtrim((string) ($options['canonicalBase'] ?? $config['baseUrl'] ?? ''), '/');
            $options['indexing']      = $options['indexing'] && !filter_var($env, FILTER_VALIDATE_BOOLEAN);
            $options['publicDir']     = (string) ($config['paths']['public'] ?? (($config['paths']['projectRoot'] ?? '') . '/public'));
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
        $r->service(Sitemap::class, fn (ContainerInterface $c) => new Sitemap(
            $c->get(Resolver::class),
            $c->get(ContentRepository::class),
            $c->get(Languages::class),
            $c->get(FileCache::class),
        ));
        $r->service(Robots::class, function (ContainerInterface $c) use ($options) {
            $access   = $c->get(AccessPolicy::class);
            $disallow = [rtrim((string) $c->get('config')['adminPath'], '/') . '/'];
            if (($login = $access->loginPath()) !== null) {
                $disallow[] = $login;
            }
            return new Robots($c->get(Resolver::class), [...$disallow, ...$options['disallow']], $access->mode() === AccessPolicy::MEMBERS);
        });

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
        // Admin hint: a Seo_jsonld the graph ignores (invalid JSON or nodes).
        $r->contentBadge('page', function (mixed $page) use ($r): ?array {
            if (!$page instanceof Page || trim((string) ($page->extra['seo_jsonld'] ?? '')) === '') {
                return null;
            }
            $error = $r->get(Resolver::class)->jsonLdError($page);
            return $error === null ? null : ['label' => 'JSON-LD ✕', 'title' => $error, 'tone' => 'danger'];
        }, 'admin');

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
        $r->publicRoutes(function ($app) use ($r, $options, $text) {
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
        if ($options['sitemap']) {
            array_push($reserved, '/sitemap.xml', '/sitemap');
        }
        $r->reservePaths(...$reserved);

        // ── Console ───────────────────────────────────────────────────────
        $r->command('seo:robots', function () use ($r): int {
            echo $r->get(Robots::class)->text();
            return 0;
        }, 'Print the effective robots.txt');
        $r->command('seo:sitemap', function () use ($r): int {
            echo $r->get(Sitemap::class)->xml();
            return 0;
        }, 'Print sitemap.xml');

        $r->translations([
            'en' => require __DIR__ . '/lang/en.php',
            'cs' => require __DIR__ . '/lang/cs.php',
        ]);
    }
}
