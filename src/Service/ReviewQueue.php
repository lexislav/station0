<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\Visibility;

/**
 * The review workflow's lists (0.51): entries waiting for review (`Status:
 * pending`) for editors, and a contributor's own drafts. Pages and
 * collection items in every language, front matter only (ContentIndex), so
 * the sidebar count is cheap; memoized per request.
 *
 * Rows: kind (page | item), title, url (edit form), status, lang ('' =
 * default), note (ReviewNote), context (page path / collection label),
 * createdBy.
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
            foreach ($this->pages->in($code)->all() as $page) {
                if ($code !== '' && !$page->translated) {
                    continue;
                }
                $editKey = $page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/');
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
                foreach ($this->collections->in($code)->items($name, true) as $item) {
                    if ($code !== '' && !$item->translated) {
                        continue;
                    }
                    $out[] = [
                        'kind'       => 'item',
                        'title'      => $item->title,
                        'url'        => $this->adminPath . '/collections/' . rawurlencode($name) . '/' . rawurlencode($item->slug) . '/edit' . $langArg,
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
}
