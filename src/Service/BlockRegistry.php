<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Log\LoggerInterface;
use Station0\Support\FieldSchema;
use Slim\Views\Twig;
use Symfony\Component\Yaml\Yaml;

final class BlockRegistry
{
    /** @var array<string, array<string, mixed>|null> */
    private array $schemas = [];

    public function __construct(
        private readonly string $blocksPath,
        private readonly Twig $twig,
        private readonly ?LoggerInterface $logger = null,
        /** Show the exception message in the error comment (config `debug`). */
        private readonly bool $debug = false,
    ) {}

    /** @return string[] */
    public function available(): array
    {
        $files = glob($this->blocksPath . '/*/schema.yaml') ?: [];
        // `columns` is the core Layout block (0.60): never a site palette entry.
        return array_values(array_filter(
            array_map(fn (string $f) => basename(dirname($f)), $files),
            fn (string $type): bool => $type !== \Station0\Support\BodyBlocks::COLUMNS,
        ));
    }

    /** @return array<string, mixed>|null */
    public function schema(string $type): ?array
    {
        if (!array_key_exists($type, $this->schemas)) {
            $file = $this->blocksPath . '/' . $type . '/schema.yaml';
            $this->schemas[$type] = file_exists($file) ? Yaml::parseFile($file) : null;
        }
        return $this->schemas[$type];
    }

    /**
     * Short hash of every block schema's name + mtime: part of the page render
     * cache key, so a schema switch that changes the output (a markdown
     * field's `format:` / `tools:` / `typography:`) is seen without a
     * cache:clear. One glob + stat per render.
     */
    public function signature(): string
    {
        if ($this->signature === null) {
            $parts = [];
            foreach (glob($this->blocksPath . '/*/schema.yaml') ?: [] as $file) {
                $parts[] = basename(dirname($file)) . '@' . (int) @filemtime($file);
            }
            // Template manifests decide what a Layout block's columns render
            // (`columns.allowedBlocks`), the site's columns template its markup.
            foreach (glob(dirname($this->blocksPath) . '/*.blocks.yaml') ?: [] as $file) {
                $parts[] = basename($file) . '@' . (int) @filemtime($file);
            }
            $columns = $this->blocksPath . '/columns/template.twig';
            if (is_file($columns)) {
                $parts[] = 'columns.twig@' . (int) @filemtime($columns);
            }
            $this->signature = $parts === [] ? '' : substr(sha1(implode('|', $parts)), 0, 8);
        }
        return $this->signature;
    }

    private ?string $signature = null;

    public function exists(string $type): bool
    {
        return file_exists($this->blocksPath . '/' . $type . '/template.twig');
    }

    /**
     * A broken block template must not take the page down: it renders as an
     * HTML comment and the error goes to the log.
     *
     * $pagePath (the page's URL path) is passed to the template as `page_path`,
     * which the `markdown` filter uses to resolve page-local images.
     *
     * $container (0.60): a block in a Layout column gets Twig var `container`
     * = {type: 'columns', layout: '1-2', column: 2, fraction: 0.667, count};
     * null at top level. $extra = more variables (the columns template's
     * `columns` / `layout`).
     *
     * The Layout block itself renders the site's
     * `blocks/columns/template.twig`, else the core default
     * `@station0/blocks/columns.twig` (bare markup, no CSS).
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $container
     * @param array<string, mixed> $extra
     */
    public function render(string $type, array $data, ?string $pagePath = null, ?array $container = null, array $extra = []): string
    {
        try {
            $template = $type === \Station0\Support\BodyBlocks::COLUMNS && !$this->exists($type)
                ? '@station0/blocks/columns.twig'
                : 'blocks/' . $type . '/template.twig';
            return $this->twig->fetch($template, [
                'block'     => $data,
                'page_path' => $pagePath,
                'container' => $container,
            ] + $extra);
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf(
                "Block '%s' render error%s: %s",
                $type,
                $pagePath !== null ? ' on ' . $pagePath : '',
                $e->getMessage(),
            ), ['exception' => $e]);
            $detail = $this->debug
                // `--` would end the comment early.
                ? ': ' . str_replace('--', '- -', htmlspecialchars($e->getMessage()))
                : '';
            return '<!-- block:' . htmlspecialchars($type) . ' render error' . $detail . ' -->';
        }
    }

    /**
     * Generates a starter YAML snippet for inserting a block into content,
     * including the opening/closing ::: markers.
     */
    public function snippet(string $type): string
    {
        $schema = $this->schema($type);
        $yaml   = $schema !== null ? $this->buildSnippetYaml($schema['fields'] ?? [], 0) : '';
        return ':::' . $type . "\n" . $yaml . ':::';
    }

    /**
     * Build a block-data array for $type populated with its schema's default
     * field values — the same starting structure a freshly added block of this
     * type has in the editor. Used to pre-seed new pages with default blocks.
     *
     * Reuses the per-field default resolution shared with {@see snippet()}, so
     * a seeded block matches a manually added one of the same type.
     *
     * @return array<string, mixed>
     */
    public function defaults(string $type): array
    {
        $block  = ['type' => $type];
        $schema = $this->schema($type);
        foreach (($schema['fields'] ?? []) as $name => $def) {
            if (!is_string($name) || !is_array($def) || FieldSchema::isDisplay($def)) {
                continue;
            }
            $block[$name] = self::fieldDefault($def);
        }
        return $block;
    }

    /** @param list<array<string, mixed>> $fields */
    private function buildSnippetYaml(array $fields, int $depth): string
    {
        $pad = str_repeat('  ', $depth);
        $out = '';

        foreach ($fields as $field) {
            $name = $field['name'];
            $type = $field['type'] ?? 'text';

            if (FieldSchema::isDisplay($field)) {
                continue;
            }
            if ($type === 'list') {
                $out       .= $pad . $name . ":\n";
                $subFields  = $field['item_fields'] ?? [];
                if (!empty($subFields)) {
                    $first = true;
                    foreach ($subFields as $sub) {
                        $prefix = $first ? $pad . '  - ' : $pad . '    ';
                        $out   .= $prefix . $sub['name'] . ": \n";
                        $first  = false;
                    }
                } else {
                    $out .= $pad . "  - \n";
                }
            } elseif (FieldSchema::isMultiple($field)) {
                $out .= $pad . $name . ': ' . Yaml::dump(self::fieldDefault($field), 0) . "\n";
            } elseif ($type === 'boolean') {
                $out .= $pad . $name . ': ' . (self::fieldDefault($field) ? 'true' : 'false') . "\n";
            } else {
                $out .= $pad . $name . ': ' . self::fieldDefault($field) . "\n";
            }
        }

        return $out;
    }

    /**
     * Resolve a single field's default value from its schema definition.
     * The one source of truth for "what does an empty block field start as",
     * shared by {@see defaults()}, {@see buildSnippetYaml()} and page fields
     * ({@see PageFields}).
     *
     * @param  array<string, mixed> $field
     * @return mixed  string for scalars, bool for booleans, [] for lists.
     */
    public static function fieldDefault(array $field): mixed
    {
        if (FieldSchema::isMultiple($field)) {
            return FieldSchema::multiValues($field['default'] ?? []);
        }
        return match ((string) ($field['type'] ?? 'text')) {
            'list'    => [],
            'boolean' => ($field['default'] ?? false) === true
                         || ($field['default'] ?? null) === 'true',
            'select'  => FieldOptions::initialValue($field),
            default   => $field['default'] ?? '',
        };
    }
}
