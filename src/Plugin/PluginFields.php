<?php

declare(strict_types=1);

namespace Station0\Plugin;

use Psr\Log\LoggerInterface;
use Station0\Service\MediaService;
use Station0\Service\Page;
use Station0\Service\PageFields;
use Station0\Support\LazyOptions;

/**
 * Page fields declared by plugins (Registrar::pageFields()): sections inside
 * the page edit form whose values are saved with the page.
 *
 * Each value is stored in front matter under the plugin's prefix — field
 * `description` of plugin `seo` is `Seo_description` on disk and
 * `seo_description` in Page::$extra — so it never clashes with a template's
 * page fields or with page metadata. Typing and sanitizing are PageFields'
 * (same field types as template fields).
 */
final class PluginFields
{
    /** @var list<array{plugin: string, target: string, id: string, label: string, fields: list<array<string, mixed>>, role: ?string, placement: string}>|null */
    private ?array $sections = null;

    /**
     * @param ?\Closure(string $role): bool $can current admin user has the role (null = no checks)
     * @param ?\Closure(string $key): ?string $translate admin string for a label key (section and field labels may be keys)
     */
    public function __construct(
        private readonly Plugins $plugins,
        private readonly PageFields $pageFields,
        private readonly MediaService $media,
        private readonly ?\Closure $can = null,
        private readonly ?\Closure $translate = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /** Front-matter key prefix of a plugin's fields: `seo` ⇒ `seo_`, `my-plugin` ⇒ `my_plugin_`. */
    public static function prefix(string $plugin): string
    {
        return str_replace('-', '_', $plugin) . '_';
    }

    /**
     * Sections for the edit form of $page (a new page has urlPath '': it only
     * matches `page` and `page@template` targets) that the current user may
     * see; on a translation only the translatable fields (sections left
     * empty are dropped). Field names are the stored (prefixed) names.
     *
     * @return list<array{plugin: string, id: string, label: string, placement: string, fields: list<array<string, mixed>>}>
     */
    public function sectionsFor(Page $page, bool $translation = false): array
    {
        $out = [];
        foreach ($this->sections() as $section) {
            if (!Plugins::targets($section['target'], 'page', $page)
                || ($section['role'] !== null && $this->can !== null && !($this->can)($section['role']))) {
                continue;
            }
            $fields = $translation
                ? array_values(array_filter($section['fields'], static fn (array $f): bool => ($f['translate'] ?? true) !== false))
                : $section['fields'];
            if ($fields === []) {
                continue;
            }
            $out[] = ['plugin' => $section['plugin'], 'id' => $section['id'], 'label' => $section['label'], 'placement' => $section['placement'], 'fields' => $fields];
        }
        return $out;
    }

    /**
     * Field definitions (prefixed names) the edit form of $page shows —
     * what apply() writes.
     *
     * @return list<array<string, mixed>>
     */
    public function definitionsFor(Page $page, bool $translation = false): array
    {
        $out = [];
        foreach ($this->sectionsFor($page, $translation) as $section) {
            array_push($out, ...$section['fields']);
        }
        return $out;
    }

    /**
     * Write posted values (prefixed name ⇒ value, the edit form's `fields`
     * JSON) into $page->extra — only fields of the sections the form showed.
     *
     * @param array<string, mixed> $input
     */
    public function apply(Page $page, array $input, bool $translation = false): void
    {
        $fields = $this->definitionsFor($page, $translation);
        if ($fields === []) {
            return;
        }
        $this->pageFields->apply($page, $input, $fields);
        if ($translation) {
            return;   // an explicit `false` must override the default language
        }
        // A switch that is off (and off by default) is not written: every
        // saved page would otherwise carry a line per plugin boolean.
        foreach ($fields as $field) {
            $key = strtolower((string) $field['name']);
            if (($field['type'] ?? '') === 'boolean' && ($page->extra[$key] ?? null) === false && empty($field['default'])) {
                $page->extra[$key] = null;
            }
        }
    }

    /**
     * Typed values of a plugin's fields for $page, keyed by the plugin's own
     * field names (no prefix), whatever the section targets. A saved page
     * reports what it stores (missing ⇒ empty), an unsaved one the defaults.
     *
     * @return array<string, mixed>
     */
    public function values(string $plugin, Page $page): array
    {
        $fields = $this->fieldsOf($plugin);
        if ($fields === []) {
            return [];
        }
        return $this->unprefix($plugin, $this->pageFields->values($page, $fields));
    }

    /**
     * Like values(), with `image` / `file` references resolved to /media URLs.
     *
     * @return array<string, mixed>
     */
    public function resolved(string $plugin, Page $page): array
    {
        $fields = $this->fieldsOf($plugin);
        if ($fields === []) {
            return [];
        }
        $values = $this->pageFields->values($page, $fields);
        return $this->unprefix($plugin, $this->media->resolveFieldRefs($values, $fields, $page->urlPath));
    }

    /**
     * Stored keys of plugin fields the edit form of $page does not show the
     * user (another role's or target's section): a restore leaves them alone.
     *
     * @return list<string>
     */
    public function hiddenKeys(Page $page): array
    {
        $key  = static fn (array $f): string => strtolower((string) $f['name']);
        $all  = [];
        foreach ($this->sections() as $section) {
            array_push($all, ...array_map($key, $section['fields']));
        }
        return array_values(array_diff($all, array_map($key, $this->definitionsFor($page))));
    }

    /**
     * Stored (lower-cased) keys of every plugin field with `translate: false`:
     * a translation never stores them; they come from the default file.
     *
     * @return list<string>
     */
    public function sharedKeys(): array
    {
        $out = [];
        foreach ($this->sections() as $section) {
            foreach ($section['fields'] as $field) {
                if (($field['translate'] ?? true) === false) {
                    $out[] = strtolower((string) $field['name']);
                }
            }
        }
        return $out;
    }

    // ── Internals ────────────────────────────────────────────────────────

    /** @return list<array{plugin: string, target: string, id: string, label: string, fields: list<array<string, mixed>>, role: ?string, placement: string}> */
    private function sections(): array
    {
        if ($this->sections !== null) {
            return $this->sections;
        }
        $this->sections = [];
        foreach ($this->plugins->all('pageFields') as [$plugin, $section]) {
            $prefix = self::prefix($plugin);
            $section['fields'] = array_map(
                fn (array $f): array => ['name' => $prefix . $f['name']] + $this->prepared($f, $plugin, (string) $f['name']),
                $section['fields'],
            );
            $section['label'] = $this->label($section['label']);
            $this->sections[] = ['plugin' => $plugin] + $section;
        }
        return $this->sections;
    }

    /**
     * A field (list items too) ready for the form: label and placeholder as
     * admin strings when they are translation keys, a function supplying the
     * options wrapped so that it runs only when they are needed.
     */
    private function prepared(array $field, string $plugin, string $path): array
    {
        foreach (['label', 'placeholder'] as $key) {
            if (isset($field[$key]) && is_string($field[$key])) {
                $field[$key] = $this->label($field[$key]);
            }
        }
        if (($field['options'] ?? null) instanceof \Closure) {
            $field['options'] = new LazyOptions(
                "{$plugin}.{$path}",
                $field['options'],
                fn (string $error) => $this->logger?->error("Plugin '{$plugin}': options of the page field '{$path}' failed: {$error}"),
            );
        }
        if (isset($field['item_fields']) && is_array($field['item_fields'])) {
            $field['item_fields'] = array_map(fn (array $f): array => $this->prepared($f, $plugin, $path . '.' . ($f['name'] ?? '')), $field['item_fields']);
        }
        return $field;
    }

    private function label(string $label): string
    {
        return $this->translate !== null ? (($this->translate)($label) ?? $label) : $label;
    }

    /** @return list<array<string, mixed>> */
    private function fieldsOf(string $plugin): array
    {
        $out = [];
        foreach ($this->sections() as $section) {
            if ($section['plugin'] === $plugin) {
                array_push($out, ...$section['fields']);
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $values */
    private function unprefix(string $plugin, array $values): array
    {
        $prefix = self::prefix($plugin);
        $out    = [];
        foreach ($values as $name => $value) {
            $out[substr((string) $name, strlen($prefix))] = $value;
        }
        return $out;
    }
}
