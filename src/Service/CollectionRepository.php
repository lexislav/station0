<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\AtomicFile;
use Station0\Support\BlockMerge;
use Station0\Support\FieldSchema;
use Station0\Support\FrontMatter;
use Station0\Support\Fs;
use Station0\Support\Placeholders;
use Station0\Support\Revision;
use Station0\Support\Slug;
use Station0\Support\TextState;
use Station0\Support\Visibility;
use Symfony\Component\Yaml\Yaml;

/**
 * Manages flat-file Collections — headless content stores with no public URL.
 *
 * Directory layout:
 *   site/content/collections/
 *     banners/
 *       _collection.yaml      ← optional schema + label
 *       summer-sale/
 *         item.txt            ← same Kirby front matter as Page files
 *         bg.jpg              ← page-local assets (same pattern as pages)
 *       winter-offer/
 *         item.txt
 *     shared-blocks/
 *       _collection.yaml
 *       hero-cta/
 *         item.txt
 *
 * _collection.yaml format:
 *   label: Banners
 *   fields:
 *     subtitle:
 *       type: text
 *       label: Subtitle
 *     cta_url:
 *       type: text
 *       label: CTA URL
 *     image:
 *       type: image
 *       label: Background Image
 *
 * Optional computed title (see titleSpec()):
 *   title: "{name} {surname}"           # shorthand, input: readonly
 *   title:
 *     from: "{brand} – {model}"
 *     input: editable                   # editable | readonly | hidden
 *
 * Translations (multilingual sites, see Languages): `item.en.txt` next to
 * `item.txt` holds the English text of the item. buildItem() merges it over
 * the default file for the repository's language (see in()) — translated
 * keys win, the rest falls back; SHARED_KEYS and schema fields marked
 * `translate: false` always come from item.txt. In '404' fallback mode an
 * untranslated item does not exist in that language (left out of items(),
 * null from find()).
 */
final class CollectionRepository
{
    /** Front-matter keys mapped to CollectionItem properties. */
    public const RESERVED_KEYS = ['title', 'published', 'sort', 'status', 'publishat', 'expireat', 'createdby', 'reviewnote'];

    /** Title input modes of a computed title; the first is the default. */
    public const TITLE_INPUTS = ['readonly', 'editable', 'hidden'];

    /** Keys that describe the item's place in the collection: never read from a translation. */
    public const SHARED_KEYS = ['sort', 'createdby'];

    /** Visibility keys a collection schema may claim as its own fields → their front-matter spelling. */
    private const VISIBILITY_KEYS = ['status' => 'Status', 'publishat' => 'PublishAt', 'expireat' => 'ExpireAt'];

    /** @var array<string, string> bodies read this request (file ⇒ body), shared with the in() views */
    private array $bodies = [];

    /** @var array<string, true> item files read this request (newestRead()), shared with the in() views */
    private array $readPaths = [];

    private ContentIndex $index;

    /** @var array<string, list<string>> collection → visibility keys claimed by its schema */
    private array $claimedCache = [];

    /** Fixed language of this instance (see in()); null = the request's current language. */
    private ?string $lang = null;

    /** Untranslated items serve the default text even in '404' fallback mode (admin editing). */
    private bool $forceFallback = false;

    /** @var array<string, self> */
    private array $languageViews = [];

    public function __construct(
        private readonly string $collectionsDir,
        private readonly ?Languages $languages = null,
        /** @var (\Closure(string): list<array<string, mixed>>)|null block schema fields, see BlockMerge */
        private readonly ?\Closure $blockFields = null,
        /** Shared compiled index (Bootstrap); null = an in-memory one for this repository. */
        ?ContentIndex $index = null,
        /** Previous versions (0.61); null = none kept. Shared with the in() views. */
        private readonly ?ContentHistory $history = null,
    ) {
        if (!is_dir($this->collectionsDir)) {
            @mkdir($this->collectionsDir, 0775, true);
        }
        $this->index = $index ?? new ContentIndex(null, $this->collectionsDir, $this->languages);
    }

    /**
     * The index this repository reads collections, items and their front matter
     * from. No caller in the core; kept as site API, like ContentRepository::index().
     */
    public function index(): ContentIndex
    {
        return $this->index;
    }

    /** Previous versions of the items; null when this repository keeps none. */
    public function history(): ?ContentHistory
    {
        return $this->history;
    }

