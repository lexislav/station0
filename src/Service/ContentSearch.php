<?php

declare(strict_types=1);

namespace Station0\Service;

/**
 * Search results for the public site (`search()` in Twig) and the admin
 * (⌘K): SearchIndex matches with the visibility, language and access rules
 * applied per result. The marked titles and snippets are made last, for the
 * results returned only.
 *
 * Public: live pages in the current language (with `languageFallback:
 * content`, untranslated pages in the default text), members-only pages only
 * for signed-in visitors, collection items only from collections with
 * `search: true` in `_collection.yaml` (they have no URL — templates link
 * them themselves). Admin: every page and item in every language, drafts
 * included; collections the user's group roles deny are left out.
 */
final class ContentSearch
{
    /** Matches looked at per query before the rules are applied. */
    public const CANDIDATES = 500;

    public function __construct(
        private readonly SearchIndex $index,
        private readonly ContentRepository $pages,
        private readonly CollectionRepository $collections,
        private readonly ?Languages $languages = null,
        private readonly ?AccessPolicy $access = null,
        private readonly string $adminPath = '/admin',
        private readonly ?SearchLog $log = null,
        /** @var (\Closure(): bool)|null does this request count in the search log (a visitor, not a bot or an editor); null = always */
        private readonly ?\Closure $counts = null,
    ) {
    }

    public function index(): SearchIndex
    {
        return $this->index;
    }

    /**
     * Public search. Options: `limit` (1–100, default 10), `offset`,
     * `kinds` ('page' / 'item' or a list), `collections` (names; items only
     * from these — each still needs `search: true`), `log` (false = not
     * counted in the search log; only the first page, offset 0, is counted,
     * and only for visitors: no bots, no signed-in editors).
     *
     * @param array<string, mixed> $options
     * @return array{query: string, total: int, results: list<array<string, mixed>>}
     */
    public function site(string $query, array $options = [], bool $authenticated = false): array
    {
        $query  = trim($query);
        $limit  = max(1, min(100, (int) ($options['limit'] ?? 10)));
        $offset = max(0, (int) ($options['offset'] ?? 0));
        $kinds  = isset($options['kinds']) ? array_values(array_intersect((array) $options['kinds'], ['page', 'item'])) : ['page', 'item'];
        $only   = isset($options['collections']) ? array_map('strval', (array) $options['collections']) : null;

        $lang      = $this->languages?->current() ?? '';
        $default   = $lang === '' || $this->languages->isDefault($lang);
        $langs     = $default ? [''] : ($this->languages->fallback() === Languages::FALLBACK_CONTENT ? [$lang, ''] : [$lang]);
        $pages     = $this->pages->in($default ? '' : $lang);
        $items     = $this->collections->in($default ? '' : $lang);
        $gateItems = !$authenticated && $this->access?->mode() === AccessPolicy::MEMBERS;

        $out  = [];
        $hits = [];   // the match behind each result, same order
        $seen = [];
        $searchable = [];
        foreach ($this->index->search($query, $langs, $kinds, self::CANDIDATES) as $hit) {
            $entity = $hit['kind'] === 'page' ? 'p' . $hit['path'] : 'i' . $hit['collection'] . '/' . $hit['slug'];
            if (isset($seen[$entity])) {
                continue;
            }
            if ($hit['kind'] === 'page') {
                $page = $pages->find($hit['path']);
                // A translated page is found through its translation's document.
                if ($page === null || (!$default && $hit['lang'] === '' && $page->translated) || !$page->isLive()
                    || (!$authenticated && $this->access?->pageRequiresMember($page->urlPath))) {
                    continue;
                }
                $result = [
                    'kind'  => 'page',
                    'title' => $page->title,
                    'url'   => $this->languages !== null ? $this->languages->url($page->publicPath !== '' ? $page->publicPath : $page->urlPath, $lang ?: null) : $page->urlPath,
                    'page'  => $page,
                    'item'  => null,
                    'collection' => null,
                ];
            } else {
                $name = $hit['collection'];
                $searchable[$name] ??= ($this->collections->schema($name)['search'] ?? false) === true;
                if (!$searchable[$name] || $gateItems || ($only !== null && !in_array($name, $only, true))) {
                    continue;
                }
                $item = $items->find($name, $hit['slug']);
                if ($item === null || (!$default && $hit['lang'] === '' && $item->translated) || !$item->isLive()) {
                    continue;
                }
                $result = [
                    'kind'  => 'item',
                    'title' => $item->title,
                    'url'   => null,
                    'page'  => null,
                    'item'  => $item,
                    'collection' => $name,
                ];
            }
            $seen[$entity] = true;
            $out[]  = $result;
            $hits[] = $hit;
        }

        if ($this->log !== null && $offset === 0 && ($options['log'] ?? true) !== false
            && ($this->counts === null || ($this->counts)())) {
            $this->log->record($query, $default ? '' : $lang, count($out));
        }

        $hits    = array_slice($hits, $offset, $limit);
        $marks   = $this->index->marks($query, $hits);
        $results = [];
        foreach (array_slice($out, $offset, $limit) as $i => $result) {
            $results[] = $result + $marks[$hits[$i]['key']] + ['score' => $hits[$i]['score']];
        }
        return ['query' => $query, 'total' => count($out), 'results' => $results];
    }

