<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\ByteSize;
use Station0\Support\FieldSchema;
use Station0\Support\LocalFormat;

/**
 * How large an admin upload may be, and which files it may be.
 *
 * Site-wide (`media` in site/config.php): `maxImageSize` (default 8 MB) for
 * uploads without a field (Markdown editor, paste, the page files card) and
 * image fields without their own limit, `maxSize` (default 32 MB) for other
 * files, `chunkSize` (default 8 MB, never above PHP's per-request limit) for
 * the admin's chunked uploads.
 *
 * Per field: `max_size: 45MB` and `accept: [mp4, webm]` on an `image` /
 * `file` field (block schema, page manifest, `_collection.yaml`, list
 * `item:` sub-fields). An upload names its field (`field` = `page.<name>`,
 * `block.<type>.<name>`, `item.<name>`, a list sub-field appended as
 * `.<sub>`); the rule is looked up in the schema here, never taken from the
 * request. A field that does not resolve (unknown, plugin section, block
 * type the page's template does not allow) gets the site-wide defaults.
 *
 * Rule = `{kind: 'image'|'file', max: ?int, accept: ?list<string>}`;
 * `max` null ⇒ the default for what the file turns out to be.
 */
final class UploadRules
{
    public const DEFAULT_IMAGE = 8 * 1024 * 1024;
    public const DEFAULT_FILE  = 32 * 1024 * 1024;
    public const DEFAULT_CHUNK = 8 * 1024 * 1024;
    /** Room for the multipart envelope and the other form fields of a chunk request. */
    private const CHUNK_MARGIN = 64 * 1024;
    private const MIN_CHUNK    = 256 * 1024;

    public function __construct(
        public readonly int $maxImage = self::DEFAULT_IMAGE,
        public readonly int $maxFile = self::DEFAULT_FILE,
        private readonly int $chunk = self::DEFAULT_CHUNK,
        private readonly ?TemplateBlocks $templates = null,
        private readonly ?BlockRegistry $blocks = null,
        private readonly ?CollectionRepository $collections = null,
        /** PHP's per-request limit; null = read from ini (tests pass one). */
        private readonly ?int $phpLimit = null,
        /** `maxLabel` of the admin forms, in the admin's language. */
        private readonly LocalFormat $format = new LocalFormat(),
    ) {}

    /** @param array<string, mixed> $config site config (`media` key) */
    public static function fromConfig(
        array $config,
        ?TemplateBlocks $templates = null,
        ?BlockRegistry $blocks = null,
        ?CollectionRepository $collections = null,
        LocalFormat $format = new LocalFormat(),
    ): self {
        $media = is_array($config['media'] ?? null) ? $config['media'] : [];
        // Shrinking on (0.51) ⇒ camera photos may come in larger: the stored
        // copy ends up small. An explicit `maxImageSize` always wins.
        $image = ImageShrink::settings($media['shrink'] ?? null) !== null ? ImageShrink::UPLOAD_CAP : self::DEFAULT_IMAGE;
        return new self(
            ByteSize::parse($media['maxImageSize'] ?? null) ?? $image,
            ByteSize::parse($media['maxSize'] ?? null) ?? self::DEFAULT_FILE,
            ByteSize::parse($media['chunkSize'] ?? null) ?? self::DEFAULT_CHUNK,
            $templates,
            $blocks,
            $collections,
            format: $format,
        );
    }

    /** PHP's per-request upload limit (min of upload_max_filesize, post_max_size); null = none. */
    public function phpLimit(): ?int
    {
        return $this->phpLimit ?? ByteSize::phpUploadLimit();
    }

    /**
     * Bytes per chunk the admin sends: the configured size, but never more
     * than one request may carry to PHP (minus room for the other fields).
     */
    public function chunkSize(): int
    {
        $size = $this->chunk;
        $php  = $this->phpLimit();
        if ($php !== null) {
            $size = min($size, $php - self::CHUNK_MARGIN);
        }
        return max(self::MIN_CHUNK, $size);
    }

    /**
     * The largest file an upload under $rule may start with — the size check
     * before the first chunk, when the file has not been sniffed yet.
     */
    public function ceilingFor(?array $rule): int
    {
        return $rule['max'] ?? (($rule['kind'] ?? 'file') === 'image' ? $this->maxImage : max($this->maxImage, $this->maxFile));
    }

    /**
     * The rule of one schema field: `kind`, own `max` (`max_size`), `accept`
     * (allowed extensions, lower case, without dots; `jpeg` ⇒ `jpg`). Null
     * for fields that take no upload.
     *
     * @param array<string, mixed> $field
     * @return array{kind: string, max: ?int, accept: ?list<string>}|null
     */
    public static function ruleOf(array $field): ?array
    {
        $type = $field['type'] ?? null;
        if ($type !== 'image' && $type !== 'file') {
            return null;
        }
        $allowed = $type === 'image'
            ? array_keys(MediaService::ALLOWED_EXT)
            : array_merge(array_keys(MediaService::ALLOWED_EXT), array_keys(MediaService::DOCUMENT_EXT));
        $accept = null;
        if (isset($field['accept'])) {
            $raw  = is_array($field['accept']) ? $field['accept'] : preg_split('/[\s,;|]+/', (string) $field['accept']);
            $list = [];
            foreach ($raw ?: [] as $ext) {
                $ext = self::normalizeExt((string) $ext);
                if ($ext !== '' && in_array($ext, $allowed, true) && !in_array($ext, $list, true)) {
                    $list[] = $ext;
                }
            }
            // Nothing usable left (typos, forbidden types) ⇒ no own restriction.
            $accept = $list !== [] ? $list : null;
        }
        $rule = [
            'kind'   => $type,
            'max'    => ByteSize::parse($field['max_size'] ?? null),
            'accept' => $accept,
        ];
        // Image shrinking per field (0.51): the raw `shrink:` value, read by
        // ImageShrink::settings() (false = keep originals, a map = own box).
        if ($type === 'image' && array_key_exists('shrink', $field)) {
            $rule['shrink'] = $field['shrink'];
        }
        return $rule;
    }