    /** Do two raw files of $item in its language say the same? See ContentRepository::sameText(). */
    private function sameText(CollectionItem $item, string $lang, string $a, string $b): bool
    {
        $claimed = $this->claimedVisibilityKeys($item->collection);
        $ignore  = [...array_diff(self::RESERVED_KEYS, ['title'], $claimed), ...self::SHARED_KEYS, ...Revision::KEYS];
        $a = FrontMatter::parse($a);
        $b = FrontMatter::parse($b);
        if ($lang !== '') {
            $ignore  = [...$ignore, ...$this->sharedFields($item->collection)];
            $default = FrontMatter::parse((string) @file_get_contents($item->filePath));
            $a = $this->mergeTranslation($item->collection, $default[0], $default[1], $a);
            $b = $this->mergeTranslation($item->collection, $default[0], $default[1], $b);
        }
        return TextState::same($a[0], $a[1], $b[0], $b[1], $ignore);
    }

    // ─────────────────── Languages ───────────────────

    /**
     * This repository in a fixed language ('' = the default one). With
     * $withFallback, items without a translation are returned with the
     * default text (CollectionItem::$translated false) instead of being
     * left out — what the admin edits. Not multilingual ⇒ $this.
     */
    public function in(string $lang, bool $withFallback = false): self
    {
        if ($this->languages === null || !$this->languages->enabled()) {
            return $this;
        }
        $lang = $this->languages->has($lang) ? $lang : $this->languages->default();
        $key  = $lang . ($withFallback ? '+' : '');
        if (!isset($this->languageViews[$key])) {
            $view = clone $this;
            $view->lang          = $lang;
            $view->forceFallback = $withFallback;
            $view->languageViews = [];
            // One parse cache for every view: a write through any of them is seen by all.
            $view->bodies       = &$this->bodies;
            $view->readPaths    = &$this->readPaths;
            $view->claimedCache = &$this->claimedCache;
            $this->languageViews[$key] = $view;
        }
        return $this->languageViews[$key];
    }

    /** Language this repository reads in; '' when the site is not multilingual. */
    public function language(): string
    {
        if ($this->languages === null || !$this->languages->enabled()) {
            return '';
        }
        return $this->lang ?? $this->languages->current();
    }

    /** True when reading a non-default language. */
    private function translating(): bool
    {
        $lang = $this->language();
        return $lang !== '' && !$this->languages->isDefault($lang);
    }

    /** Untranslated items are left out in this language. */
    private function hidesUntranslated(): bool
    {
        return $this->translating() && !$this->forceFallback
            && $this->languages->fallback() === Languages::FALLBACK_404;
    }

    /**
     * Schema fields of a collection shared by all languages
     * (`translate: false`), lower-cased.
     *
     * @return list<string>
     */
    public function sharedFields(string $name): array
    {
        $out = [];
        foreach (FieldSchema::normalize($this->schema($name)['fields'] ?? []) as $field) {
            if (($field['translate'] ?? true) === false && ($field['name'] ?? '') !== '') {
                $out[] = strtolower((string) $field['name']);
            }
        }
        return $out;
    }

    // ─────────────────── Collections ───────────────────

    /**
     * Return all collection names (directory names inside collectionsDir),
     * each with its parsed _collection.yaml meta.
     *
     * @return list<array{name: string, label: string, schema: array}>
     */
    public function collections(): array
    {
        $result = [];
        foreach ($this->names() as $name) {
            $schema = $this->schema($name);
            $result[] = [
                'name'   => $name,
                'label'  => $schema['label'] ?? Slug::label($name),
                'schema' => $schema,
                'count'  => count($this->items($name, true)),
            ];
        }
        return $result;
    }

    /**
     * Collection names only — no item parsing (cheap enough for the admin nav).
     *
     * @return list<string>
     */
    public function names(): array
    {
        return $this->index->collectionNames();
    }

    public function directory(): string
    {
        return $this->collectionsDir;
    }

    /**
     * Parse _collection.yaml for a given collection.
     * Returns an empty array if the file doesn't exist or can't be parsed.
     */
    public function schema(string $name): array
    {
        return $this->index->collectionSchema(Slug::sanitize($name)) ?? [];
    }

