<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\Visibility;

/**
 * @property bool $published Deprecated alias of `$status === 'published'` (pre-0.9), removed in the next
 *                          minor release: read isPublished(), write $status. Twig's `page.published`
 *                          goes on working through isPublished().
 */
final class Page
{
    /** Full URL path, e.g. /about/team */
    public string $urlPath = '';

    /** Absolute path to the .txt file on disk */
    public string $filePath = '';

    /** Directory where this page's sub-pages live, e.g. /content/pages/about/ */
    public string $childrenDir = '';

    /**
     * Parent page, set by ContentRepository; drives visibility inheritance.
     * Null for the root page and for top-level pages — the root page is not
     * an ancestor here, so a draft homepage never hides the whole site.
     */
    public ?Page $parent = null;

    /** Language this page was read in ('' = site not multilingual), see Languages. */
    public string $lang = '';

    /** False when read in a language the page has no translation file for (default text). */
    public bool $translated = true;

    /** The translation file merged over $filePath, when there is one. */
    public ?string $translationFile = null;

    /** @var list<string> Languages the page exists in: the default one + each translation file. */
    public array $translations = [];

    /**
     * `Slug:` of the translation this page was read in (null = the folder
     * slug is used in that language too). Only ever set in a translation.
     */
    public ?string $translatedSlug = null;

    /**
     * Unprefixed public path in $lang: $urlPath with translated slugs
     * (`/o-nas/tym` ⇒ `/about-us/team` in English). Equals $urlPath in the
     * default language and wherever no slug is translated. $urlPath stays the
     * page's identity (lookups, access globs, redirect sources, media).
     */
    public string $publicPath = '';

    /**
     * `ChildOrder:` as stored (null = unset); see childOrderMode() for the
     * order in effect and Station0\Support\PageOrder for the modes.
     */
    public ?string $childOrder = null;

    /**
     * `NewLabel:` as stored — the dashboard card that adds a page here, a
     * text or a map admin language ⇒ text (QuickActions::text()).
     */
    public mixed $newLabel = null;

    /** Editorial status: draft | pending | published | archived (see Visibility) */
    public string $status;

    /**
     * `CreatedBy:` — id of the admin account that created the page (0.52;
     * shared by every language, never edited). Null for content created
     * before, by hand or by a task: nobody's own (see ContentRights).
     */
    public ?int $createdBy = null;

    /** `ReviewNote:` — the reviewer's note when the page was returned to its author (per language). */
    public ?string $reviewNote = null;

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

    public function __construct(
        /** URL segment for this level (last part of urlPath) */
        public string $slug,
        public string $title,
        string $body,
        public ?string $metatitle = null,
        /** Legacy flag; used only when $status is null. */
        bool $published = true,
        public ?string $author = null,
        public ?string $updated = null,
        public string $template = 'page',
        /** Display / sort date ("Y-m-d H:i" or "Y-m-d"). Schedules only while $publishAt is null (legacy). */
        public ?string $publishedAt = null,
        /** Explicit sibling sort order. Lower comes first; null falls back to title. */
        public ?int $sort = null,
        /** Child templates this page accepts. Empty = unrestricted. */
        public array $allowedChildTemplates = [],
        public array $extra = [],
        /** Admin menu group this page (and its subtree) belongs to; see NavGroups */
        public ?string $group = null,
        ?string $status = null,
        /** Published page is scheduled until then. */
        public ?string $publishAt = null,
        /** Published page is expired from then on. */
        public ?string $expireAt = null,
        /** listed | nav-hidden | unlisted */
        public string $listing = Visibility::LISTED,
        /** False: when this page is not live, its subpages stay live (only the page itself is hidden). */
        public bool $cascade = true,
    ) {
        $this->body   = $body;
        $this->status = $status !== null
            ? Visibility::normalizeStatus($status)
            : ($published ? Visibility::PUBLISHED : Visibility::DRAFT);
    }

    /** How this page's children are ordered: `ChildOrder:` when valid, else date-desc for a stream, custom otherwise. */
    public function childOrderMode(): string
    {
        return \Station0\Support\PageOrder::effective($this->childOrder, $this->allowedChildTemplates !== []);
    }

    public function depth(): int
    {
        return $this->urlPath === '/' ? 0 : substr_count($this->urlPath, '/');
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

    /** This page's own state, ignoring ancestors: draft | pending | archived | scheduled | expired | live. */
    public function ownState(?int $now = null): string
    {
        return Visibility::state($this->status, $this->publishAt, $this->expireAt, $this->publishedAt, $now);
    }

    /**
     * Effective state: the own state, or `hidden` when the page itself is live
     * but an ancestor is not.
     */
    public function state(?int $now = null): string
    {
        $own = $this->ownState($now);
        if ($own !== Visibility::LIVE) {
            return $own;
        }
        return $this->blockingAncestor($now) !== null ? Visibility::HIDDEN : Visibility::LIVE;
    }

    /** True when the page and all its ancestors are visible on the public site right now. */
    public function isLive(?int $now = null): bool
    {
        return $this->state($now) === Visibility::LIVE;
    }

    /**
     * The outermost non-live ancestor (the root cause), or null. Ancestors
     * with `Cascade: false` hide only themselves and are skipped.
     */
    public function blockingAncestor(?int $now = null): ?Page
    {
        $blocker = null;
        for ($p = $this->parent; $p !== null; $p = $p->parent) {
            if ($p->cascade && $p->ownState($now) !== Visibility::LIVE) {
                $blocker = $p;
            }
        }
        return $blocker;
    }

    /** Public status code for a non-live page: 410 when it (or the hiding ancestor) is archived / expired, else 404. */
    public function httpStatus(?int $now = null): int
    {
        $own = $this->ownState($now);
        if ($own !== Visibility::LIVE) {
            return Visibility::httpStatus($own);
        }
        $blocker = $this->blockingAncestor($now);
        return $blocker !== null ? Visibility::httpStatus($blocker->ownState($now)) : 200;
    }

    /** Timestamp the page goes (went) live — PublishAt, else legacy PublishedAt; null = no schedule. */
    public function publishTime(): ?int
    {
        return Visibility::publishTimestamp($this->publishAt, $this->publishedAt);
    }

    public function expireTime(): ?int
    {
        return Visibility::timestamp($this->expireAt);
    }

    /** Shown by navigation helpers (`nav_pages()`, `top_level_pages()`). */
    public function inNav(): bool
    {
        return $this->listing === Visibility::LISTED;
    }

    /** Shown in listings (`child_pages()`); unlisted pages are reachable by URL only. */
    public function isListed(): bool
    {
        return $this->listing !== Visibility::UNLISTED;
    }

    // ── Deprecated `$page->published` (pre-0.9 property; not logged, templates read it often) ──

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
