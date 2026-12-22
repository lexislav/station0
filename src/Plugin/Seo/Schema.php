<?php

declare(strict_types=1);

namespace Station0\Plugin\Seo;

use Psr\Log\LoggerInterface;
use Station0\Service\Page;
use Station0\Support\Text;

/**
 * The page's JSON-LD: one `@graph` of linked schema.org nodes with stable
 * `@id`s — `{base}/#website`, `{base}/#organization` (or `#person`),
 * `{canonical}#webpage`, `#breadcrumb`, `#primaryimage`, `#main` — built
 * from the Resolver's answers, then extended by other plugins
 * (SchemaExtension), the template (`seo_schema` variable) and the page's own
 * `Seo_jsonld`.
 */
final class Schema
{
    /** `@type` of nested objects created by a dotted `map` path (`offers.price`). */
    private const NESTED_TYPES = [
        'offers' => 'Offer', 'location' => 'Place', 'address' => 'PostalAddress', 'geo' => 'GeoCoordinates',
        'brand' => 'Brand', 'author' => 'Person', 'performer' => 'Person', 'organizer' => 'Organization',
        'aggregateRating' => 'AggregateRating', 'review' => 'Review', 'reviewRating' => 'Rating',
        'nutrition' => 'NutritionInformation', 'contactPoint' => 'ContactPoint',
    ];

    /** Text properties of the `organization` option that may be per-language maps. */
    private const TEXT_KEYS = ['name', 'alternateName', 'legalName', 'description', 'slogan', 'disambiguatingDescription', 'jobTitle'];