    /** Its _collection.yaml exists but cannot be read: schema() is [] and its `roles` / `group` are unknown. */
    public function schemaUnreadable(string $name): bool
    {
        return $this->index->collectionSchemaUnreadable(Slug::sanitize($name));
    }

    /**
     * The collection's computed title, normalized from the schema's `title`
     * key: a string is the pattern (`from`) with the default input mode,
     * a dict gives `from` and `input`. No (or an empty) pattern ⇒ null, the
     * title is typed by hand as before. `fields` lists the placeholders.
     *
     * @return array{from: string, input: string, fields: list<string>}|null
     */
    public function titleSpec(string $name): ?array
    {
        $raw   = $this->schema($name)['title'] ?? null;
        $from  = is_array($raw) ? ($raw['from'] ?? null) : $raw;
        $input = is_array($raw) ? strtolower(trim((string) ($raw['input'] ?? ''))) : '';
        if (!is_string($from) || trim($from) === '') {
            return null;
        }
        return [
            'from'   => trim($from),
            'input'  => in_array($input, self::TITLE_INPUTS, true) ? $input : self::TITLE_INPUTS[0],
            'fields' => Placeholders::names($from),
        ];
    }

    /**
     * The title the collection's pattern builds from the item's fields,
     * `{slug}` and `{collection}`; null when the collection has no pattern.
     */
    public function computeTitle(CollectionItem $item): ?string
    {
        $spec = $this->titleSpec($item->collection);
        return $spec === null ? null : $this->fillTitle($spec['from'], $item->extra, $item->slug, $item->collection);
    }

    /**
     * Whether the item's title is what the pattern builds — false for a
     * title written by hand in `editable` mode (an override).
     */
    public function titleInSync(CollectionItem $item): bool
    {
        $computed = $this->computeTitle($item);
        return $computed === null || $computed === $item->title;
    }

    /**
     * Save a _collection.yaml schema definition.
     */
    public function saveSchema(string $name, array $schema): void
    {
        unset($this->claimedCache[$name]);
        AtomicFile::write($this->collectionDir($name) . '/_collection.yaml', Yaml::dump($schema, 4));
        $this->index->collectionChanged(Slug::sanitize($name));
    }