    /** `.JPEG` ⇒ `jpg`: how accept lists and stored extensions are compared. */
    public static function normalizeExt(string $ext): string
    {
        $ext = strtolower(ltrim(trim($ext), '.'));
        return $ext === 'jpeg' ? 'jpg' : $ext;
    }

    /**
     * The rule of an upload into $page for the field id $field
     * (`page.hero`, `page.features.icon`, `block.gallery.images.src`).
     *
     * @return array{kind: string, max: ?int, accept: ?list<string>}|null
     */
    public function forPage(Page $page, string $field): ?array
    {
        $parts = explode('.', $field);
        $scope = array_shift($parts);
        if ($this->templates === null || $parts === []) {
            return null;
        }
        if ($scope === 'page') {
            return self::find($this->templates->fields($page->template), $parts);
        }
        if ($scope === 'block' && $this->blocks !== null && count($parts) >= 2) {
            $type = array_shift($parts);
            if (!$this->templates->builderEnabled($page->template)) {
                return null;
            }
            $allowed = $this->templates->allowedBlocks($page->template);
            // A type allowed only in Layout columns (0.60) takes uploads too.
            $columns = $this->templates->columns($page->template);
            if ($allowed !== [] && !in_array($type, $allowed, true)
                && !($columns['enabled'] && in_array($type, $columns['allowed'], true))) {
                return null;
            }
            $schema = $this->blocks->schema($type);
            return $schema === null ? null : self::find(FieldSchema::normalize((array) ($schema['fields'] ?? [])), $parts);
        }
        return null;
    }

    /**
     * The rule of an upload into an item of $collection for `item.<name>`
     * (`item.<list>.<sub>`).
     *
     * @return array{kind: string, max: ?int, accept: ?list<string>}|null
     */
    public function forCollection(string $collection, string $field): ?array
    {
        $parts = explode('.', $field);
        if ($this->collections === null || array_shift($parts) !== 'item' || $parts === []) {
            return null;
        }
        return self::find(FieldSchema::normalize((array) ($this->collections->schema($collection)['fields'] ?? [])), $parts);
    }

    /**
     * What the admin form shows and the browser checks for a field (or, with
     * null, for uploads without one): `max` bytes, `maxLabel`, `accept`
     * (extensions, null = the field type's own), `acceptAttr` (the
     * `<input accept>` value).
     *
     * @param array<string, mixed>|null $field
     * @return array{kind: string, max: int, maxLabel: string, own: bool, accept: ?list<string>, acceptAttr: string}
     */
    public function display(?array $field): array
    {
        $rule = $field === null ? null : self::ruleOf($field);
        $kind = $rule['kind'] ?? 'file';
        $max  = $rule['max'] ?? ($kind === 'image' ? $this->maxImage : $this->maxFile);
        if ($rule !== null && $rule['accept'] !== null) {
            $attr = implode(',', array_map(static fn (string $e): string => '.' . $e . ($e === 'jpg' ? ',.jpeg' : ''), $rule['accept']));
        } elseif ($kind === 'image') {
            $attr = 'image/*,.svg';
        } else {
            $attr = implode(',', array_map(static fn (string $e): string => '.' . $e, array_keys(MediaService::DOCUMENT_EXT)));
        }
        return [
            'kind'       => $kind,
            'max'        => $max,
            'maxLabel'   => $this->format->size($max),
            'own'        => ($rule['max'] ?? null) !== null,
            'accept'     => $rule['accept'] ?? null,
            'acceptAttr' => $attr,
        ];
    }

    /**
     * $fields with an `upload` key (= display()) on every image / file field
     * and list sub-field — the JSON the admin builds new list rows from.
     *
     * @param list<array<string, mixed>> $fields
     * @return list<array<string, mixed>>
     */
    public function annotate(array $fields): array
    {
        foreach ($fields as $i => $field) {
            if (!is_array($field)) {
                continue;
            }
            if (self::ruleOf($field) !== null) {
                $fields[$i]['upload'] = $this->display($field);
            } elseif (is_array($field['item_fields'] ?? null)) {
                $fields[$i]['item_fields'] = $this->annotate($field['item_fields']);
            }
        }
        return $fields;
    }

    /**
     * Settings for admin/assets/upload.js.
     *
     * @return array{chunkSize: int, maxImage: int, maxFile: int, phpLimit: ?int}
     */
    public function clientConfig(): array
    {
        return [
            'chunkSize' => $this->chunkSize(),
            'maxImage'  => $this->maxImage,
            'maxFile'   => $this->maxFile,
            'phpLimit'  => $this->phpLimit(),
        ];
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param list<string>                $path
     */
    private static function find(array $fields, array $path): ?array
    {
        $name = array_shift($path);
        foreach ($fields as $field) {
            if (!is_array($field) || strcasecmp((string) ($field['name'] ?? ''), (string) $name) !== 0) {
                continue;
            }
            if ($path === []) {
                return self::ruleOf($field);
            }
            if (($field['type'] ?? null) === 'list' && is_array($field['item_fields'] ?? null) && count($path) === 1) {
                return self::find($field['item_fields'], $path);
            }
            return null;
        }
        return null;
    }
}
