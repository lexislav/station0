<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Log\LoggerInterface;
use Station0\Support\BodyBlocks;
use Station0\Support\FieldSchema;
use Station0\Support\Layout;
use Station0\Support\MarkdownFormat;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Resolves the per-template block configuration declared in an optional
 * manifest that sits beside each template file:
 *
 *   site/templates/<template>.twig         ← the template
 *   site/templates/<template>.blocks.yaml  ← its block manifest (optional)
 *
 * Manifest format (all keys optional):
 *
 *   label: Article        # name editors see in the admin (default: the file name)
 *   fields:               # page-level fields (same schema format as blocks)
 *     subtitle:
 *       type: text
 *       label: Subtitle
 *   blocks: false         # hide the page builder (fields-only template)
 *   allowedBlocks:        # restrict the "+ Add block" palette to these types
 *     - text
 *     - gallery
 *   defaultBlocks:        # pre-insert these into a new page of this template
 *     - gallery
 *   textBlock:            # the built-in text block's editor (≥ 0.43.1)
 *     images: true        #   image button, upload, drop and paste (default: off,
 *                         #   or the site's "textBlock" => ["images" => …])
 *     typography: false   #   render text blocks without typography (≥ 0.55)
 *   columns:              # the Layout block (0.60), offered only when
 *     allowedBlocks: [text, image]   # `allowedBlocks` lists `columns`;
 *     layouts: [1-1, 1-2, 2-1]       # see columns()
 *   list:                 # columns of the stream records panel when this is a
 *     columns: [title, category, publishedAt, status]   # stream's child template (≥ 0.50,
 *     sort: -publishedAt  #   Service\ListColumns; see listColumns())
 *   tabs:                 # editor tabs, in order (see layout())
 *     content: { label: Content, blocks: true }
 *     details: { label: Details, fields: [price, sku] }
 *
 * Per field: `tab: <id>`, `section: meta` (right column), `width: 1/2`
 * (form grid: 1/1, 1/2, 1/3, 2/3, 1/4, 3/4), `type: info` (instructions).
 *
 * This is the block-level analogue of a page's AllowedChildTemplates
 * (which restricts which *templates* a child page may use); here we restrict
 * which *block types* a page's body may contain, keyed by template.
 */
final class TemplateBlocks
{
    /**
     * Front-matter keys owned by Page itself (plus `body`). A page field may not
     * use one of these names — it would clobber the page's own metadata.
     */
    public const RESERVED_FIELD_NAMES = [
        'title', 'metatitle', 'published', 'publishedat', 'author', 'updated',
        'template', 'sort', 'allowedchildtemplates', 'group', 'body', 'slug',
        'status', 'publishat', 'expireat', 'listing', 'cascade', 'access', 'childorder', 'roles',
        'createdby', 'reviewnote', 'newlabel',
    ];

    /** Tab id kept for the plugin / SEO tab of the edit form. */
    public const SEO_TAB = 'seo';

    /** @var array<string, array{label: ?string, allowed: list<string>, default: list<string>, fields: list<array<string, mixed>>, builder: bool, tabs: mixed, textImages: ?bool, textFormat: ?string, textTools: list<string>|null, textTypography: ?bool, list: ?array<string, mixed>, columns: array{enabled: bool, allowed: list<string>, layouts: list<string>}}> */
    private array $resolved = [];

    /** @var array<string, string> template ⇒ parse error of its manifest */
    private array $unreadable = [];