    /**
     * Create a new collection directory (with optional label). No caller in
     * the core; kept for site tasks (imports).
     */
    public function createCollection(string $name, string $label = ''): void
    {
        $name = Slug::sanitize($name);
        $dir  = $this->collectionDir($name);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
            $this->index->collectionChanged($name);
        }
        if ($label !== '') {
            $this->saveSchema($name, ['label' => $label]);
        }
    }

    // ─────────────────── Items ───────────────────

    /**
     * All items in a collection, sorted by (sort, title).
     *
     * @return list<CollectionItem>
     */
    public function items(string $name, bool $includeUnpublished = false): array
    {
        $name  = Slug::sanitize($name);
        $dir   = $this->collectionDir($name);
        $items = [];

        foreach ($this->index->itemSlugs($name) as $slug) {
            $item = $this->buildItem($name, $dir . '/' . $slug . '/item.txt');
            if ($this->hidesUntranslated() && !$item->translated) {
                continue;
            }
            if (!$includeUnpublished && !$item->isLive()) {
                continue;
            }
            $items[] = $item;
        }

        usort($items, function (CollectionItem $a, CollectionItem $b) {
            $sa = $a->sort ?? PHP_INT_MAX;
            $sb = $b->sort ?? PHP_INT_MAX;
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }
            return strcmp(strtolower($a->title), strtolower($b->title));
        });

        return $items;
    }

    /**
     * Find a single item by collection name + slug.
     */
    public function find(string $name, string $slug): ?CollectionItem
    {
        $name = Slug::sanitize($name);
        $slug = Slug::sanitize($slug);
        if (!$this->index->hasItem($name, $slug)) {
            return null;
        }
        $item = $this->buildItem($name, $this->collectionDir($name) . '/' . $slug . '/item.txt');
        return $this->hidesUntranslated() && !$item->translated ? null : $item;
    }

    /**
     * Save an item. A new item (no filePath) goes to <collection>/<slug>/item.txt
     * unless $targetFilePath says otherwise.
     *
     * @throws \RuntimeException when it cannot be written (full disk, permissions); the stored file is unchanged
     */
    public function save(CollectionItem $item, ?string $targetFilePath = null): void
    {
        // An item read in another language saves its translation file only.
        if ($item->lang !== '' && $this->languages !== null && !$this->languages->isDefault($item->lang)
            && $item->filePath !== '' && $targetFilePath === null) {
            $this->saveTranslation($item);
            return;
        }

        $filePath = $targetFilePath ?? $item->filePath;
        if (!$filePath) {
            if ($item->collection === '' || Slug::sanitize($item->slug) === '') {
                throw new \RuntimeException('No filePath for CollectionItem save.');
            }
            $filePath = $this->itemDir($item->collection, $item->slug) . '/item.txt';
        }

        $this->applyComputedTitle($item, $filePath);

        $raw    = $this->serialize($item);
        $before = $this->history?->snapshot($filePath);
        AtomicFile::write($filePath, $raw);

        $item->filePath = $filePath;
        unset($this->bodies[$filePath]);
        $this->notifyWrite($filePath);
        $this->history?->saved($filePath, '', $before, $raw, fn (string $a, string $b): bool => $this->sameText($item, '', $a, $b));
    }

    /**
     * Write the item's text in its language ($item->lang) to the translation
     * file next to item.txt: title, visibility (status + dates), body and the
     * translatable fields. Sort and `translate: false` fields stay in item.txt.
     * A computed title is built from the merged fields of that language.
     */
    public function saveTranslation(CollectionItem $item): void
    {
        if ($item->filePath === '' || $item->lang === '' || $this->languages === null
            || $this->languages->isDefault($item->lang) || !$this->languages->has($item->lang)) {
            throw new \RuntimeException('Not a translation.');
        }
        $file = Languages::translationFile($item->filePath, $item->lang);

        $this->applyComputedTitle($item, $item->filePath, $item->lang);

        $shared = array_flip([...self::SHARED_KEYS, ...$this->sharedFields($item->collection)]);
        $fields = [
            'Title'     => $item->title,
            'Status'    => $item->status,
            'Published' => $item->isPublished() ? 'true' : 'false',
            'PublishAt' => $item->publishAt,
            'ExpireAt'  => $item->expireAt,
            'ReviewNote' => $item->reviewNote,
        ];
        foreach ($this->claimedVisibilityKeys($item->collection) as $key) {
            unset($fields[self::VISIBILITY_KEYS[$key]]);
        }
        foreach ($item->extra as $k => $v) {
            if (!isset($shared[strtolower((string) $k)])) {
                $fields[ucfirst((string) $k)] = $v;
            }
        }

        // Shared block fields stay in item.txt (see BlockMerge).
        $body = $item->body;
        if ($this->blockFields !== null) {
            $body = BlockMerge::stripBody($this->readBody($item->filePath), $body, $this->blockFields);
        }

        $raw    = FrontMatter::serialize($fields, $body);
        $before = $this->history?->snapshot($file);
        AtomicFile::write($file, $raw);
        unset($this->bodies[$file]);
        $this->notifyWrite($item->filePath);
        $this->history?->saved($item->filePath, $item->lang, $before, $raw,
            fn (string $a, string $b): bool => $this->sameText($item, $item->lang, $a, $b));

        $item->translationFile = $file;
        $item->translated      = true;
        if (!in_array($item->lang, $item->translations, true)) {
            $item->translations[] = $item->lang;
        }
    }

    // ─────────────────── Pending revisions (0.57, Support\Revision) ───────────────────

    private function translationLang(CollectionItem $item): string
    {
        return $item->lang !== '' && $this->languages !== null && !$this->languages->isDefault($item->lang) ? $item->lang : '';
    }

    /** Where the revision of $item in its language is kept (`item.pending[.en].txt`). */
    public function revisionFile(CollectionItem $item): string
    {
        return Revision::fileFor($item->filePath, $this->translationLang($item));
    }

    /** The stored revision of $item in its language (see Revision::read()); null when none. */
    public function revision(CollectionItem $item): ?array
    {
        return $item->filePath === '' ? null : Revision::read($this->revisionFile($item));
    }

    /** Store the item's text (title, fields, body) as its revision; nothing live changes. */
    public function saveRevision(CollectionItem $item, string $state, ?int $by, string $base, ?string $note = null): void
    {
        if ($item->filePath === '' || !is_file($item->filePath)) {
            throw new \RuntimeException('No live item to revise.');
        }
        $shared = $this->revisionSharedKeys($item);
        $fields = ['Title' => $item->title];
        foreach ($item->extra as $k => $v) {
            if (!isset($shared[strtolower((string) $k)])) {
                $fields[ucfirst((string) $k)] = $v;
            }
        }
        Revision::write($this->revisionFile($item), $state, $by, $base, $note, $fields, $item->body);
    }

    /** The live $item with its revision laid over it (title, fields, body); null when none. */
    public function withRevision(CollectionItem $item, ?array $revision = null): ?CollectionItem
    {
        $revision ??= $this->revision($item);
        if ($revision === null) {
            return null;
        }
        $meta     = $revision['meta'];
        $shared   = $this->revisionSharedKeys($item);
        $reserved = array_diff(self::RESERVED_KEYS, $this->claimedVisibilityKeys($item->collection));
        $copy     = clone $item;
        $title    = trim((string) (is_scalar($meta['title'] ?? null) ? $meta['title'] : ''));
        $copy->title = $title !== '' ? $title : $item->title;
        $extra = [];
        foreach ($meta as $key => $value) {
            $key = (string) $key;
            if (!isset($shared[$key]) && !in_array($key, $reserved, true) && !in_array($key, Revision::KEYS, true)) {
                $extra[$key] = $value;
            }
        }
        foreach ($item->extra as $key => $value) {
            if (isset($shared[strtolower((string) $key)])) {
                $extra[$key] = $value;
            }
        }
        $copy->extra = $extra;
        $copy->body  = $revision['body'];
        return $copy;
    }

    /**
     * The live $item with the text of a stored version laid over it (title,
     * fields, body); see ContentRepository::withVersion().
     *
     * @param array{meta: array<string, mixed>, body: string} $version
     */
    public function withVersion(CollectionItem $item, array $version): CollectionItem
    {
        ['meta' => $meta, 'body' => $body] = $version;
        if ($this->translationLang($item) !== '') {
            [$default, $defaultBody] = FrontMatter::parse((string) @file_get_contents($item->filePath));
            $meta += $default;
            $body  = $this->mergeTranslation($item->collection, [], $defaultBody, [[], $body])[1];
        }
        $copy = $this->withRevision($item, ['meta' => $meta, 'body' => $body]);
        if (!$item->translated) {
            $copy->status = Visibility::DRAFT;
            $copy->publishAt = $copy->expireAt = $copy->reviewNote = null;
        }
        return $copy;
    }

    public function deleteRevision(CollectionItem $item): bool
    {
        return $item->filePath !== '' && Revision::delete($this->revisionFile($item));
    }

    /** @return array<string, true> */
    private function revisionSharedKeys(CollectionItem $item): array
    {
        $keys = self::SHARED_KEYS;
        if ($this->translationLang($item) !== '') {
            $keys = [...$keys, ...$this->sharedFields($item->collection)];
        }
        return array_fill_keys($keys, true);
    }

    /** Remove one translation of an item. True when a file was deleted. */
    public function deleteTranslation(CollectionItem $item, string $lang): bool
    {
        if ($item->filePath === '' || $this->languages === null || !$this->languages->has($lang)
            || $this->languages->isDefault($lang)) {
            return false;
        }
        $file = Languages::translationFile($item->filePath, $lang);
        unset($this->bodies[$file]);
        $before  = $this->history?->snapshot($file);
        $deleted = is_file($file) && @unlink($file);
        if ($deleted) {
            $this->history?->saved($item->filePath, $lang, $before, null, static fn (): bool => false);
            // A pending revision (0.57) of the deleted text goes with it.
            Revision::delete(Revision::fileFor($item->filePath, $lang));
        }
        $this->notifyWrite($item->filePath);
        return $deleted;
    }

    /**
     * Delete an item and its directory (assets travel with it).
     */
    public function delete(string $name, string $slug): bool
    {
        $item = $this->find($name, $slug);
        if ($item === null || !$item->filePath) {
            return false;
        }

        $deleted = @unlink($item->filePath);
        $this->forgetDir(dirname($item->filePath));

        if ($deleted) {
            // Everything in the folder: translations, revisions, assets, sub-folders,
            // dot files — nothing a later item of the same slug would inherit.
            Fs::removeTree(dirname($item->filePath));
            $this->history?->deleted(dirname($item->filePath));
        }
        $this->notifyWrite($item->filePath);

        return $deleted;
    }

    /** Is $slug free in the collection — no folder of that name, with or without an item in it? */
    public function slugAvailable(string $name, string $slug): bool
    {
        return !is_dir($this->itemDir($name, $slug));
    }

    /**
     * Rename an item's slug (renames its directory).
     */
    public function rename(CollectionItem $item, string $newSlug): void
    {
        $newSlug = Slug::sanitize($newSlug);
        if ($newSlug === '' || $newSlug === $item->slug) {
            return;
        }

        $oldDir    = dirname($item->filePath);
        $parentDir = dirname($oldDir);
        $newDir    = $parentDir . '/' . $newSlug;

        if (!$this->slugAvailable($item->collection, $newSlug)) {
            throw new \RuntimeException("An item with slug '{$newSlug}' already exists in '{$item->collection}'.");
        }

        if (!@rename($oldDir, $newDir)) {
            throw new \RuntimeException('Failed to rename collection item directory.');
        }

        $item->slug     = $newSlug;
        $item->filePath = $newDir . '/item.txt';
        $item->translationFile = $item->translationFile !== null ? $newDir . '/' . basename($item->translationFile) : null;

        $this->forgetDir($oldDir);
        $this->notifyWrite($oldDir . '/item.txt');
        $this->notifyWrite($item->filePath);
        $this->history?->moved($oldDir, $newDir);
    }

    /** File mtime for cache invalidation (the translation file counts too). */
    public function mtime(string $name, string $slug): int
    {
        $item = $this->find($name, $slug);
        return $item !== null ? self::mtimeOf($item) : 0;
    }

    /** Latest mtime of the item's file and its translation file in the item's language. */
    public static function mtimeOf(CollectionItem $item): int
    {
        $mtime = $item->filePath !== '' && is_file($item->filePath) ? (int) filemtime($item->filePath) : 0;
        if ($item->translationFile !== null && is_file($item->translationFile)) {
            $mtime = max($mtime, (int) filemtime($item->translationFile));
        }
        return $mtime;
    }

    /**
     * Return the filesystem directory for a collection item's assets.
     * Used by MediaService and UploadController.
     */
    public function itemDir(string $name, string $slug): string
    {
        return $this->collectionDir($name) . '/' . Slug::sanitize($slug);
    }

    /**
     * Derive the virtual URL path used for media resolution.
     * Matches the _collections/ prefix detected by MediaService.
     */
    public static function virtualPath(string $name, string $slug): string
    {
        return '_collections/' . $name . '/' . $slug;
    }

    // ─────────────────── Internals ───────────────────

    private function collectionDir(string $name): string
    {
        // Sanitize — `$name` may originate from a route parameter. Slug::sanitize
        // strips path separators and dots, so traversal is impossible.
        return rtrim($this->collectionsDir, '/') . '/' . Slug::sanitize($name);
    }

    private function buildItem(string $collectionName, string $filePath): CollectionItem
    {
        $slug = basename(dirname($filePath));
        $meta = $this->index->itemMeta($collectionName, $slug);
        $this->readPaths[$filePath] = true;

        $lang         = $this->language();
        $translated   = true;
        $translation  = null;
        $translations = $lang !== '' ? $this->translationsOf($filePath) : [];
        if ($this->translating()) {
            $translation = Languages::translationFile($filePath, $lang);
            $translated  = in_array($lang, $translations, true);
            if ($translated) {
                $this->readPaths[$translation] = true;
                [$meta] = $this->mergeTranslation($collectionName, $meta, '', [$this->index->itemMeta($collectionName, $slug, $lang), '']);
            }
        }

        // A schema field named e.g. `status` stays a schema field; visibility
        // then falls back to the Published flag for that collection.
        $claimed    = $this->claimedVisibilityKeys($collectionName);
        $visibility = array_diff_key($meta, array_flip($claimed));

        $item = new CollectionItem(
            collection: $collectionName,
            slug:       $slug,
            title:      (string) ($meta['title'] ?? $slug),
            body:       '',
            sort:       isset($meta['sort']) && $meta['sort'] !== '' ? (int) $meta['sort'] : null,
            extra:      array_diff_key($meta, array_flip(array_diff(self::RESERVED_KEYS, $claimed))),
            status:     Visibility::statusFromMeta($visibility),
            publishAt:  Visibility::datetimeFromMeta($visibility, 'publishat'),
            expireAt:   Visibility::datetimeFromMeta($visibility, 'expireat'),
        );
        $item->createdBy  = ContentRepository::userIdOf($meta['createdby'] ?? null);
        $item->reviewNote = isset($meta['reviewnote']) && is_scalar($meta['reviewnote']) && trim((string) $meta['reviewnote']) !== ''
            ? trim((string) $meta['reviewnote']) : null;
        $mergeFrom = $translated ? $translation : null;
        $item->deferBody(fn (): string => $this->bodyOf($collectionName, $filePath, $mergeFrom));
        $item->filePath        = $filePath;
        $item->lang            = $lang;
        $item->translated      = $translated;
        $item->translationFile = $translated ? $translation : null;
        $item->translations    = $translations;
        return $item;
    }

    /**
     * Translation over the default file: its keys win except SHARED_KEYS and
     * `translate: false` fields; an empty translated body keeps the default one.
     *
     * @param array{array<string, mixed>, string} $translation parsed translation file
     * @return array{array<string, mixed>, string}
     */
    private function mergeTranslation(string $collection, array $meta, string $body, array $translation): array
    {
        [$tMeta, $tBody] = $translation;
        $shared = array_flip([...self::SHARED_KEYS, ...$this->sharedFields($collection)]);
        // Status and its legacy mirror travel together; a review note belongs to its language.
        if (array_key_exists('status', $tMeta) || array_key_exists('published', $tMeta)) {
            unset($meta['status'], $meta['published']);
        }
        unset($meta['reviewnote']);
        foreach ($tMeta as $key => $value) {
            if (!isset($shared[$key])) {
                $meta[$key] = $value;
            }
        }
        if (trim($tBody) === '') {
            return [$meta, $body];
        }
        return [$meta, $this->blockFields !== null && $body !== '' ? BlockMerge::mergeBody($body, $tBody, $this->blockFields) : $tBody];
    }

    /**
     * Body of the item in $filePath; with $translationFile its body over the
     * default one (see mergeTranslation()).
     */
    private function bodyOf(string $collection, string $filePath, ?string $translationFile): string
    {
        $body = $this->readBody($filePath);
        if ($translationFile === null) {
            return $body;
        }
        return $this->mergeTranslation($collection, [], $body, [[], $this->readBody($translationFile)])[1];
    }

    /** @return list<string> the default language + every language with a translation file */
    private function translationsOf(string $filePath): array
    {
        return [$this->languages->default(), ...$this->index->itemTranslations(basename(dirname($filePath, 2)), basename(dirname($filePath)))];
    }

    /** Drop bodies read from everything in $dir (renamed, deleted). */
    private function forgetDir(string $dir): void
    {
        $prefix = rtrim($dir, '/') . '/';
        foreach (array_keys($this->bodies) as $key) {
            if (str_starts_with((string) $key, $prefix)) {
                unset($this->bodies[$key]);
            }
        }
    }

    /** Tell the index the item of $itemFile (`<collection>/<slug>/item*.txt`) was written. */
    private function notifyWrite(string $itemFile): void
    {
        $this->index->collectionChanged(basename(dirname($itemFile, 2)), basename(dirname($itemFile)));
    }

    // ─────────────────── Front matter (same as ContentRepository) ───────────────────

    /**
     * Newest modification time of the content this request has read so far:
     * every parsed file and the folder holding its page / item folder (a
     * sibling added or removed changes that folder). Feeds `Last-Modified`
     * (PageCache) — what a rendered page shows is what it read.
     */
    public function newestRead(): int
    {
        $newest = 0;
        foreach (array_keys($this->readPaths) as $file) {
            $file = (string) $file;
            foreach ([$file, dirname($file, 2)] as $path) {
                $newest = max($newest, $this->index->mtimeOf($path) ?? (int) @filemtime($path));
            }
        }
        return $newest;
    }

    /** Body of an item / translation file (memoized for the request). */
    private function readBody(string $filePath): string
    {
        if (!isset($this->bodies[$filePath])) {
            $raw = @file_get_contents($filePath);
            $this->bodies[$filePath] = $raw !== false ? FrontMatter::parse($raw)[1] : '';
        }
        return $this->bodies[$filePath];
    }

    // ─────────────────── Serialization ───────────────────

    private function serialize(CollectionItem $item): string
    {
        $fields = [
            'Title'     => $item->title,
            'Status'    => $item->status,
            // Mirror of Status for pre-0.9 readers.
            'Published' => $item->isPublished() ? 'true' : 'false',
            'PublishAt' => $item->publishAt,
            'ExpireAt'  => $item->expireAt,
            'Sort'      => $item->sort !== null ? (string) $item->sort : null,
            'CreatedBy' => $item->createdBy !== null ? (string) $item->createdBy : null,
            'ReviewNote' => $item->reviewNote,
        ];
        // Keys the schema claims carry the schema field's value (from extra).
        foreach ($this->claimedVisibilityKeys($item->collection) as $key) {
            unset($fields[self::VISIBILITY_KEYS[$key]]);
        }

        foreach ($item->extra as $k => $v) {
            $fields[ucfirst($k)] = $v;
        }

        return FrontMatter::serialize($fields, $item->body);
    }

    // ─────────────────── Computed title ───────────────────

    /**
     * Sets the item's title from the collection's pattern before a save.
     *
     * `readonly` / `hidden`: always the computed title — a posted one is
     * ignored. `editable`: an empty title, or one left as it was while it
     * still matched the pattern, follows the fields; anything else was
     * written by hand and is kept (an override). The stored file is the
     * reference, so this works for the admin form and for tasks alike.
     * An empty result keeps the current title (or the slug).
     */
    private function applyComputedTitle(CollectionItem $item, string $filePath, string $lang = ''): void
    {
        $spec = $this->titleSpec($item->collection);
        if ($spec === null) {
            return;
        }
        $computed = $this->fillTitle($spec['from'], $item->extra, $item->slug, $item->collection);
        $title    = trim($item->title);

        if ($spec['input'] === 'editable' && $title !== '') {
            $previous = $this->storedTitleState($spec['from'], $item, $filePath, $lang);
            $followed = $previous !== null && $previous['inSync'] && $title === $previous['title'];
            if (!$followed) {
                $item->title = $title;
                return;
            }
        }

        $item->title = $computed !== '' ? $computed : ($title !== '' ? $title : $item->slug);
    }

    /**
     * Title stored in $filePath (in $lang: its translation merged over it)
     * and whether it matched the pattern then.
     *
     * @return array{title: string, inSync: bool}|null null for a new item
     */
    private function storedTitleState(string $from, CollectionItem $item, string $filePath, string $lang = ''): ?array
    {
        $raw = is_file($filePath) ? @file_get_contents($filePath) : false;
        if ($raw === false) {
            return null;
        }
        [$meta] = FrontMatter::parse($raw);
        // A new translation starts from the default text: a title left as the
        // default one (while that followed the pattern) follows the fields.
        $tFile = $lang !== '' ? Languages::translationFile($filePath, $lang) : '';
        if ($tFile !== '' && is_file($tFile) && ($tRaw = @file_get_contents($tFile)) !== false) {
            [$meta] = $this->mergeTranslation($item->collection, $meta, '', FrontMatter::parse($tRaw));
        }
        $title  = trim((string) ($meta['title'] ?? ''));
        unset($meta['title']);
        return [
            'title'  => $title,
            'inSync' => $title === $this->fillTitle($from, $meta, basename(dirname($filePath)), $item->collection),
        ];
    }

    /** @param array<string, mixed> $fields */
    private function fillTitle(string $from, array $fields, string $slug, string $collection): string
    {
        return Placeholders::fill($from, array_replace(
            ['slug' => $slug, 'collection' => $collection],
            array_change_key_case($fields, CASE_LOWER),
        ));
    }

    // ─────────────────── Helpers ───────────────────

    /**
     * Visibility keys (status, publishat, expireat) that the collection's
     * schema declares as its own fields.
     *
     * @return list<string>
     */
    private function claimedVisibilityKeys(string $name): array
    {
        if ($name === '') {
            return [];
        }
        if (!isset($this->claimedCache[$name])) {
            $names = array_map(
                fn (array $f): string => strtolower((string) ($f['name'] ?? '')),
                FieldSchema::normalize($this->schema($name)['fields'] ?? []),
            );
            $this->claimedCache[$name] = array_values(array_intersect(array_keys(self::VISIBILITY_KEYS), $names));
        }
        return $this->claimedCache[$name];
    }
}
