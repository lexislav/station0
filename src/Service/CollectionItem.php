<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\Visibility;

/**
 * A single item inside a Collection.
 *
 * Collections are headless content stores — they have no public URL and do not
 * appear in the page tree. Items are accessed from Twig via collection() and
 * collection_item() helper functions.
 *
 * Storage: site/content/collections/{collection}/{slug}/item.txt
 * Same Kirby-style front matter as Page files, incl. Status / PublishAt /
 * ExpireAt (see Visibility); no listing axis and no inheritance.
 *
 * @property bool $published Deprecated alias of `$status === 'published'` (pre-0.9), removed in the next
 *                          minor release: read isPublished(), write $status. Twig's `item.published`
 *                          goes on working through isPublished().
 */
final class CollectionItem
{
    /** Absolute path to the item.txt file */
    public string $filePath = '';

    /** Editorial status: draft | published | archived */
    public string $status;

    /**
     * Body (Markdown or a YAML block list). Pages read through
     * ContentRepository load it from the file on first access (see
     * deferBody()) — listings never read the bodies they don't print.
     */
    public string $body {
        get {
            if ($this->bodyLoader !== null) {
                $loader           = $this->bodyLoader;
                $this->bodyLoader = null;
                $this->body       = $loader();
            }
            return $this->body;
        }
        set (string $value) {
            $this->bodyLoader = null;
            $this->body       = $value;
        }
    }

    /** @var (\Closure(): string)|null */
    private ?\Closure $bodyLoader = null;

    /** Language the item was read in ('' = not a multilingual site). */
    public string $lang = '';

    /** False when read in a language without a translation file (default text shown). */
    public bool $translated = true;

    /** Translation file merged over item.txt (`item.en.txt`), null for the default language. */
    public ?string $translationFile = null;

    /** @var list<string> languages the item exists in (default + translation files) */
    public array $translations = [];

    /** `CreatedBy:` — id of the admin account that created the item (0.52, shared, see Page::$createdBy). */
    public ?int $createdBy = null;

    /** `ReviewNote:` — the reviewer's note when the item was returned to its author (per language). */
    public ?string $reviewNote = null;

    public function __construct(
        /** Name of the parent collection directory, e.g. "banners" */
        public string $collection,
        /** URL-safe slug (directory name), e.g. "summer-sale" */
        public string $slug,
        public string $title,
        string $body,
        /** Legacy flag; used only when $status is null. */
        bool $published = true,
        /** Explicit sibling sort order — lower comes first; null falls back to title. */
        public ?int $sort = null,
        /** Any front-matter fields not recognised by CollectionRepository end up here. */
        public array $extra = [],
        ?string $status = null,
        public ?string $publishAt = null,
        public ?string $expireAt = null,
    ) {
        $this->body   = $body;
        $this->status = $status !== null
            ? Visibility::normalizeStatus($status)
            : ($published ? Visibility::PUBLISHED : Visibility::DRAFT);
    }

    /** Load $body with $loader on first access (instead of now). */
    public function deferBody(\Closure $loader): void
    {
        $this->bodyLoader = $loader;
    }

    public function isPublished(): bool
    {
        return $this->status === Visibility::PUBLISHED;
    }

    /** draft | archived | scheduled | expired | live */
    public function state(?int $now = null): string
    {
        return Visibility::state($this->status, $this->publishAt, $this->expireAt, null, $now);
    }

    /** True when the item should be visible on the public site right now. */
    public function isLive(?int $now = null): bool
    {
        return $this->state($now) === Visibility::LIVE;
    }

    public function publishTime(): ?int
    {
        return Visibility::timestamp($this->publishAt);
    }

    public function expireTime(): ?int
    {
        return Visibility::timestamp($this->expireAt);
    }

    // ── Deprecated `$item->published` (pre-0.9 property; not logged, templates read it often) ──

    /** @deprecated `published`: use isPublished() */
    public function __get(string $name): mixed
    {
        if ($name === 'published') {
            return $this->isPublished();
        }
        trigger_error('Undefined property: ' . self::class . '::$' . $name, E_USER_WARNING);
        return null;
    }

    /** @deprecated `published`: use $status */
    public function __set(string $name, mixed $value): void
    {
        if ($name !== 'published') {
            throw new \LogicException('Cannot set undefined property ' . self::class . '::$' . $name);
        }
        $this->status = $value ? Visibility::PUBLISHED : Visibility::DRAFT;
    }

    /** @deprecated `published`: use isPublished() */
    public function __isset(string $name): bool
    {
        return $name === 'published';
    }
}