    public function __construct(
        private readonly string $templatesPath,
        private readonly BlockRegistry $blocks,
        private readonly bool $textImages = false,
        private readonly string $textFormat = MarkdownFormat::FULL,
        /** @var list<string>|null */
        private readonly ?array $textTools = null,
        /** Typography in text blocks (config `textBlock.typography`, 0.55). */
        private readonly bool $textTypography = true,
        /** @var array<string, string> lower-cased keys of plugin page fields ⇒ plugin (Plugins::pageFieldKeys()) */
        private readonly array $pluginKeys = [],
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * The name editors see for $template in the admin: `label:` of its
     * manifest, else the template name itself. Stored values, URLs and
     * posted forms always carry the name.
     */
    public function label(string $template): string
    {
        return $this->resolve($template)['label'] ?? $template;
    }

    /**
     * The text block's editor on pages of $template: `format` (MarkdownFormat,
     * default full), `tools` (the toolbar buttons, null = every one of the
     * format) and `images` (textImages()). `textBlock: {format, tools}` in the
     * manifest wins over `"textBlock" => [...]` in the config, key by key.
     * The render and clean paste of text blocks follow the same set (0.48).
     *
     * `typography: false` (0.55) renders the text blocks without the site's
     * typography (config `typography`), the manifest again winning.
     *
     * @return array{format: string, tools: list<string>|null, images: bool, typography: bool}
     */
    public function textBlock(string $template): array
    {
        $r = $this->resolve($template);
        return [
            'format'     => $r['textFormat'] ?? $this->textFormat,
            'tools'      => $r['textTools'] ?? $this->textTools,
            'images'     => $r['textImages'] ?? $this->textImages,
            'typography' => $r['textTypography'] ?? $this->textTypography,
        ];
    }

    /**
     * Whether the text block's editor on pages of $template offers images
     * (button, upload, drop, paste). Off by default since 0.43.1 — pictures
     * belong in a gallery block or an image field. `textBlock: {images: true}`
     * in the manifest turns it on for the template; the site-wide default is
     * `"textBlock" => ["images" => true]` in the config. Stored images in a
     * text block are rendered either way.
     */
    public function textImages(string $template): bool
    {
        return $this->resolve($template)['textImages'] ?? $this->textImages;
    }

    /**
     * Block types a page using $template may use, in the order declared by the
     * manifest. Unknown / non-existent block names are dropped silently.
     *
     * Returns [] when the template declares no allow-list — meaning "all blocks
     * available" (the default, backward-compatible behavior). Also returns []
     * when an allow-list was declared but nothing survived filtering, so the
     * caller falls back to the full palette rather than showing an empty one.
     *
     * @return list<string>
     */
    public function allowedBlocks(string $template): array
    {
        return $this->resolve($template)['allowed'];
    }

    /**
     * The Layout block (`columns`, 0.60) on pages of $template: `enabled`
     * (the manifest's `allowedBlocks` lists `columns` — never for a template
     * without an allow-list), `allowed` = block types a column may hold
     * (`columns.allowedBlocks`, else the page palette minus `columns`; for a
     * template without an allow-list every block type) and `layouts`
     * (`columns.layouts`, else every Layout::LAYOUTS id).
     *
     * @return array{enabled: bool, allowed: list<string>, layouts: list<string>}
     */
    public function columns(string $template): array
    {
        return $this->resolve($template)['columns'];
    }

    /**
     * Ordered block types to pre-insert into a NEW page of $template.
     *
     * Returns [] when the template declares none — the caller keeps its own
     * default (a single empty text block). Dropped silently: unknown block
     * names, and any block that is not a member of the effective allow-list
     * (pre-seeded blocks must be a subset of the allowed blocks).
     *
     * @return list<string>
     */
    public function defaultBlocks(string $template): array
    {
        return $this->resolve($template)['default'];
    }

    /**
     * Page-level fields declared by the template's manifest, normalized to
     * list form (`name` injected, list `item:` → `item_fields:`).
     *
     * Dropped silently: names that are not valid front-matter keys, names
     * reserved for Page metadata ({@see RESERVED_FIELD_NAMES}), and
     * case-insensitive duplicates (front-matter keys are case-insensitive).
     *
     * @return list<array<string, mixed>>
     */
    public function fields(string $template): array
    {
        return $this->resolve($template)['fields'];
    }

    /**
     * The raw `list:` of $template's manifest (columns of a stream's records
     * panel when this template is the stream's child template), or null.
     * Normalized by `ListColumns::columns(…, 'page')`.
     *
     * @return ?array<string, mixed>
     */
    public function listColumns(string $template): ?array
    {
        return $this->resolve($template)['list'];
    }

    /**
     * Lower-cased names of $template's page fields shared by every language
     * (`translate: false`, e.g. a price or an image) — on multilingual sites
     * they are stored in the default-language file only.
     *
     * @return list<string>
     */
    public function sharedFields(string $template): array
    {
        $out = [];
        foreach ($this->fields($template) as $field) {
            if (($field['translate'] ?? true) === false) {
                $out[] = strtolower((string) $field['name']);
            }
        }
        return $out;
    }

    /**
     * Whether pages of $template use the block page builder. `blocks: false`
     * in the manifest turns it off (a fields-only template); default true.
     */
    public function builderEnabled(string $template): bool
    {
        return $this->resolve($template)['builder'];
    }

    /**
     * Where the edit form puts $template's page fields and the builder.
     *
     * `tabs`: the content tabs in manifest order (`tabs:` dict; none ⇒ one
     * `content` tab with no label of its own). Each: `id`, `label` (null ⇒
     * the admin's default), `fields` (names), `blocks` (holds the builder).
     * A field goes to `section: meta` ⇒ `meta`; else its own `tab:`, else
     * the tab whose `fields:` lists it, else the first tab. Tab id `seo`
     * puts fields on the SEO & sharing tab (`seo`). The builder sits in the
     * first tab with `blocks: true`, else the first tab. Tabs left with no
     * fields and no builder are dropped (one always stays).
     *
     * @return array{tabs: list<array{id: string, label: ?string, fields: list<string>, blocks: bool}>, meta: list<string>, seo: list<string>}
     */
    public function layout(string $template): array
    {
        $resolved = $this->resolve($template);
        return self::arrange($resolved['tabs'], $resolved['fields'], $resolved['builder']);
    }

    /**
     * The tab arrangement behind layout(), shared with collection item forms
     * (`_collection.yaml` `tabs:`; there the "builder" is the body, a tab
     * asks for it with `body: true` or `blocks: true`, and with $seoTab false
     * `seo` is an ordinary tab id).
     *
     * @param mixed $tabsDef the manifest's `tabs:` value
     * @param list<array<string, mixed>> $fields normalized field definitions
     * @return array{tabs: list<array{id: string, label: ?string, fields: list<string>, blocks: bool}>, meta: list<string>, seo: list<string>}
     */
    public static function arrange(mixed $tabsDef, array $fields, bool $builder, bool $seoTab = true): array
    {
        $tabs = [];
        foreach (is_array($tabsDef) ? $tabsDef : [] as $id => $def) {
            $id  = is_string($id) ? strtolower(trim($id)) : '';
            $def = is_array($def) ? $def : (is_string($def) ? ['label' => $def] : []);
            if (!preg_match('/^[a-z][a-z0-9_-]*$/', $id) || isset($tabs[$id])) {
                continue;
            }
            $tabs[$id] = [
                'id'     => $id,
                'label'  => is_string($def['label'] ?? null) && trim($def['label']) !== '' ? trim($def['label']) : null,
                'fields' => [],
                'blocks' => ($def['blocks'] ?? false) === true || ($def['body'] ?? false) === true,
                'lists'  => array_map('strtolower', self::stringList($def['fields'] ?? null)),
            ];
        }
        $seoListed = [];
        if ($seoTab) {
            $seoListed = $tabs[self::SEO_TAB]['lists'] ?? [];
            unset($tabs[self::SEO_TAB]);
        }
        if ($tabs === []) {
            $tabs['content'] = ['id' => 'content', 'label' => null, 'fields' => [], 'blocks' => false, 'lists' => []];
        }
        $first = array_key_first($tabs);

        $meta = [];
        $seo  = [];
        foreach ($fields as $field) {
            $name = (string) $field['name'];
            $key  = strtolower($name);
            $tab  = is_string($field['tab'] ?? null) ? strtolower(trim($field['tab'])) : null;
            if (($field['section'] ?? null) === 'meta') {
                $meta[] = $name;
                continue;
            }
            if (!$seoTab && $tab === self::SEO_TAB && !isset($tabs[$tab])) {
                $tab = null;
            }
            if ($tab === null || (($tab !== self::SEO_TAB || !$seoTab) && !isset($tabs[$tab]))) {
                $tab = in_array($key, $seoListed, true) ? self::SEO_TAB : null;
                foreach ($tabs as $id => $t) {
                    if ($tab === null && in_array($key, $t['lists'], true)) {
                        $tab = $id;
                    }
                }
            }
            if ($seoTab && $tab === self::SEO_TAB) {
                $seo[] = $name;
            } else {
                $tabs[$tab ?? $first]['fields'][] = $name;
            }
        }

        // The builder: the first tab that asks for it, else the first tab.
        $builderTab = $first;
        foreach ($tabs as $id => $t) {
            if ($t['blocks']) {
                $builderTab = $id;
                break;
            }
        }
        $out = [];
        foreach ($tabs as $id => $t) {
            $t['blocks'] = $builder && $id === $builderTab;
            unset($t['lists']);
            if ($t['fields'] !== [] || $t['blocks']) {
                $out[] = $t;
            }
        }
        if ($out === []) {
            $only = $tabs[$first];
            unset($only['lists']);
            $out[] = ['blocks' => false] + $only;
        }

        return ['tabs' => $out, 'meta' => $meta, 'seo' => $seo];
    }

    /** @return array{label: ?string, allowed: list<string>, default: list<string>, fields: list<array<string, mixed>>, builder: bool, tabs: mixed, textImages: ?bool, textFormat: ?string, textTools: list<string>|null, textTypography: ?bool, list: ?array<string, mixed>, columns: array{enabled: bool, allowed: list<string>, layouts: list<string>}} */
    private function resolve(string $template): array
    {
        if (isset($this->resolved[$template])) {
            return $this->resolved[$template];
        }

        $manifest  = $this->loadManifest($template);
        $available = $this->blocks->available();

        // Allow-list: keep declared order, drop duplicates and unknown names.
        // The core Layout block (`columns`) counts only when listed here.
        $allowed = [];
        foreach ($this->stringList($manifest['allowedBlocks'] ?? null) as $name) {
            if ((in_array($name, $available, true) || $name === BodyBlocks::COLUMNS) && !in_array($name, $allowed, true)) {
                $allowed[] = $name;
            }
        }
        if ($allowed === [BodyBlocks::COLUMNS]) {
            $allowed = [];      // a layout alone has nothing to hold
        }

        // Blocks a column may hold: `columns.allowedBlocks`, else the palette.
        $colDef  = is_array($manifest['columns'] ?? null) ? $manifest['columns'] : [];
        $colList = [];
        foreach ($this->stringList($colDef['allowedBlocks'] ?? null) as $name) {
            if (in_array($name, $available, true) && !in_array($name, $colList, true)) {
                $colList[] = $name;
            }
        }
        if ($colList === []) {
            $colList = array_values(array_filter($allowed !== [] ? $allowed : $available,
                fn (string $t): bool => $t !== BodyBlocks::COLUMNS));
        }

        // Pre-seeded blocks: keep declared order, drop unknown names, and drop
        // any not permitted by the effective allow-list. When $allowed is empty
        // the palette is unrestricted, so only the "known block" check applies.
        $default = [];
        foreach ($this->stringList($manifest['defaultBlocks'] ?? null) as $name) {
            if (!in_array($name, $available, true)) {
                continue; // unknown block type — ignore gracefully
            }
            if ($allowed !== [] && !in_array($name, $allowed, true)) {
                continue; // not a member of the allow-list — drop
            }
            $default[] = $name;
        }

        $rawFields = $manifest['fields'] ?? null;
        $fields    = [];
        $seen      = [];
        foreach (FieldSchema::normalize(is_array($rawFields) ? $rawFields : []) as $field) {
            $name = (string) $field['name'];
            $key  = strtolower($name);
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $name)
                || in_array($key, self::RESERVED_FIELD_NAMES, true)
                || isset($seen[$key])) {
                continue;
            }
            if (isset($this->pluginKeys[$key])) {
                // Both inputs would write one front-matter key.
                $this->logger?->warning(sprintf(
                    "Template '%s': page field '%s' dropped, the plugin '%s' stores its own field under this key",
                    $template, $name, $this->pluginKeys[$key],
                ));
                continue;
            }
            $seen[$key] = true;
            $fields[]   = $field;
        }

