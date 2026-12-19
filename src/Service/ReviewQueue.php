<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\Visibility;

/**
 * The review workflow's lists (0.52): entries waiting for review (`Status:
 * pending`) for editors, and a contributor's own drafts. Pages and
 * collection items in every language, front matter only (ContentIndex), so
 * the sidebar count is cheap; memoized per request.
 *
 * Rows: kind (page | item), title, url (edit form), status, lang ('' =
 * default), note (ReviewNote), context (page path / collection label),
 * createdBy; `revision` for a pending revision of a live entry (0.57,
 * Support\Revision — status = its state, draft | pending).
 */
final class ReviewQueue
{
    /** @var list<array<string, mixed>>|null every page / item version (memo) */
    private ?array $entries = null;

    public function __construct(
        private readonly ContentRepository $pages,
        private readonly CollectionRepository $collections,
        private readonly string $adminPath,
        private readonly ?Languages $languages = null,
        /** @var (\Closure(string): bool)|null NavGroups::canAccessPage() */
        private readonly ?\Closure $canPage = null,
        /** @var (\Closure(string): bool)|null NavGroups::canAccessCollection() */
        private readonly ?\Closure $canCollection = null,
    ) {}

    /**
     * Entries waiting for review that the signed-in user may open.
     *
     * @return list<array<string, mixed>>
     */
    public function pending(): array
    {
        return array_values(array_filter(
            $this->entries(),
            fn (array $e): bool => $e['status'] === Visibility::PENDING && $this->mayOpen($e),
        ));
    }

    public function pendingCount(): int
    {
        return count($this->pending());
    }

    /**
     * $userId's own drafts and entries in review (any the user may open).
     *
     * @return list<array<string, mixed>>
     */
    public function mine(?int $userId): array
    {
        if ($userId === null) {
            return [];
        }
        return array_values(array_filter(
            $this->entries(),
            fn (array $e): bool => $e['createdBy'] === $userId && ContentRights::ownStatus($e['status']) && $this->mayOpen($e),
        ));
    }

    private function mayOpen(array $e): bool
    {
        return $e['kind'] === 'page'
            ? $this->canPage === null || ($this->canPage)($e['path'])
            : $this->canCollection === null || ($this->canCollection)($e['collection']);
    }

    /** @return list<array<string, mixed>> */
    private function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }
        $codes = [''];
        if ($this->languages?->enabled()) {
            foreach ($this->languages->codes() as $code) {
                if (!$this->languages->isDefault((string) $code)) {
                    $codes[] = (string) $code;
                }
            }
        }
        $out = [];
        foreach ($codes as $code) {
            $langArg = $code !== '' ? '?lang=' . rawurlencode($code) : '';
            $pages = $this->pages->in($code, true);
            foreach ($pages->all() as $page) {
                $editKey = $page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/');
                // A pending revision (0.57) of the live page, also of a translation not written yet.
                if (($rev = $pages->revision($page)) !== null) {
                    $out[] = [
                        'kind'      => 'page',
                        'title'     => self::revisionTitle($rev, $page->title),
                        'url'       => $this->adminPath . '/pages/' . $editKey . '/edit' . $langArg . '#revision',
                        'status'    => $rev['state'],
                        'revision'  => true,
                        'lang'      => $code,
                        'note'      => $rev['note'],
                        'context'   => $page->urlPath,
                        'path'      => $page->urlPath,
                        'createdBy' => $page->createdBy,
                        'updated'   => $rev['at'],
                    ];
                }
                if ($code !== '' && !$page->translated) {
                    continue;
                }
                $out[] = [
                    'kind'      => 'page',
                    'title'     => $page->title,
                    'url'       => $this->adminPath . '/pages/' . $editKey . '/edit' . $langArg,
                    'status'    => $page->status,
                    'lang'      => $code,
                    'note'      => $page->reviewNote,
                    'context'   => $page->urlPath,
                    'path'      => $page->urlPath,
                    'createdBy' => $page->createdBy,
                    'updated'   => $page->updated,
                ];
            }
            foreach ($this->collections->names() as $name) {
                $label = $this->collections->schema($name)['label'] ?? $name;
                $items = $this->collections->in($code, true);
                foreach ($items->items($name, true) as $item) {
                    $itemUrl = $this->adminPath . '/collections/' . rawurlencode($name) . '/' . rawurlencode($item->slug) . '/edit' . $langArg;
                    if (($rev = $items->revision($item)) !== null) {
                        $out[] = [
                            'kind'       => 'item',
                            'title'      => self::revisionTitle($rev, $item->title),
                            'url'        => $itemUrl . '#revision',
                            'status'     => $rev['state'],
                            'revision'   => true,
                            'lang'       => $code,
                            'note'       => $rev['note'],
                            'context'    => is_string($label) ? $label : $name,
                            'collection' => $name,
                            'createdBy'  => $item->createdBy,
                            'updated'    => $rev['at'],
                        ];
                    }
                    if ($code !== '' && !$item->translated) {
                        continue;
                    }
                    $out[] = [
                        'kind'       => 'item',
                        'title'      => $item->title,
                        'url'        => $itemUrl,
                        'status'     => $item->status,
                        'lang'       => $code,
                        'note'       => $item->reviewNote,
                        'context'    => is_string($label) ? $label : $name,
                        'collection' => $name,
                        'createdBy'  => $item->createdBy,
                        'updated'    => null,
                    ];
                }
            }
        }
        return $this->entries = $out;
    }

    /** @param array{meta: array<string, mixed>} $revision */
    private static function revisionTitle(array $revision, string $fallback): string
    {
        $title = $revision['meta']['title'] ?? null;
        return is_scalar($title) && trim((string) $title) !== '' ? trim((string) $title) : $fallback;
    }
}