    /**
     * @param \Closure(): list<SchemaExtension> $extensions other plugins that extend the graph
     */
    public function __construct(
        private readonly Resolver $seo,
        private readonly ?\Closure $extensions = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * The `<script type="application/ld+json">` of a page ('' without a graph).
     *
     * @param array<string, mixed> $context head_tags() context
     */
    public function script(Page $page, array $context = [], ?string $html = null): string
    {
        if (!$this->seo->hasStructuredData($page)) {
            return '';
        }
        $json = self::encode(['@context' => 'https://schema.org', '@graph' => $this->graph($page, $context, $html)]);
        return $json === '' ? '' : '<script type="application/ld+json">' . $json . '</script>';
    }

    /**
     * The graph's nodes, pruned of empty values.
     *
     * @param array<string, mixed> $context head_tags() context
     * @return list<array<string, mixed>>
     */
    public function graph(Page $page, array $context = [], ?string $html = null): array
    {
        $seo       = $this->seo;
        $base      = $seo->base();
        $canonical = $seo->canonical($page);
        $lang      = $seo->lang($page);
        $pageId    = $canonical . '#webpage';
        $spec      = $seo->schemaOf($page);
        $type      = $spec['type'];
        $publisher = $this->publisher($lang);
        $graph     = [];

        // ── Site ─────────────────────────────────────────────────────────
        $search = (string) $seo->option('searchUrl', '');
        $graph[] = [
            '@type'       => 'WebSite',
            '@id'         => $base . '/#website',
            'url'         => $base . '/',
            'name'        => $seo->siteName($lang),
            'description' => Text::plain($seo->pick($seo->option('description'), $lang)),
            'inLanguage'  => $seo->siteLanguages() ?: $seo->inLanguage($page),
            'publisher'   => $publisher !== null ? ['@id' => $publisher['@id']] : null,
            'potentialAction' => $search === '' ? null : [
                '@type'       => 'SearchAction',
                'target'      => ['@type' => 'EntryPoint', 'urlTemplate' => $seo->absolute(str_replace('{query}', '{search_term_string}', $search))],
                'query-input' => 'required name=search_term_string',
            ],
        ];
        if ($publisher !== null) {
            $graph[] = $publisher;
        }

        // ── Page ─────────────────────────────────────────────────────────
        $image   = $seo->image($page, $html);
        $imageId = $canonical . '#primaryimage';
        $trail   = $seo->breadcrumbs($page);
        $faq     = $seo->faq($page);
        $isPage  = in_array($type, Resolver::WEBPAGE_TYPES, true);
        $pageType = $isPage ? $type : 'WebPage';
        if ($faq !== []) {
            $pageType = $pageType === 'WebPage' ? 'FAQPage' : ($pageType === 'FAQPage' ? 'FAQPage' : [$pageType, 'FAQPage']);
        }
        $webPage = [
            '@type'       => $pageType,
            '@id'         => $pageId,
            'url'         => $canonical,
            'name'        => $seo->pageTitle($page),
            'description' => $seo->ownDescription($page),
            'inLanguage'  => $seo->inLanguage($page),
            'isPartOf'    => ['@id' => $base . '/#website'],
            'about'       => $page->urlPath === '/' && $publisher !== null ? ['@id' => $publisher['@id']] : null,
            'primaryImageOfPage' => $image === null ? null : [
                '@type'  => 'ImageObject',
                '@id'    => $imageId,
                'url'    => $image['url'],
                'contentUrl' => $image['url'],
                'width'  => $image['width'],
                'height' => $image['height'],
                'caption' => $image['alt'],
            ],
            'breadcrumb'  => $trail !== [] ? ['@id' => $canonical . '#breadcrumb'] : null,
            'mainEntity'  => $faq === [] ? null : array_map(static fn (array $q): array => [
                '@type'          => 'Question',
                'name'           => $q['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q['answer']],
            ], $faq),
        ];
        if ($seo->option('workTranslation')) {
            $webPage += $this->translationLinks($page);
        }
        if ($isPage && $spec['map'] !== []) {
            $webPage = self::mergeNode($webPage, $this->mapped($page, $spec['map']));
        }
        $graph[] = $webPage;

        if ($trail !== []) {
            $items = [];
            foreach ($trail as $i => $crumb) {
                $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $crumb['name'], 'item' => $crumb['url']];
            }
            $graph[] = ['@type' => 'BreadcrumbList', '@id' => $canonical . '#breadcrumb', 'itemListElement' => $items];
        }

        // ── Main entity (Article, Product, Event …) ──────────────────────
        if (!$isPage) {
            $graph[] = $this->mainEntity($page, $spec, $canonical, $pageId, $image, $publisher);
        }

        // ── Extensions: plugins, template, page field ────────────────────
        foreach ($this->extensions !== null ? ($this->extensions)() : [] as $extension) {
            try {
                $graph = array_values($extension->extendSchema($graph, $page, $seo, $context));
            } catch (\Throwable $e) {
                $this->logger?->error(sprintf('seo: schema extension %s failed: %s', $extension::class, $e->getMessage()));
            }
        }
        $fromTemplate = $context['vars']['seo_schema'] ?? null;
        if (is_array($fromTemplate) && $fromTemplate !== []) {
            $graph = self::merge($graph, self::relativeIds(array_is_list($fromTemplate) ? $fromTemplate : [$fromTemplate], $canonical, $base));
        }
        $custom = $seo->customJsonLd($page);
        if ($custom !== null) {
            $graph = self::merge($graph, self::relativeIds($custom, $canonical, $base));
        }

        return array_values(array_filter(array_map(
            static fn (mixed $node): mixed => is_array($node) ? self::prune($node) : null,
            $graph,
        ), static fn (mixed $node): bool => is_array($node) && $node !== []));
    }

    /**
     * The site's publisher from option `organization`: Organization (or a
     * subtype such as LocalBusiness / Restaurant) or Person; null when the
     * option is false or there is no name.
     *
     * @return array<string, mixed>|null
     */
    private function publisher(string $lang): ?array
    {
        $o = $this->seo->option('organization');
        if ($o === false) {
            return null;
        }
        $o = is_array($o) ? $o : [];
        $type = (string) ($o['type'] ?? 'Organization');
        $person = $type === 'Person';
        $node = ['@type' => $type, '@id' => $this->seo->base() . ($person ? '/#person' : '/#organization')];
        foreach (self::TEXT_KEYS as $key) {
            if (isset($o[$key])) {
                $node[$key] = Text::plain($this->seo->pick($o[$key], $lang));
            }
        }
        $node['name'] = ($node['name'] ?? '') !== '' ? $node['name'] : $this->seo->siteName($lang);
        if ($node['name'] === '') {
            return null;
        }
        $node['url'] = $this->seo->absolute((string) ($o['url'] ?? '/'));
        foreach (['logo', 'image'] as $key) {
            if (!is_string($o[$key] ?? null) || ($asset = $this->seo->asset($this->seo->pick($o[$key], $lang))) === null) {
                continue;
            }
            $node[$key] = [
                '@type'  => 'ImageObject',
                '@id'    => $this->seo->base() . '/#' . $key,
                'url'    => $asset['url'],
                'contentUrl' => $asset['url'],
                'width'  => $asset['width'],
                'height' => $asset['height'],
                'caption' => $node['name'],
            ];
        }
        if ($person && isset($node['logo'])) {
            $node['image'] ??= $node['logo'];   // a Person has no logo
            unset($node['logo']);
        }
        if (is_array($o['address'] ?? null)) {
            $node['address'] = ['@type' => 'PostalAddress'] + $o['address'];
        } elseif (is_string($o['address'] ?? null)) {
            $node['address'] = $o['address'];
        }
        if (is_array($o['geo'] ?? null)) {
            $node['geo'] = ['@type' => 'GeoCoordinates'] + $o['geo'];
        }
        $node['sameAs'] = $this->seo->option('social') ?: null;
        // Everything else (email, telephone, openingHours, priceRange, vatID …) as given.
        foreach ($o as $key => $value) {
            if (!array_key_exists($key, $node) && !in_array($key, ['type', 'logo', 'image', 'url'], true)) {
                $node[$key] = $value;
            }
        }
        return $node;
    }

    /**
     * The template's own entity (`schema` option): name, url, description,
     * image, the mapped properties; Article types add headline, dates,
     * author and publisher.
     *
     * @param array{type: string, image: ?string, author: string|false|null, map: array<string, mixed>} $spec
     * @param array{url: string, width: ?int, height: ?int, type: ?string, alt: string}|null $shareImage
     * @param array<string, mixed>|null $publisher
     * @return array<string, mixed>
     */
    private function mainEntity(Page $page, array $spec, string $canonical, string $pageId, ?array $shareImage, ?array $publisher): array
    {
        $seo   = $this->seo;
        $image = null;
        if ($spec['image'] !== null) {
            $src   = $seo->templateFields($page)[$spec['image']] ?? null;
            $image = is_string($src) ? $seo->imageOf($src) : null;
        }
        $image ??= $shareImage;
        $node = [
            '@type'            => $spec['type'],
            '@id'              => $canonical . '#main',
            'mainEntityOfPage' => ['@id' => $pageId],
            'name'             => $seo->pageTitle($page),
            'url'              => $canonical,
            'description'      => $seo->ownDescription($page),
            'image'            => $image['url'] ?? null,
        ];
        if (in_array($spec['type'], Resolver::ARTICLE_TYPES, true)) {
            $node['headline']      = mb_substr($seo->pageTitle($page), 0, 110);
            $node['inLanguage']    = $seo->inLanguage($page);
            $node['datePublished'] = $seo->published($page);
            $node['dateModified']  = $seo->modified($page);
            $node['author']        = $seo->author($page, $spec['author']);
            $node['publisher']     = $publisher !== null ? ['@id' => $publisher['@id']] : null;
            $node['isPartOf']      = ['@id' => $pageId];
        } elseif ($spec['author'] !== null && $spec['author'] !== false) {
            $node['author'] = $seo->author($page, $spec['author']);
        }
        return self::mergeNode($node, $this->mapped($page, $spec['map']));
    }

    /**
     * `map` of dotted properties ⇒ sources. A source is a template page field
     * or a front-matter key of the page (its value), `@title`, `@summary`,
     * `@published`, `@modified`, `@url`, or else a literal value.
     *
     * @param array<string, mixed> $map
     * @return array<string, mixed>
     */
    private function mapped(Page $page, array $map): array
    {
        $fields = $this->seo->templateFields($page);
        $out    = [];
        foreach ($map as $path => $source) {
            $value = $this->source($page, $fields, $source);
            $last  = substr((string) strrchr('.' . $path, '.'), 1);
            if (is_string($value)) {
                // A date with a time ⇒ ISO 8601 with the site's timezone; a bare date stays.
                if (preg_match('/(Date|Time)$|^valid(From|Through)$/', $last) && preg_match('/\d{1,2}:\d{2}/', $value)
                    && ($iso = Head::iso($value)) !== null) {
                    $value = $iso;
                } elseif (str_starts_with($value, '/media/')) {
                    $value = $this->seo->absolute($value);
                }
            }
            $ref = &$out;
            $parts = explode('.', (string) $path);
            foreach ($parts as $i => $part) {
                if ($i === count($parts) - 1) {
                    $ref[$part] = $value;
                    break;
                }
                if (!isset($ref[$part]) || !is_array($ref[$part])) {
                    $ref[$part] = isset(self::NESTED_TYPES[$part]) ? ['@type' => self::NESTED_TYPES[$part]] : [];
                }
                $ref = &$ref[$part];
            }
            unset($ref);
        }
        return $out;
    }

    /** @param array<string, mixed> $fields */
    private function source(Page $page, array $fields, mixed $source): mixed
    {
        if (!is_string($source)) {
            return $source;
        }
        switch ($source) {
            case '@title':     return $this->seo->pageTitle($page);
            case '@summary':   return $this->seo->ownDescription($page);
            case '@published': return $this->seo->published($page);
            case '@modified':  return $this->seo->modified($page);
            case '@url':       return $this->seo->canonical($page);
        }
        if (array_key_exists($source, $fields)) {
            // A `markdown` field: its text, not HTML.
            return $fields[$source] instanceof \Station0\Support\RichText ? $fields[$source]->text() : $fields[$source];
        }
        $key = strtolower($source);
        if (array_key_exists($key, $page->extra)) {
            return $page->extra[$key];
        }
        return $source;
    }

    /** @return array<string, mixed> `workTranslation` / `translationOfWork` between language versions. */
    private function translationLinks(Page $page): array
    {
        $translations = $this->seo->translations($page);
        $lang         = $this->seo->lang($page);
        $default      = array_key_first($translations);
        if (count($translations) < 2 || !isset($translations[$lang])) {
            return [];
        }
        $id = fn (Page $p): array => ['@id' => $this->seo->canonical($p) . '#webpage'];
        if ($lang === $default) {
            return ['workTranslation' => array_values(array_map($id, array_diff_key($translations, [$lang => true])))];
        }
        return ['translationOfWork' => $id($translations[$default])];
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * Parse a `Seo_jsonld` value: an object, a list of objects or a
     * document with `@graph`. `@context` is dropped (the graph has its own).
     *
     * @return array{nodes: list<array<string, mixed>>|null, error: ?string}
     */
    public static function parseCustom(string $json): array
    {
        $json = trim($json);
        if ($json === '') {
            return ['nodes' => null, 'error' => null];
        }
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return ['nodes' => null, 'error' => 'invalid JSON: ' . $e->getMessage()];
        }
        if (!is_array($data) || $data === []) {
            return ['nodes' => null, 'error' => 'expected a JSON object or a list of objects'];
        }
        if (!array_is_list($data)) {
            $data = isset($data['@graph']) && is_array($data['@graph']) ? $data['@graph'] : [$data];
        }
        $nodes = [];
        foreach ($data as $node) {
            if (!is_array($node) || ($node !== [] && array_is_list($node)) || (!isset($node['@type']) && !isset($node['@id']))) {
                return ['nodes' => null, 'error' => 'every node needs an "@type" or "@id"'];
            }
            unset($node['@context']);
            $nodes[] = $node;
        }
        return ['nodes' => $nodes, 'error' => null];
    }

    /**
     * Add nodes to a graph: a node whose `@id` is already there is merged
     * into it (its properties win), others are appended.
     *
     * @param list<array<string, mixed>> $graph
     * @param list<mixed> $nodes
     * @return list<array<string, mixed>>
     */
    public static function merge(array $graph, array $nodes): array
    {
        foreach ($nodes as $node) {
            if (!is_array($node) || $node === []) {
                continue;
            }
            $id = $node['@id'] ?? null;
            foreach ($graph as $i => $existing) {
                if ($id !== null && ($existing['@id'] ?? null) === $id) {
                    $graph[$i] = self::mergeNode($existing, $node);
                    continue 2;
                }
            }
            $graph[] = $node;
        }
        return $graph;
    }

    /**
     * Recursive merge of node properties: objects merge, anything else
     * (strings, lists) is replaced.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array<string, mixed>
     */
    private static function mergeNode(array $a, array $b): array
    {
        foreach ($b as $key => $value) {
            $a[$key] = is_array($value) && !array_is_list($value) && is_array($a[$key] ?? null) && !array_is_list($a[$key])
                ? self::mergeNode($a[$key], $value)
                : $value;
        }
        return $a;
    }

    /**
     * `@id`s written relative to the page: `#faq` ⇒ `{canonical}#faq`,
     * `/#organization` ⇒ `{base}/#organization`.
     */
    private static function relativeIds(mixed $value, string $canonical, string $base): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $v) {
            if ($key === '@id' && is_string($v)) {
                $value[$key] = str_starts_with($v, '#') ? $canonical . $v : (str_starts_with($v, '/#') ? $base . $v : $v);
            } else {
                $value[$key] = self::relativeIds($v, $canonical, $base);
            }
        }
        return $value;
    }

    /** Drop null, '' and [] values, recursively (lists are re-indexed). */
    public static function prune(array $value): array
    {
        $list = array_is_list($value);
        foreach ($value as $key => $v) {
            if (is_array($v)) {
                $v = self::prune($v);
            } elseif (is_string($v)) {
                $v = trim($v);
            }
            if ($v === null || $v === '' || $v === []) {
                unset($value[$key]);
            } else {
                $value[$key] = $v;
            }
        }
        return $list ? array_values($value) : $value;
    }

    /** JSON safe inside `<script>`: `<`, `>` escaped, so no `</script>` can appear. */
    public static function encode(array $data): string
    {
        $json = json_encode(
            $data,
            JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        return $json === false ? '' : $json;
    }
}