    /**
     * Admin search (⌘K): pages and items in every language, any state.
     *
     * @param (\Closure(string): bool)|null $canCollection group / own roles (NavGroups::canAccessCollection)
     * @param (\Closure(string): bool)|null $canPage       group / own roles (NavGroups::canAccessPage)
     * @param (\Closure(object): bool)|null $visible      page / item shown (ContentRights: others' drafts hidden from a contributor)
     * @return list<array{kind: string, title: string, titleHtml: string, snippetHtml: string, url: string,
     *                    state: string, lang: string, context: string}>
     */
    public function admin(string $query, ?\Closure $canCollection = null, int $limit = 20, ?\Closure $canPage = null, ?\Closure $visible = null): array
    {
        $query   = trim($query);
        $out     = [];
        $hits    = [];   // the match behind each result, same order
        $allowed = [];
        $labels  = [];
        $multi   = $this->languages?->enabled() ?? false;
        foreach ($this->index->search($query, null, null, self::CANDIDATES) as $hit) {
            $lang     = $hit['lang'];
            $langCode = $multi ? ($lang !== '' ? $lang : $this->languages->default()) : '';
            $langArg  = $lang !== '' ? '?lang=' . rawurlencode($lang) : '';
            if ($hit['kind'] === 'page') {
                if ($canPage !== null && !$canPage($hit['path'])) {
                    continue;
                }
                $page = $this->pages->in($lang, true)->find($hit['path']);
                if ($page === null || ($visible !== null && !$visible($page))) {
                    continue;
                }
                $editKey = $page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/');
                $out[] = [
                    'kind'    => 'page',
                    'title'   => $page->title,
                    'url'     => $this->adminPath . '/pages/' . self::encodePath($editKey) . '/edit' . $langArg,
                    'state'   => $page->state(),
                    'context' => $page->urlPath,
                    'lang'    => $langCode,
                ];
            } else {
                $name = $hit['collection'];
                $allowed[$name] ??= $canCollection === null || $canCollection($name);
                if (!$allowed[$name]) {
                    continue;
                }
                $item = $this->collections->in($lang, true)->find($name, $hit['slug']);
                if ($item === null || ($visible !== null && !$visible($item))) {
                    continue;
                }
                $labels[$name] ??= is_string($this->collections->schema($name)['label'] ?? null)
                    ? $this->collections->schema($name)['label'] : $name;
                $out[] = [
                    'kind'    => 'item',
                    'title'   => $item->title,
                    'url'     => $this->adminPath . '/collections/' . rawurlencode($name) . '/' . rawurlencode($item->slug) . '/edit' . $langArg,
                    'state'   => $item->state(),
                    'context' => $labels[$name],
                    'lang'    => $langCode,
                ];
            }
            $hits[] = $hit;
            if (count($out) >= $limit) {
                break;
            }
        }
        $marks = $this->index->marks($query, $hits);
        return array_map(fn (array $result, array $hit): array => $result + $marks[$hit['key']], $out, $hits);
    }

    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
