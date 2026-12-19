<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\Roles;
use Station0\Support\Visibility;

/**
 * What the signed-in admin account may do with content beyond "may open it"
 * (that is NavGroups: group / page / collection roles) — the one guard every
 * content controller asks, so a route cannot forget it (0.52).
 *
 * Editors and above (Roles::mayPublish()) are unrestricted. A contributor:
 *
 *  - sees live / archived content (read-only) and their own entries; other
 *    people's drafts and entries in review are hidden from them (tree,
 *    stream records, item lists, search, edit form ⇒ 403, preview);
 *  - edits only their own entries (`CreatedBy:` = their user id) while no
 *    language version of it is published / archived — i.e. draft or pending;
 *  - saves them as `draft` or `pending` (submitted for review), never with
 *    a schedule; publishing, returning, archiving, reordering the tree and
 *    every change to live content stay with editors;
 *  - proposes changes to the text of their own live entries as a pending
 *    revision (0.57, Support\Revision): saved next to the live file, live
 *    content unchanged until an editor publishes it.
 *
 * Content without `CreatedBy:` (created before 0.52, by hand, by a task) is
 * nobody's own. Hooks and tasks writing through the repositories are not
 * restricted — this guards admin requests only.
 */
final class ContentRights
{
    /** Statuses a contributor may give their entry (and edit it in). */
    public const OWN_STATUSES = [Visibility::DRAFT, Visibility::PENDING];

    private ?array $user = null;

    public function __construct(
        /** @var \Closure(): array{id?: int, roles?: list<string>} the signed-in admin user ('admin.user') */
        private readonly \Closure $currentUser,
        private readonly array $rolesMap,
        private readonly ?ContentRepository $pages = null,
        private readonly ?CollectionRepository $collections = null,
    ) {}

    /** The signed-in account: [] when none. */
    private function user(): array
    {
        return $this->user ??= ($this->currentUser)();
    }

    public function userId(): ?int
    {
        $id = (int) ($this->user()['id'] ?? 0);
        return $id > 0 ? $id : null;
    }

    /** Editor or above (or no restricted role at all): may make content live. */
    public function mayPublish(): bool
    {
        return Roles::mayPublish(array_values((array) ($this->user()['roles'] ?? [])), $this->rolesMap);
    }

    /** A contributor: the rules of this class apply. */
    public function restricted(): bool
    {
        return !$this->mayPublish();
    }

    /** Created by the signed-in account (`CreatedBy:`). */
    public function owns(?int $createdBy): bool
    {
        return $createdBy !== null && $createdBy === $this->userId();
    }

    /** A status a contributor's entry may have (draft / pending). */
    public static function ownStatus(string $status): bool
    {
        return in_array($status, self::OWN_STATUSES, true);
    }

    // ─── Pages ───

    /** Listed / openable: not someone else's draft or entry in review. */
    public function maySeePage(Page $page): bool
    {
        return $this->mayPublish() || $this->owns($page->createdBy) || !self::ownStatus($page->status);
    }

    /** May save / rename / delete / upload into it: own and no language version published. */
    public function mayEditPage(Page $page): bool
    {
        if ($this->mayPublish()) {
            return true;
        }
        if (!$this->owns($page->createdBy)) {
            return false;
        }
        foreach ($this->pageVersions($page) as $version) {
            if (!self::ownStatus($version->status)) {
                return false;
            }
        }
        return true;
    }

    /** mayEditPage() by URL path; a path with no page ⇒ only an unrestricted user. */
    public function mayEditPagePath(string $urlPath): bool
    {
        if ($this->mayPublish()) {
            return true;
        }
        $page = $this->pages?->in('')->find('/' . trim($urlPath, '/'));
        return $page !== null && $this->mayEditPage($page);
    }

    /**
     * A contributor's own page that is (in some language) live or archived:
     * they may propose a change to its text as a pending revision (0.57,
     * Support\Revision) — the live file stays as it is.
     */
    public function mayRevisePage(Page $page): bool
    {
        return $this->restricted() && $this->owns($page->createdBy) && !$this->mayEditPage($page);
    }

    /**
     * May upload files next to the page (and paste-import into it): editable,
     * or revisable — a revision's new files stay unlinked until published.
     */
    public function mayUploadPagePath(string $urlPath): bool
    {
        if ($this->mayPublish()) {
            return true;
        }
        $page = $this->pages?->in('')->find('/' . trim($urlPath, '/'));
        return $page !== null && ($this->mayEditPage($page) || $this->mayRevisePage($page));
    }

    /** The page and every page below it (rename and delete touch the subtree). */
    public function mayEditSubtree(Page $page): bool
    {
        if (!$this->mayEditPage($page)) {
            return false;
        }
        if ($this->mayPublish() || $this->pages === null) {
            return true;
        }
        $prefix = rtrim($page->urlPath, '/') . '/';
        foreach ($this->pages->in('')->all() as $other) {
            if ($other->urlPath !== $page->urlPath && str_starts_with($other->urlPath, $prefix)
                && !$this->mayEditPage($other)) {
                return false;
            }
        }
        return true;
    }