        $text  = is_array($manifest['textBlock'] ?? null) ? $manifest['textBlock'] : [];
        $label = is_string($manifest['label'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $manifest['label']) ?? '') : '';

        return $this->resolved[$template] = [
            'label'   => $label !== '' ? $label : null,
            'allowed' => $allowed,
            'default' => $default,
            'fields'  => $fields,
            'builder' => ($manifest['blocks'] ?? true) !== false,
            'tabs'    => $manifest['tabs'] ?? null,
            'textImages' => self::flag($text['images'] ?? null),
            'textFormat' => isset($text['format']) ? MarkdownFormat::normalize($text['format']) : null,
            'textTools'  => MarkdownFormat::normalizeTools($text['tools'] ?? null),
            'textTypography' => self::flag($text['typography'] ?? null),
            'list'       => is_array($manifest['list'] ?? null) ? $manifest['list'] : null,
            'columns'    => [
                'enabled' => in_array(BodyBlocks::COLUMNS, $allowed, true),
                'allowed' => $colList,
                'layouts' => Layout::filter($colDef['layouts'] ?? null),
            ],
        ];
    }

    /** true / false / null (not set) from a YAML flag — `true`, `yes`, `on`, `1`. */
    private static function flag(mixed $raw): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        return is_scalar($raw) ? filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
    }

    /**
     * Why the template's manifest cannot be read, null when it can (or there
     * is none). The template then works as without a manifest; what must know
     * its fields (`search: false`) asks here.
     */
    public function unreadable(string $template): ?string
    {
        $this->resolve($template);
        return $this->unreadable[$template] ?? null;
    }

    /** @return array<string, mixed> */
    private function loadManifest(string $template): array
    {
        if ($this->templatesPath === '' || $template === '') {
            return [];
        }
        $file = rtrim($this->templatesPath, '/') . '/' . $template . '.blocks.yaml';
        if (!is_file($file)) {
            return [];
        }
        try {
            $data = Yaml::parseFile($file);
        } catch (ParseException $e) {
            $this->unreadable[$template] = $e->getMessage();
            return [];
        }
        if ($data !== null && !is_array($data)) {
            $this->unreadable[$template] = 'not a map';
        }
        return is_array($data) ? $data : [];
    }

    /**
     * Coerce a manifest value into a clean list of non-empty strings.
     *
     * @return list<string>
     */
    private static function stringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $value) {
            if (is_string($value) && trim($value) !== '') {
                $out[] = trim($value);
            }
        }
        return $out;
    }
}