    /** May preview this non-live page on the site? Contributors: their own only. */
    public function mayPreviewPath(string $urlPath): bool
    {
        if ($this->mayPublish()) {
            return true;
        }
        $page = $this->pages?->in('')->find('/' . trim($urlPath, '/'));
        return $page !== null && $this->owns($page->createdBy);
    }

    /**
     * The page in the default language and every translation it has.
     *
     * @return list<Page>
     */
    private function pageVersions(Page $page): array
    {
        if ($this->pages === null) {
            return [$page];
        }
        $default  = $this->pages->in('')->find($page->urlPath) ?? $page;
        $versions = [$default];
        foreach ($default->translations as $code) {
            $translated = $this->pages->in($code)->find($page->urlPath);
            if ($translated !== null && $translated->translated && $translated !== $default) {
                $versions[] = $translated;
            }
        }
        return $versions;
    }

    // ─── Collection items ───

    public function maySeeItem(CollectionItem $item): bool
    {
        return $this->mayPublish() || $this->owns($item->createdBy) || !self::ownStatus($item->status);
    }

    public function mayEditItem(CollectionItem $item): bool
    {
        if ($this->mayPublish()) {
            return true;
        }
        if (!$this->owns($item->createdBy)) {
            return false;
        }
        foreach ($this->itemVersions($item) as $version) {
            if (!self::ownStatus($version->status)) {
                return false;
            }
        }
        return true;
    }

    /** mayEditItem() by name + slug; no slug / no item ⇒ only an unrestricted user. */
    public function mayEditItemRef(string $collection, string $slug): bool
    {
        if ($this->mayPublish()) {
            return true;
        }
        $item = $slug === '' ? null : $this->collections?->in('')->find($collection, $slug);
        return $item !== null && $this->mayEditItem($item);
    }

    /** A contributor's own item that is live / archived in some language: revisable (0.57). */
    public function mayReviseItem(CollectionItem $item): bool
    {
        return $this->restricted() && $this->owns($item->createdBy) && !$this->mayEditItem($item);
    }

    /** May upload into the item's folder: editable or revisable. */
    public function mayUploadItemRef(string $collection, string $slug): bool
    {
        if ($this->mayPublish()) {
            return true;
        }
        $item = $slug === '' ? null : $this->collections?->in('')->find($collection, $slug);
        return $item !== null && ($this->mayEditItem($item) || $this->mayReviseItem($item));
    }

    /** @return list<CollectionItem> */
    private function itemVersions(CollectionItem $item): array
    {
        if ($this->collections === null) {
            return [$item];
        }
        $default  = $this->collections->in('')->find($item->collection, $item->slug) ?? $item;
        $versions = [$default];
        foreach ($default->translations as $code) {
            $translated = $this->collections->in($code)->find($item->collection, $item->slug);
            if ($translated !== null && $translated->translated) {
                $versions[] = $translated;
            }
        }
        return $versions;
    }

    // ─── Saving ───

    /**
     * The status a save gives the entry. $action = the button posted as
     * `review` (draft | submit | publish | return); $posted = the status from
     * the form (or the stored one). A contributor: `submit` ⇒ pending,
     * `draft` ⇒ draft, no button (Cmd+S) ⇒ the entry's draft / pending kept;
     * nothing else, whatever was posted. An editor: `publish` ⇒ published,
     * `return` ⇒ draft, `submit` ⇒ pending, else the form's status.
     */
    public function statusFor(string $action, string $posted): string
    {
        if ($this->restricted()) {
            return match (true) {
                $action === 'submit'                    => Visibility::PENDING,
                $action === '' && self::ownStatus($posted) => $posted,
                default                                 => Visibility::DRAFT,
            };
        }
        return match ($action) {
            'publish' => Visibility::PUBLISHED,
            'return'  => Visibility::DRAFT,
            'submit'  => Visibility::PENDING,
            default   => $posted,
        };
    }

    /**
     * The review event of a save that took an entry from $before to $after:
     * submitted (into review), approved (out of review, published by an
     * editor), returned (out of review, back to draft by an editor); null =
     * none (a contributor taking their own entry back is not "returned").
     */
    public function transition(string $before, string $after): ?string
    {
        if ($after === Visibility::PENDING && $before !== Visibility::PENDING) {
            return 'submitted';
        }
        if ($before !== Visibility::PENDING || $this->restricted()) {
            return null;
        }
        return match ($after) {
            Visibility::PUBLISHED => 'approved',
            Visibility::DRAFT     => 'returned',
            default               => null,
        };
    }
}
