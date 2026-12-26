<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Station0\Service\BlockRegistry;
use Station0\Service\ContentHistory;
use Station0\Service\ContentRights;
use Station0\Service\ContentRepository;
use Station0\Plugin\PluginFields;
use Station0\Service\FieldOptions;
use Station0\Service\FileCache;
use Station0\Service\Languages;
use Station0\Service\NavGroups;
use Station0\Service\Page;
use Station0\Service\MediaService;
use Station0\Service\PageFields;
use Station0\Service\PageRenderer;
use Station0\Service\RequiredCheck;
use Station0\Service\ListFilters;
use Station0\Service\StreamRecords;
use Station0\Service\TemplateBlocks;
use Station0\Support\Events;
use Station0\Support\BlockMerge;
use Station0\Support\BodyBlocks;
use Station0\Support\FieldSchema;
use Station0\Support\PasteTarget;
use Station0\Support\RequiredFields;
use Station0\Support\PageOrder;
use Station0\Support\PageTemplates;
use Station0\Support\ContentVersion;
use Station0\Support\ContentDiff;
use Station0\Support\Revision;
use Station0\Service\PageMoves;
use Station0\Support\Slug;
use Station0\Support\Visibility;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class PageController
{
    use Responds;
    use ShowsHistory;

    public function __construct(
        private readonly ContentRepository $content,
        private readonly Twig $twig,
        private readonly Guard $csrf,
        private readonly FileCache $cache,
        private readonly BlockRegistry $blocks,
        private readonly PageRenderer $renderer,
        private readonly TemplateBlocks $templateBlocks,
        private readonly PageFields $pageFields,
        private readonly string $adminPath,
        private readonly string $templatesPath = '',
        private readonly FieldOptions $fieldOptions = new FieldOptions(),
        private readonly ?Events $events = null,
        private readonly ?NavGroups $groups = null,
        private readonly ?Languages $languages = null,
        private readonly ?PluginFields $pluginFields = null,
        private readonly ?MediaService $media = null,
        /**
         * Admin "Used by": fn (kind, target, lang) ⇒ referrer rows (ContentQuery::usedBy()).
         *
         * @var (\Closure(string, string, string): list<array<string, mixed>>)|null
         */
        private readonly ?\Closure $usedBy = null,
        private ?StreamRecords $streamRecords = null,
        /** Where pages moved / renamed in the admin went (a save to an old address says so). */
        private readonly ?PageMoves $moves = null,
        /** Contributor rules (0.52): own drafts only, no publishing; null = unrestricted. */
        private readonly ?ContentRights $rights = null,
        /** @var array<string, mixed> admin strings */
        private readonly array $lang = [],
        /** "Continue where you left off": a revision save fires no `page.saved`. */
        private readonly ?\Station0\Service\RecentEntries $recent = null,
    ) {}

    private ?RequiredCheck $requiredCheck = null;

    // ─── Access (group roles + own `Roles:`, NavGroups::canAccessPage()) ───

    /** May the signed-in user open this page in the admin? */
    private function mayOpen(string $urlPath): bool
    {
        return $this->groups === null || $this->groups->canAccessPage($urlPath);
    }

    /**
     * The page and every page below it (delete, move and rename touch the
     * whole subtree, and a sub-page may sit in another group).
     */
    private function mayOpenSubtree(string $urlPath): bool
    {
        if (!$this->mayOpen($urlPath)) {
            return false;
        }
        if ($this->groups === null) {
            return true;
        }
        $prefix = rtrim($urlPath, '/') . '/';
        foreach ($this->content->all() as $page) {
            if ($page->urlPath !== $urlPath && ($urlPath === '/' || str_starts_with($page->urlPath, $prefix))
                && !$this->mayOpen($page->urlPath)) {
                return false;
            }
        }
        return true;
    }

    /** May the user add a page (or move one) under $parentUrl? */
    private function mayCreateUnder(string $parentUrl): bool
    {
        return $this->groups === null || $this->groups->canCreateUnder($parentUrl);
    }

    // ─── Contributor rules (ContentRights) ───

    /** A contributor is signed in: own drafts only, no publishing. */
    private function restricted(): bool
    {
        return $this->rights !== null && $this->rights->restricted();
    }

    /** Listed / openable for this user (others' drafts are hidden from a contributor). */
    private function maySee(Page $page): bool
    {
        return $this->mayOpen($page->urlPath) && ($this->rights === null || $this->rights->maySeePage($page));
    }

    /** May this user change the page (save, rename, delete, upload)? */
    private function mayEdit(Page $page): bool
    {
        return $this->rights === null || $this->rights->mayEditPage($page);
    }

    /**
     * Status of a save from the posted `review` button and status select
     * (ContentRights::statusFor()); a contributor's save never schedules —
     * PublishAt / ExpireAt keep their stored values.
     */
    private function reviewedVisibility(array $data, string $current, array $visibility): array
    {
        if ($this->rights === null) {
            return $visibility;
        }
        $action = (string) ($data['review'] ?? '');
        // A contributor's posted status counts for nothing: the button and the stored status decide.
        $visibility['status'] = $this->rights->statusFor(
            $action,
            $this->rights->restricted() ? $current : ($visibility['status'] ?? $current),
        );
        if ($this->rights->restricted()) {
            unset($visibility['publishAt'], $visibility['expireAt']);
        }
        return $visibility;
    }

    /**
     * Review note of a save: an editor's "Return to author" stores the
     * posted note; submitting or publishing clears it.
     */
    private function applyReviewNote(Page $page, array $data, string $before): void
    {
        $action = (string) ($data['review'] ?? '');
        if ($action === 'return' && !$this->restricted()) {
            $note = trim(preg_replace('/\s+/u', ' ', (string) ($data['review_note'] ?? '')) ?? '');
            $page->reviewNote = $note !== '' ? mb_substr($note, 0, 2000) : null;
        } elseif ($page->status !== Visibility::DRAFT || $before === Visibility::PENDING) {
            $page->reviewNote = null;
        }
    }

    /** `page.submitted` / `page.approved` / `page.returned` for a save from $before to the page's status. */
    private function dispatchReview(Page $page, string $before, array $payload): void
    {
        $kind = $this->rights?->transition($before, $page->status);
        if ($kind === null) {
            return;
        }
        $this->events?->dispatch('page.' . $kind, $payload + [
            'by'          => $this->rights->userId(),
            'created_by'  => $page->createdBy,
            'note'        => $page->reviewNote,
        ]);
    }

    /** Edit-form flags of the review workflow. */
    private function reviewData(Page $page): array
    {
        return [
            'contributor' => $this->restricted(),
            'reviewer'    => $this->rights !== null && !$this->restricted(),
            // Their own live page is not read-only to its author: a save proposes a revision.
            'readOnly'    => !$this->mayEdit($page) && !($this->rights?->mayRevisePage($page) ?? false),
        ];
    }

    // ─── Languages ───

    /**
     * Translation being edited (`?lang=en`): a non-default site language, or
     * null for the default one / a site that is not multilingual.
     */
    private function editLang(Request $request): ?string
    {
        $lang = (string) ($request->getQueryParams()['lang'] ?? '');
        return $this->languages !== null && $this->languages->has($lang) && !$this->languages->isDefault($lang)
            ? $lang
            : null;
    }

    /** The page as the editor sees it: in $lang with the default text as fallback. */
    private function findFor(string $urlPath, ?string $lang): ?Page
    {
        return $lang === null ? $this->content->find($urlPath) : $this->content->in($lang, true)->find($urlPath);
    }

    /** View data for the language tabs of the edit form. */
    private function languageData(?string $lang): array
    {
        return [
            'editLang'      => $lang,
            'editLanguages' => $this->languages?->all() ?? [],
        ];
    }

    // ─── List ───

    public function index(Request $request, Response $response): Response
    {
        $tree = $this->accessibleTree($this->buildTree());

        $params      = $request->getQueryParams();
        $view        = in_array($params['view'] ?? null, ['structure', 'streams'], true) ? $params['view'] : 'structure';
        $streamParam = is_string($params['stream'] ?? null) ? $params['stream'] : null;

        // Flat list of stream nodes (pages with AllowedChildTemplates) in tree
        // order, for the Streams tab. Grouped streams belong to their group's
        // tab — except the one a link asked for.
        $streams = [];
        $activeStream = null;
        if ($view === 'streams') {
            $this->collectStreamNodes($tree, $streams);
            $streams = array_values(array_filter(
                $streams,
                fn (array $node) => !($node['locked'] ?? false)
                    && ($node['page']->urlPath === $streamParam
                        || $this->groups?->groupOfPage($node['page']->urlPath) === null),
            ));
            // Only the selected stream (else the first) is rendered — one page of records.
            $activeStream = $streams === [] ? null : ($this->indexOfStream($streams, $streamParam) ?? 0);
            if ($activeStream !== null) {
                $node = $streams[$activeStream];
                $streams[$activeStream] = $this->withRecords(
                    $node,
                    $params,
                    $this->adminPath . '/pages',
                    ['view' => 'streams', 'stream' => $node['page']->urlPath],
                );
            }
        }

        $activeNav = $view === 'streams' ? 'streams' : 'pages';
        if ($view === 'streams' && $streamParam !== null
            && ($group = $this->groups?->groupOfPage($streamParam)) !== null) {
            $activeNav = 'group-' . $group['id'];
        }

        return $this->twig->render($response, '@admin/pages/list.twig', [
            'tree'          => $view === 'structure' ? $tree : [],
            'streams'       => $streams,
            'activeStreamIdx' => $activeStream,
            'pageGroups'    => $this->pageGroupBadges(),
            'csrf'          => $this->csrfFields($request),
            'currentView'   => $view,
            'activeStream'  => $streamParam,
            'activeNav'     => $activeNav,
            'rootOrder'     => $this->content->childOrderOf('/'),
            'noReorder'     => $this->restricted(),
        ]);
    }

    /** @param list<array> $streams */
    private function indexOfStream(array $streams, ?string $urlPath): ?int
    {
        foreach ($streams as $i => $node) {
            if ($node['page']->urlPath === $urlPath) {
                return $i;
            }
        }
        return null;
    }

    // ─── Group tab ───

    /**
     * A menu group: the subtrees of its pages (drag & drop works as in the
     * Structure tree), its streams' records (one page each; `?stream=` picks
     * the stream the paging / filter parameters apply to), then its collections.
     */
    public function group(Request $request, Response $response, array $args): Response
    {
        $group = $this->groups?->find((string) ($args['group'] ?? ''));
        if ($group === null) {
            return $response->withStatus(404);
        }
        // Only the members this user may open (group roles + own roles).
        $group = $this->groups->accessibleMembers($group);
        if ($group === null) {
            return $this->forbidden($response);
        }

        $params = $request->getQueryParams();
        $target = is_string($params['stream'] ?? null) ? $params['stream'] : null;

        // Stream roots get the records panel, other roots their subtree.
        $roots   = [];
        $streams = [];
        $tree    = $this->accessibleTree($this->buildTree());
        foreach ($group['pages'] as $member) {
            // A member inside a stream is not in the tree (streams are not expanded).
            $node = $this->findNode($tree, $member['path'])
                ?? (($page = $this->content->find($member['path'])) !== null ? $this->accessibleNode($this->treeNode($page)) : null);
            if ($node !== null && $node['isStream']) {
                $path      = $node['page']->urlPath;
                $streams[] = $this->withRecords(
                    $node,
                    $path === $target ? $params : [],
                    $this->adminPath . '/groups/' . $group['id'],
                    ['stream' => $path],
                );
            } elseif ($node !== null) {
                $roots[] = $node;
            }
        }

        return $this->twig->render($response, '@admin/pages/list.twig', [
            'tree'             => $roots,
            'streams'          => $streams,
            'activeStreamIdx'  => null,
            'pageGroups'       => [],
            'group'            => $group,
            'groupCollections' => $this->groups->memberCollections($group),
            'csrf'             => $this->csrfFields($request),
            'currentView'      => 'group',
            'activeStream'     => $target,
            'activeNav'        => 'group-' . $group['id'],
            'noReorder'        => $this->restricted(),
        ]);
    }

    /**
     * A stream node plus one page of its records (StreamRecords) and the
     * links of its records panel: pager, direction, clear, the filter form's
     * action + fixed fields. $base / $fixed = the view URL the panel lives on.
     *
     * @param array<string, mixed>  $params request query parameters for this stream
     * @param array<string, string> $fixed  parameters every link of the panel keeps
     */
    private function withRecords(array $node, array $params, string $base, array $fixed): array
    {
        $this->streamRecords ??= new StreamRecords(
            $this->content,
            $this->templateBlocks,
            $this->fieldOptions,
            $this->groups !== null || $this->restricted()
                ? fn (string $path, ?Page $page = null): bool => $page !== null ? $this->maySee($page) : $this->mayOpen($path)
                : null,
            // `updated` column: the page's Updated: value, else its index mtime (as the panel's Updated cell).
            fn (Page $p): ?int => ($p->updated !== null && $p->updated !== '' ? (strtotime($p->updated) ?: null) : null)
                ?? $this->content->indexedMtime($p),
        );
        $rec    = $this->streamRecords->query($node['page'], $params);
        $p      = $rec['params'];
        $anchor = '#records-' . (trim(preg_replace('/[^a-z0-9]+/i', '-', $node['page']->urlPath) ?? '', '-') ?: 'root');
        $url    = function (array $override) use ($base, $fixed, $p, $anchor): string {
            $qs = http_build_query($fixed, '', '&', PHP_QUERY_RFC3986);
            $more = StreamRecords::queryString($p, $override);
            return $base . '?' . $qs . ($more !== '' ? '&' . $more : '') . $anchor;
        };

        $result = $rec['result'];
        $rows = [];
        foreach ($result->items as $page) {
            $rows[] = [
                'page'    => $page,
                'mtime'   => $page->updated ? null : $this->content->indexedMtime($page),
                'version' => $rec['mode'] === PageOrder::CUSTOM ? ContentVersion::of($page->filePath) : null,
                'subtreeCount' => count($this->content->subtreePaths($page)),
            ];
        }
        // Positions in the stream's full custom order (for "Move to position").
        $positions = [];
        if ($rec['mode'] === PageOrder::CUSTOM) {
            $wanted = array_flip(array_map(static fn (Page $pg): string => $pg->urlPath, $result->items));
            foreach ($this->content->records($node['page']->urlPath) as $i => $pg) {
                if (isset($wanted[$pg->urlPath])) {
                    $positions[$pg->urlPath] = $i + 1;
                }
            }
        }

        $node['records'] = $rec + [
            'rows'       => $rows,
            'positions'  => $positions,
            'anchor'     => substr($anchor, 1),
            'formAction' => $base . $anchor,
            'formFixed'  => $fixed + array_filter(['dir' => $p['dir'], 'sort' => $p['sort']]),
            ...ListFilters::pager($result, $url),
            'clearUrl'   => $url(['state' => '', 'template' => '', 'q' => '', 'f' => [], 'page' => 1]),
            'dirUrls'    => [
                'defined'  => $url(['dir' => '', 'page' => 1, 'sort' => '']),
                'reversed' => $url(['dir' => 'reversed', 'page' => 1, 'sort' => '']),
            ],
            // Column headers (`list:` of the child template): asc first, the active one toggles.
            'sortUrls'   => array_combine(
                array_map(fn (array $c): string => $c['key'], $rec['columns'] ?? []),
                array_map(fn (array $c): string => $url(['page' => 1, 'sort' => (
                    $rec['sort'] !== null && $rec['sort']['key'] === $c['key'] && $rec['sort']['dir'] === 'asc' ? '-' : ''
                ) . $c['key']]), $rec['columns'] ?? []),
            ),
            'sortResetUrl' => $url(['page' => 1, 'sort' => '']),
            'stateUrls'  => array_map(fn (string $s): string => $url(['state' => $s, 'page' => 1]), array_combine(StreamRecords::STATES, StreamRecords::STATES)),
        ];
        return $node;
    }

    /** @param list<array> $nodes */
    private function findNode(array $nodes, string $urlPath): ?array
    {
        foreach ($nodes as $node) {
            if ($node['page']->urlPath === $urlPath) {
                return $node;
            }
            $found = $this->findNode($node['children'], $urlPath);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /**
     * Group badges for the Structure tree, keyed by the URL path of each
     * page that roots a group's subtree.
     *
     * @return array<string, array{label: string, url: ?string}>
     */
    private function pageGroupBadges(): array
    {
        $badges = [];
        foreach ($this->groups?->all() ?? [] as $group) {
            foreach ($group['pages'] as $member) {
                $badges[$member['path']] = [
                    'label' => $group['label'],
                    'url'   => $this->groups->accessibleMembers($group) !== null ? $this->adminPath . '/groups/' . $group['id'] : null,
                ];
            }
        }
        return $badges;
    }

    /**
     * Sidebar tab + "cancel" target for a page form. $pagePath is the page
     * itself (edit) or its parent (new page). A page in a group keeps its
     * group's tab highlighted; stream records keep Streams highlighted.
     *
     * @return array{activeNav: string, cancelUrl: string}
     */
    private function navContext(?Page $parentPage, ?string $pagePath = null): array
    {
        $pagePath ??= $parentPage?->urlPath;
        $group = $pagePath !== null ? $this->groups?->groupOfPage($pagePath) : null;
        if ($group !== null && $this->groups->accessibleMembers($group) !== null) {
            return [
                'activeNav' => 'group-' . $group['id'],
                'cancelUrl' => $this->adminPath . '/groups/' . $group['id'],
            ];
        }
        if ($parentPage !== null && !empty($parentPage->allowedChildTemplates)) {
            return [
                'activeNav' => 'streams',
                'cancelUrl' => $this->adminPath . '/pages?view=streams&stream=' . rawurlencode($parentPage->urlPath),
            ];
        }
        return ['activeNav' => 'pages', 'cancelUrl' => $this->adminPath . '/pages'];
    }

    // ─── Reorder (drag & drop) ───

    public function reorder(Request $request, Response $response): Response
    {
        // The client posts this as multipart/form-data (so the CSRF token rides
        // along as a normal field), so the parsed body is authoritative.
        $data = (array) $request->getParsedBody();

        $parentUrl = (string) ($data['parent'] ?? '/');
        $order     = (array) ($data['order'] ?? []);
        $moved     = isset($data['moved']) && is_array($data['moved']) ? $data['moved'] : null;

        // The target list (its order is written) and, for a move, the moved
        // subtree must be the user's to change.
        $denied = ['ok' => false, 'error' => 'You may not change these pages.', 'forbidden' => true];
        // The tree's order and place are the live site's: editors only.
        if (!$this->mayCreateUnder($parentUrl) || $this->restricted()) {
            return $this->json($response->withStatus(403), $denied);
        }

        // Optimistic locking: `versions[<slug>]` = the version of each listed
        // page as the tree / records view showed it (ContentVersion). A page
        // this request would move or write whose file changed since ⇒ 409,
        // nothing changed; the client reloads with a notice.
        $versions = isset($data['versions']) && is_array($data['versions']) ? $data['versions'] : [];

        try {
            $movedPage = null;
            if ($moved !== null && !empty($moved['from'])) {
                $movedPage = $this->content->find((string) $moved['from']);
                if ($movedPage === null) {
                    return $this->json($response->withStatus(409), ['ok' => false, 'error' => 'Source page not found.', 'conflict' => true]);
                }
                if (!$this->mayOpenSubtree($movedPage->urlPath)) {
                    return $this->json($response->withStatus(403), $denied);
                }
            }

            // Only a custom order is kept by hand; a date / title order is computed.
            if ($this->content->childOrderOf($parentUrl) !== PageOrder::CUSTOM) {
                if ($moved === null) {
                    return $this->json($response->withStatus(409), ['ok' => false, 'error' => 'This page orders its children automatically (ChildOrder); only ChildOrder: custom can be reordered by hand.']);
                }
                $order = [];
            }

            // A paged / filtered records view posts only what it shows:
            // `scope=window` ⇒ those records swap among their own positions
            // in the full order; `place` + `position` ⇒ one record moves to
            // that (1-based) position — across pages.
            $children = null;
            if ($order !== [] && ($data['scope'] ?? '') === 'window') {
                $children = $this->content->records($parentUrl);
                $order    = $this->windowOrder(array_map(static fn (Page $p): string => $p->slug, $children), array_map('strval', $order));
            } elseif ($moved === null && isset($data['place'], $data['position'])) {
                $children = $this->content->records($parentUrl);
                $slugs    = array_values(array_filter(array_map(static fn (Page $p): string => $p->slug, $children), static fn (string $s): bool => $s !== (string) $data['place']));
                if (count($slugs) === count($children)) {
                    return $this->json($response->withStatus(404), ['ok' => false, 'error' => 'Page not found.']);
                }
                array_splice($slugs, max(0, min(count($slugs), (int) $data['position'] - 1)), 0, [(string) $data['place']]);
                $order = $slugs;
            }

            // Sort: 10, 20, … — only pages whose value changes are written
            // (the moved page is written once it is there).
            $bySlug = [];
            foreach ($children ?? [] as $child) {
                $bySlug[$child->slug] = $child;
            }
            $writes = [];
            $step   = 10;
            foreach ($order as $idx => $slug) {
                $slug = (string) $slug;
                if ($slug === '') {
                    continue;
                }
                if ($movedPage !== null && $slug === $movedPage->slug) {
                    $writes[] = [null, ($idx + 1) * $step];
                    continue;
                }
                $childUrl = ($parentUrl === '/' ? '' : rtrim($parentUrl, '/')) . '/' . $slug;
                $page = $bySlug[$slug] ?? $this->content->find($childUrl);
                // A sibling the user may not open keeps its Sort: value.
                if ($page === null || $page->sort === ($idx + 1) * $step || !$this->mayOpen($page->urlPath)) {
                    continue;
                }
                $writes[] = [$page, ($idx + 1) * $step];
            }

            $stale = [];
            if ($movedPage !== null && self::staleVersion($versions, $movedPage)) {
                $stale[] = $movedPage->urlPath;
            }
            foreach ($writes as [$page]) {
                if ($page !== null && self::staleVersion($versions, $page)) {
                    $stale[] = $page->urlPath;
                }
            }
            if ($stale !== []) {
                return $this->json($response->withStatus(409), ['ok' => false, 'conflict' => true, 'pages' => $stale,
                    'error' => 'These pages were changed by someone else since the list was loaded: ' . implode(', ', $stale)]);
            }

            if ($movedPage !== null) {
                $previousPath = $movedPage->urlPath;
                try {
                    $this->content->move($movedPage, $parentUrl);
                } catch (\RuntimeException $e) {
                    throw new \RuntimeException($this->childTemplateError($parentUrl, $movedPage->template) ?? $e->getMessage(), 0, $e);
                }
                if ($movedPage->urlPath !== $previousPath) {
                    // `redirect=0`: the editor declined a redirect from the old
                    // address (the redirects plugin asks on a drag & drop move).
                    $movedEvent = ['path' => $movedPage->urlPath, 'previous_path' => $previousPath,
                        'redirect' => (string) ($data['redirect'] ?? '1') !== '0'];
                }
            }

            $written = $sorted = [];
            try {
                foreach ($writes as [$page, $sort]) {
                    $page ??= $movedPage;
                    if ($page === null || $page->sort === $sort) {
                        continue;
                    }
                    $sorted[]   = [$page, $page->sort];
                    $page->sort = $sort;
                    $this->content->save($page);
                    $written[$page->slug] = $page;
                }
            } catch (\Throwable $e) {
                $this->undoReorder($sorted, $movedPage, $movedEvent ?? null);
                throw $e;
            }
            if ($movedPage !== null) {
                $written[$movedPage->slug] = $movedPage;
            }

            $this->cache->flush();
            if (isset($movedEvent)) {
                $this->moves?->record($movedEvent['previous_path'], $movedEvent['path']);
                $this->events?->dispatch('page.moved', $movedEvent);
            }
            // The new versions of what was written, so the tree's next drag
            // (no reload) carries current ones.
            return $this->json($response, ['ok' => true,
                'versions' => array_map(static fn (Page $p): string => ContentVersion::of($p->filePath), $written)]);
        } catch (\Throwable $e) {
            return $this->json($response->withStatus(422), ['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A reorder stopped half way (a `Sort:` could not be written): the
     * positions written so far go back as far as the disk allows, and the
     * moved page returns to its parent.
     *
     * @param list<array{0: Page, 1: ?int}> $sorted pages touched, with their previous Sort; the last one was not written
     * @param array{path: string, previous_path: string, redirect: bool}|null $moved
     */
    private function undoReorder(array $sorted, ?Page $movedPage, ?array $moved): void
    {
        array_pop($sorted);
        foreach ($sorted as [$page, $sort]) {
            $page->sort = $sort;
            try {
                $this->content->save($page);
            } catch (\Throwable) {
                // Its new position stays; nothing but the order differs.
            }
        }
        if ($movedPage !== null && $moved !== null) {
            $previous = $moved['previous_path'];
            $this->undoMove($movedPage, $previous,
                fn () => $this->content->move($movedPage, rtrim(dirname($previous), '/') ?: '/'), $moved['redirect']);
        } else {
            $this->cache->flush();
        }
    }

    /** A version posted for $page (by slug) that is not its file's current one. */
    private static function staleVersion(array $versions, Page $page): bool
    {
        $posted = $versions[$page->slug] ?? null;
        return is_string($posted) && $posted !== '' && !hash_equals(ContentVersion::of($page->filePath), $posted);
    }

    /**
     * The full order of $all after the records of $window (a page of the
     * records view, as the editor left it) were rearranged: they keep the
     * positions they held, in their new order. Slugs not in $all are ignored.
     *
     * @param list<string> $all    current order of every child
     * @param list<string> $window the shown records in their new order
     * @return list<string>
     */
    private function windowOrder(array $all, array $window): array
    {
        $index  = array_flip($all);
        $window = array_values(array_unique(array_filter($window, static fn (string $s): bool => isset($index[$s]))));
        $slots  = array_map(static fn (string $s): int => $index[$s], $window);
        sort($slots);
        foreach ($slots as $i => $slot) {
            $all[$slot] = $window[$i];
        }
        return $all;
    }

    /** These answers escape slashes and non-ASCII text. */
    private function jsonFlags(): int
    {
        return 0;
    }

    /**
     * The page tree from the content index, without reading content files.
     * A stream's records are not part of it: a stream node carries its
     * record count, drafts (not live) and the first three records only
     * (`preview`). Each node: {page, children, isStream, childOrder,
     * childCount, draftCount, preview, mtime}.
     *
     * @return list<array<string, mixed>>
     */
    private function buildTree(): array
    {
        $root = $this->content->find('/');
        if ($root === null) {
            return $this->treeNodes('/');
        }
        $node = $this->treeNode($root);
        return [$node];
    }

    /** @return list<array<string, mixed>> */
    private function treeNodes(string $parentUrl): array
    {
        return array_map($this->treeNode(...), $this->content->records($parentUrl));
    }

    /** @return array<string, mixed> */
    private function treeNode(Page $page): array
    {
        $isStream = !empty($page->allowedChildTemplates);
        $node = [
            'page'       => $page,
            'children'   => [],
            'isStream'   => $isStream,
            'childOrder' => $page->childOrderMode(),
            'childCount' => 0,
            'draftCount' => 0,
            'preview'    => [],
            // "Updated" column fallback for pages without an Updated: value.
            'mtime'      => $page->updated ? null : $this->content->indexedMtime($page),
            // Posted back with a drag & drop (reorder's optimistic locking).
            'version'    => ContentVersion::of($page->filePath),
            // Sub-pages a delete removes with it (the confirm says so).
            'subtreeCount' => $page->urlPath === '/' ? 0 : count($this->content->subtreePaths($page)),
        ];
        if ($isStream) {
            $records = $this->content->records($page->urlPath);
            $node['childCount'] = count($records);
            foreach ($records as $i => $child) {
                if (!$child->isLive()) {
                    $node['draftCount']++;
                }
                if ($i < 3) {
                    $node['preview'][] = ['page' => $child, 'mtime' => $child->updated ? null : $this->content->indexedMtime($child)];
                }
            }
            return $node;
        }
        $node['children']   = $page->urlPath === '/' ? $this->treeNodes('/') : $this->treeNodes($page->urlPath);
        $node['childCount'] = count($node['children']);
        foreach ($node['children'] as $child) {
            if (!$child['page']->isLive()) {
                $node['draftCount']++;
            }
        }
        return $node;
    }

    /**
     * Walk the tree depth-first and collect all stream nodes into $out.
     *
     * @param list<array> $nodes
     * @param list<array> $out
     */
    private function collectStreamNodes(array $nodes, array &$out): void
    {
        foreach ($nodes as $node) {
            if ($node['isStream']) {
                $out[] = $node;
            }
            $this->collectStreamNodes($node['children'], $out);
        }
    }

    /**
     * The tree without the pages the user may not open: such a page is left
     * out with its subtree, unless a page below it is open to them (its own
     * group / roles) — then it stays as a `locked` row (title only, no
     * links or actions) to keep the path. Stream previews drop such records.
     *
     * @param list<array<string, mixed>> $nodes
     * @return list<array<string, mixed>>
     */
    private function accessibleTree(array $nodes): array
    {
        if ($this->groups === null && !$this->restricted()) {
            return $nodes;
        }
        $out = [];
        foreach ($nodes as $node) {
            $node = $this->accessibleNode($node);
            if ($node !== null) {
                $out[] = $node;
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function accessibleNode(array $node): ?array
    {
        if ($this->groups === null && !$this->restricted()) {
            return $node;
        }
        $open = $this->maySee($node['page']);
        $node['children'] = $this->accessibleTree($node['children']);
        if ($node['isStream']) {
            if (!$open) {
                return null;
            }
            $node['preview'] = array_values(array_filter(
                $node['preview'],
                fn (array $row): bool => $this->maySee($row['page']),
            ));
            return $node;
        }
        if (!$open) {
            if ($node['children'] === []) {
                return null;
            }
            $node['locked'] = true;
        }
        $node['childCount'] = count($node['children']);
        return $node;
    }

    // ─── Templates API (used by the parent-change JS) ───

    public function templatesForParent(Request $request, Response $response): Response
    {
        $parentUrl  = (string) ($request->getQueryParams()['parent'] ?? '/');
        if (!$this->mayCreateUnder($parentUrl)) {
            return $this->json($response->withStatus(403), ['error' => 'forbidden', 'templates' => []]);
        }
        $parentPage = $this->content->find($parentUrl);
        $templates  = $this->availablePageTemplates($parentPage);
        $labels     = $headings = [];
        foreach ($templates as $name) {
            $labels[$name]   = $this->templateBlocks->label($name);
            $headings[$name] = $this->newHeading($name, $parentUrl, $parentPage);
        }
        return $this->json($response, [
            'templates' => $templates,
            'labels'    => (object) $labels,
            'headings'  => (object) $headings,
        ]);
    }

    // ─── Create ───

    public function createForm(Request $request, Response $response): Response
    {
        $given             = (string) ($request->getQueryParams()['parent'] ?? '');
        $preselectedParent = $given !== '' ? $given : '/';
        $parentPage        = $this->content->find($preselectedParent);
        if ($preselectedParent !== '/' && $parentPage === null) {
            $preselectedParent = '/';
        }
        if (!$this->mayCreateUnder($preselectedParent)) {
            return $this->forbidden($response);
        }

        // The palette and pre-seeded blocks follow the template the form will
        // open with — the one the <select> marks as selected (see edit.twig).
        $template = $this->initialTemplate($this->availablePageTemplates($parentPage));

        $page = new Page(slug: '', title: '', body: '', template: $template);

        return $this->twig->render($response, '@admin/pages/edit.twig', [
            'mode'               => 'new',
            'page'               => $page,
            'placement'          => $this->newPlacement($template, $preselectedParent, $parentPage, $given !== '' && $parentPage !== null),
            'blocks'             => $this->seedBlocks($template),
            ...$this->editorData($page),
            ...$this->reviewData($page),
            'readOnly'           => false,
            'csrf'               => $this->csrfFields($request),
            ...$this->navContext($parentPage),
        ]);
    }

    /**
     * The template a fresh "new page" form opens with: 'page' when available,
     * otherwise the first available template, falling back to 'page'.
     *
     * @param list<string> $availableTemplates
     */
    private function initialTemplate(array $availableTemplates): string
    {
        if ($availableTemplates === [] || in_array('page', $availableTemplates, true)) {
            return 'page';
        }
        return $availableTemplates[0];
    }

    /**
     * Initial block list for a NEW page of $template. When the template's
     * manifest declares DefaultBlocks, pre-insert those (with their schema
     * default field values, so each matches a manually added block). Otherwise
     * keep the historic default of a single empty text block.
     *
     * @return list<array<string, mixed>>
     */
    private function seedBlocks(string $template): array
    {
        $defaults = $this->templateBlocks->defaultBlocks($template);
        if ($defaults === []) {
            return [['type' => 'text', 'body' => '']];
        }
        return array_map(fn (string $type): array => $this->blocks->defaults($type), $defaults);
    }

    public function store(Request $request, Response $response): Response
    {
        $data      = (array) $request->getParsedBody();
        $title     = trim((string) ($data['title'] ?? ''));
        $rawSlug   = trim((string) ($data['slug'] ?? ''));
        $parentUrl = trim((string) ($data['parent'] ?? '/'));

        if (!$this->mayCreateUnder($parentUrl)) {
            return $this->forbidden($response);
        }
        $parentPage = $this->content->find($parentUrl);

        $template = $this->safeTemplate((string) ($data['template'] ?? 'page'), $parentPage);
        $allowedChildTemplates = $this->parseTemplateList((string) ($data['allowed_child_templates'] ?? ''));

        if ($title === '' && !self::switchingTemplate($data)) {
            return $response->withStatus(422);
        }

        $error      = $this->childTemplateError($parentUrl, $template);
        $visibility = $this->reviewedVisibility($data, Visibility::DRAFT, Visibility::fromForm($data));
        $errorKey   = Visibility::validate($visibility['publishAt'] ?? null, $visibility['expireAt'] ?? null);

        $draft = new Page(
            slug: $rawSlug,
            title: $title,
            body: (string) ($data['body'] ?? ''),
            metatitle: trim((string) ($data['metatitle'] ?? '')) ?: null,
            template: $template,
            publishedAt: Visibility::normalizeInput((string) ($data['published_at'] ?? '')),
            allowedChildTemplates: $allowedChildTemplates,
        );
        $this->applyVisibility($draft, $visibility);
        $this->pageFields->apply($draft, $this->postedFields($data));
        $switching = self::switchingTemplate($data);
        $missing   = $switching ? [] : $this->requiredMissing($draft, null);

        if ($switching || $error !== null || $errorKey !== null || $missing !== []) {
            $this->pluginFields?->apply($draft, $this->postedFields($data));
            // An untouched builder (`reseed`) starts over with the new
            // template's default blocks; edited blocks are kept.
            $blocks = $switching && !empty($data['reseed'])
                ? $this->seedBlocks($template)
                : $this->formBlocks($draft->body);
            $vars = $switching
                ? ['templateSwitched' => true]
                : ['error' => $error, 'errorKey' => $errorKey, 'requiredMissing' => $missing];
            return $this->twig->render($response->withStatus($switching ? 200 : 422), '@admin/pages/edit.twig', [
                'mode'               => 'new',
                'page'               => $draft,
                'placement'          => $this->newPlacement($template, $parentUrl, $parentPage, !empty($data['parent_given'])),
                'blocks'             => $blocks,
                ...$this->editorData($draft),
                ...$this->reviewData($draft),
                'readOnly'           => false,
                ...$vars,
                'csrf'               => $this->csrfFields($request),
                ...$this->navContext($parentPage),
            ]);
        }

        $slug = $rawSlug !== '' ? Slug::sanitize($rawSlug) : Slug::fromTitle($title);
        if ($slug === '') {
            $slug = 'page-' . substr(bin2hex(random_bytes(3)), 0, 6);
        }

        // Resolve physical save directory
        $childrenDir = $this->content->childrenDirForUrl($parentUrl);
        @mkdir($childrenDir, 0775, true);

        // Each page lives in its own directory named after the slug;
        // the content file inside is named after the template.
        $pageDir = rtrim($childrenDir, '/') . '/' . $slug;
        // A taken slug gets -2, -3, … like a collection item's.
        for ($base = $slug, $i = 2; is_dir($pageDir); $i++) {
            $slug    = $base . '-' . $i;
            $pageDir = rtrim($childrenDir, '/') . '/' . $slug;
        }
        $filePath = $pageDir . '/' . $template . '.txt';

        $page = new Page(
            slug:        $slug,
            title:       $title,
            body:        (string) ($data['body'] ?? ''),
            metatitle:   trim((string) ($data['metatitle'] ?? '')) ?: null,
            template:    $template,
            publishedAt: Visibility::normalizeInput((string) ($data['published_at'] ?? '')),
            allowedChildTemplates: $allowedChildTemplates,
        );
        $this->applyVisibility($page, $visibility);
        $this->pageFields->apply($page, $this->postedFields($data));
        $this->pluginFields?->apply($page, $this->postedFields($data));
        // Who created it: a contributor's "own" content (ContentRights).
        $page->createdBy = $this->rights?->userId();

        $this->content->save($page, $filePath);
        $this->cache->flush();

        $newUrl  = rtrim($parentUrl === '/' ? '' : $parentUrl, '/') . '/' . $slug;
        $this->events?->dispatch('page.saved', $this->pagePayload($page, $newUrl) + ['created' => true]);
        $this->dispatchReview($page, Visibility::DRAFT, $this->pagePayload($page, $newUrl));
        $editKey = ltrim($newUrl, '/');
        return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/pages/' . $editKey . '/edit');
    }

    // ─── Edit / Update ───

    public function editForm(Request $request, Response $response, array $args): Response
    {
        $urlPath = $this->argsToUrlPath($args);
        $lang    = $this->editLang($request);
        $page    = $this->findFor($urlPath, $lang);

        if ($page === null) {
            return $response->withStatus(404);
        }
        if (!$this->maySee($page)) {
            return $this->forbidden($response);
        }

        // Its author's own live page: the form opens their pending revision (0.57).
        if ($this->rights?->mayRevisePage($page) && ($proposed = $this->content->withRevision($page)) !== null) {
            $page = $proposed;
        }

        // `?from=default` on a translation: the form starts from the default
        // text (nothing is stored until it is saved).
        $extra = [];
        if ($lang !== null && $page->translated && ($request->getQueryParams()['from'] ?? '') === 'default'
            && ($default = $this->content->in('')->find($urlPath)) !== null) {
            $page->title     = $default->title;
            $page->metatitle = $default->metatitle;
            $page->body      = $default->body;
            $copied = [
                ...$this->translatableFields($page->template),
                ...($this->pluginFields?->definitionsFor($page, true) ?? []),
            ];
            foreach ($copied as $field) {
                $key = strtolower((string) $field['name']);
                if (array_key_exists($key, $default->extra)) {
                    $page->extra[$key] = $default->extra[$key];
                } else {
                    unset($page->extra[$key]);
                }
            }
            $extra['fromDefault'] = true;
        }
        // `?version=<id>`: the form filled with an earlier version (0.61);
        // nothing is stored until it is saved.
        $wanted = $request->getQueryParams()['version'] ?? null;
        if (is_string($wanted) && $this->mayEdit($page)
            && ($version = $this->content->history()?->version($page->filePath, $lang ?? '', $wanted)) !== null) {
            $page = $this->atVersion($page, $version);
            $extra['fromVersion'] = $version;
        }
        if (($request->getQueryParams()['restored'] ?? '') === '1') {
            $extra['restored'] = true;
        }

        // A delete refused because the page changed since its form was opened.
        if (($request->getQueryParams()['conflict'] ?? '') === 'delete') {
            $extra['deleteConflict'] = true;
        }
        // After a revision action (REVISION_NOTICES).
        $notice = (string) ($request->getQueryParams()['revision'] ?? '');
        if (in_array($notice, self::REVISION_NOTICES, true)) {
            $extra['revisionNotice'] = $notice;
        }

        return $this->renderEditForm($request, $response, $page, $lang, $extra);
    }

    /**
     * The edit form of an existing page — in the default language or as the
     * translation $lang (no template choice there); $extra = error variables.
     */
    private function renderEditForm(Request $request, Response $response, Page $page, ?string $lang, array $extra = []): Response
    {
        $parentPage = $this->parentPageOf($page->urlPath);
        $editKey    = $page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/');

        // A translation out of step with the default block structure (stored
        // before the lock, or the default changed since) opens re-aligned,
        // with a notice: the form can no longer move, add or remove blocks.
        $structureAligned = false;
        if ($lang !== null && ($default = $this->defaultBody($page)) !== null) {
            $aligned = BlockMerge::align($default, $page->body, $this->blockFieldsOf(), $this->blocks->known(...));
            if ($aligned !== $page->body) {
                $page->body       = BlockMerge::mergeBody($default, $aligned, $this->blockFieldsOf());
                $structureAligned = true;
            }
        }

        return $this->twig->render($response, '@admin/pages/edit.twig', [
            'mode'               => 'edit',
            'structureAligned'   => $structureAligned,
            'page'               => $page,
            'breadcrumb'         => $this->breadcrumbFor($page->urlPath),
            'blocks'             => $this->formBlocks($page->body),
            ...$this->editorData($page, $lang),
            'placement'          => $lang === null ? $this->editPlacement($page, $parentPage) : null,
            'csrf'               => $this->csrfFields($request),
            ...$this->navContext($parentPage, $page->urlPath),
            ...$this->languageData($lang),
            // Optimistic locking: the version of the file this form edits
            // (a revising contributor's: their revision, once there is one).
            'baseVersion'        => ContentVersion::of($this->formFile($page, $lang)),
            ...$this->revisionData($page, $lang),
            'reloadUrl'          => $this->adminPath . '/pages/' . $editKey . '/edit' . ($lang !== null ? '?lang=' . rawurlencode($lang) : ''),
            'pageFiles'          => $this->media?->filesForPage($page) ?? [],
            'usedBy'             => $this->usedByRows('page', $page->urlPath, $lang),
            'subtreeCount'       => $lang === null && $page->urlPath !== '/' ? count($this->content->subtreePaths($page)) : 0,
            'original'           => $lang !== null ? $this->originalValues($page) : null,
            ...$this->reviewData($page),
            ...$this->historyLink($page, $lang),
            ...$extra,
        ]);
    }

    /**
     * "Used by" card: pages and items pointing at the target through a
     * select field, in the edited language, with their edit URLs. A broken
     * relation store never breaks the form.
     *
     * @return list<array<string, mixed>>
     */
    private function usedByRows(string $kind, string $target, ?string $lang): array
    {
        if ($this->usedBy === null) {
            return [];
        }
        try {
            $rows = ($this->usedBy)($kind, $target, $lang ?? '');
        } catch (\Throwable) {
            return [];
        }
        return self::withEditUrls($rows, $this->adminPath, $lang, $this->groups);
    }

    /**
     * Rows of the "Used by" card. A referrer the user may not open (group /
     * own roles) is counted but shown without title, path or link
     * (`hidden`), so the delete warning still tells them the item is used.
     *
     * @param list<array<string, mixed>> $rows ContentQuery::usedBy()
     * @return list<array<string, mixed>>
     */
    public static function withEditUrls(array $rows, string $adminPath, ?string $lang, ?NavGroups $groups = null): array
    {
        $q = $lang !== null && $lang !== '' ? '?lang=' . rawurlencode($lang) : '';
        foreach ($rows as &$row) {
            $row['hidden'] = $groups !== null && !($row['kind'] === 'page'
                ? $groups->canAccessPage($row['path'])
                : $groups->canAccessCollection($row['collection']));
            if ($row['hidden']) {
                $row['title'] = '';
                $row['url']   = null;
                $row['state'] = '';
                $row['page']  = null;
                $row['item']  = null;
                continue;
            }
            if ($row['kind'] === 'page') {
                $key          = $row['path'] === '/' ? '~' : ltrim($row['path'], '/');
                $row['title'] = $row['page']?->title ?? $row['path'];
                $row['url']   = $adminPath . '/pages/' . $key . '/edit' . $q;
                $row['state'] = $row['page']?->state() ?? '';
            } else {
                $row['title'] = $row['item']?->title ?? $row['slug'];
                $row['url']   = $adminPath . '/collections/' . rawurlencode($row['collection']) . '/' . rawurlencode($row['slug']) . '/edit' . $q;
                $row['state'] = $row['item']?->state() ?? '';
            }
        }
        return $rows;
    }

    /**
     * "Show original" on a translation tab: the default language's values of
     * what the translation edits — title, metatitle, translatable page fields,
     * plugin field sections (`<plugin>.<id>` ⇒ values) and the body as blocks
     * (edit.twig pairs them by index + type, like BlockMerge). Null when the
     * page has no default-language file.
     *
     * @return array{title: string, metatitle: string, fields: array<string, mixed>, plugins: array<string, array<string, mixed>>, blocks: list<array<string, mixed>>}|null
     */
    private function originalValues(Page $page): ?array
    {
        $default = $this->content->in('')->find($page->urlPath);
        if ($default === null) {
            return null;
        }
        $plugins = [];
        foreach ($this->pluginFields?->sectionsFor($default, true) ?? [] as $section) {
            $plugins[$section['plugin'] . '.' . $section['id']] = $this->pageFields->values($default, $section['fields']);
        }
        return [
            'title'     => $default->title,
            'metatitle' => (string) $default->metatitle,
            'fields'    => $this->pageFields->values($default, $this->translatableFields($page->template)),
            'plugins'   => $plugins,
            'blocks'    => $this->formBlocks($default->body),
        ];
    }

    /**
     * The body's blocks for the page builder. An element without a `type`
     * that has only a `body` renders as text, so it opens as a text block;
     * the form shows any other element that is no block as a placeholder and
     * posts it back unchanged (_block_item.twig).
     *
     * @return list<mixed>
     */
    private function formBlocks(string $body): array
    {
        return array_map(
            static fn (mixed $b): mixed => is_array($b) && array_keys($b) === ['body'] && is_scalar($b['body'])
                ? ['type' => 'text'] + $b
                : $b,
            $this->renderer->parseBlocks($body),
        );
    }

    /** The content file a save of $page writes: the translation's in $lang, else the page's own. */
    private function versionedFile(Page $page, ?string $lang): ?string
    {
        if ($lang === null) {
            return $page->filePath;
        }
        return $page->translated ? $page->translationFile : null;
    }

    /**
     * The form was posted to switch the template (`retemplate`, after the
     * editor confirmed it in edit.twig): re-render it, store nothing.
     */
    private static function switchingTemplate(array $data): bool
    {
        return !empty($data['retemplate']);
    }

    /** A re-rendered form keeps the version it was opened with, so a later save still detects a conflict. */
    private static function postedVersion(array $data): array
    {
        $base = trim((string) ($data['base_version'] ?? ''));
        return $base === '' || !empty($data['force_overwrite']) ? [] : ['baseVersion' => $base];
    }

    /** A re-rendered form keeps the slug typed into it (the page itself still has the old one). */
    private static function postedSlug(array $data): array
    {
        return isset($data['slug']) && is_scalar($data['slug']) ? ['postedSlug' => trim((string) $data['slug'])] : [];
    }

    /**
     * The file changed since the form was opened (ContentVersion): re-render
     * the form with the editor's input, a notice and "overwrite anyway" (409).
     */
    private function conflictForm(Request $request, Response $response, Page $page, ?string $lang, array $data): Response
    {
        return $this->renderEditForm($request, $response->withStatus(409), $page, $lang, [
            'conflict'     => true,
            'conflictDiff' => $this->conflictDiff($page, $lang, (string) $data['base_version']),
            'baseVersion'  => (string) $data['base_version'],
        ] + ($lang === null ? self::postedSlug($data) : []));
    }

    /**
     * The page that was at $urlPath before a move / rename in the admin
     * (PageMoves), in $lang (null = default); null when none is recorded or
     * nothing is there now.
     */
    private function movedPage(string $urlPath, ?string $lang): ?Page
    {
        $to = $this->moves?->resolve($urlPath);
        return $to === null ? null : $this->findFor($to, $lang);
    }

    /**
     * A save posted to the page's old address (moved / renamed since the form
     * was opened): the form again at its new address with the editor's input
     * and a "moved to …" notice (409) — nothing saved. The version the form
     * was opened with is kept: a file changed since (a Sort: written with the
     * move, a rename's save) also shows the conflict notice.
     */
    private function movedForm(Request $request, Response $response, Page $page, ?string $lang, string $from, array $data): Response
    {
        $editKey = $page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/');
        return $this->renderEditForm($request, $response->withStatus(409), $page, $lang, [
            // Changed as well (not only moved): "overwrite anyway" at once.
            'conflict'    => ContentVersion::conflicts($data, $this->formFile($page, $lang)),
            'movedFrom'   => $from,
            'movedUrl'    => $this->adminPath . '/pages/' . $editKey . '/edit' . ($lang !== null ? '?lang=' . rawurlencode($lang) : ''),
        ] + self::postedVersion($data));
    }

    /**
     * Ordered ancestor + self titles for the breadcrumb.
     * @return list<array{title: string, urlPath: string}>
     */
    private function breadcrumbFor(string $urlPath): array
    {
        $crumbs = [];
        $segments = array_values(array_filter(explode('/', trim($urlPath, '/')), 'strlen'));
        $accum = '';
        foreach ($segments as $seg) {
            $accum  .= '/' . $seg;
            $ancestor = $this->content->find($accum);
            $crumbs[] = [
                'title'   => $ancestor?->title ?: $seg,
                'urlPath' => $accum,
            ];
        }
        return $crumbs;
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $urlPath = $this->argsToUrlPath($args);
        if ($this->content->find($urlPath) !== null && !$this->mayOpen($urlPath)) {
            return $this->forbidden($response);
        }
        $lang    = $this->editLang($request);
        if ($lang !== null) {
            return $this->updateTranslation($request, $response, $urlPath, $lang);
        }
        $page    = $this->content->find($urlPath);
        $movedFrom = null;
        if ($page === null && ($page = $this->movedPage($urlPath, null)) !== null) {
            if (!$this->mayOpen($page->urlPath)) {
                return $this->forbidden($response);
            }
            $movedFrom = $urlPath;
        }

        if ($page === null) {
            return $response->withStatus(404);
        }
        // Their own live page: a contributor's save is a pending revision (0.57).
        if ($this->rights?->mayRevisePage($page)) {
            return $this->saveRevision($request, $response, $page, null, $movedFrom);
        }
        // A contributor changes only their own unpublished pages.
        if (!$this->mayEdit($page)) {
            return $this->forbidden($response);
        }
        $before = $page->status;

        $data = (array) $request->getParsedBody();
        $page->title     = trim((string) ($data['title'] ?? $page->title));
        $page->body      = (string) ($data['body'] ?? $page->body);
        $page->metatitle = trim((string) ($data['metatitle'] ?? '')) ?: null;
        $page->template  = $this->safeTemplate(
            (string) ($data['template'] ?? $page->template),
            $this->parentPageOf($page->urlPath),
            $page->template,
        );
        if (array_key_exists('allowed_child_templates', $data)) {
            $page->allowedChildTemplates = $this->parseTemplateList((string) $data['allowed_child_templates']);
        }
        $this->pageFields->apply($page, $this->postedFields($data));
        $this->pluginFields?->apply($page, $this->postedFields($data));

        // PublishedAt is the display date; PublishAt / ExpireAt schedule.
        $page->publishedAt = Visibility::normalizeInput((string) ($data['published_at'] ?? ''));
        $this->applyVisibility($page, $this->reviewedVisibility($data, $page->status, Visibility::fromForm($data, $page->status)));
        $this->applyReviewNote($page, $data, $before);
        if (self::switchingTemplate($data)) {
            // The editor picked another template: the form again with the
            // new template's fields and palette, their input kept, nothing saved.
            return $this->renderEditForm($request, $response, $page, null, [
                'templateSwitched' => true,
            ] + self::postedVersion($data) + self::postedSlug($data));
        }
        if ($movedFrom !== null) {
            return $this->movedForm($request, $response, $page, null, $movedFrom, $data);
        }
        if (ContentVersion::conflicts($data, $page->filePath)) {
            return $this->conflictForm($request, $response, $page, null, $data);
        }
        $errorKey = Visibility::validate($page->publishAt, $page->expireAt);

        $newSlug = trim((string) ($data['slug'] ?? ''));
        if ($newSlug === '' && $page->title !== '') {
            $newSlug = Slug::fromTitle($page->title);
        }
        $renames = $newSlug !== '' && $page->slug !== '' && $newSlug !== $page->slug;
        if ($renames) {
            // A rename moves every sub-page's URL too.
            if (!$this->mayOpenSubtree($page->urlPath) || ($this->rights !== null && !$this->rights->mayEditSubtree($page))) {
                return $this->forbidden($response);
            }
            if (!$this->content->slugAvailable($page, $newSlug)) {
                $errorKey ??= 'slug_taken';
            }
        }

        $error = null;
        if ($page->urlPath !== '/') {
            $parentUrl = rtrim(dirname($page->urlPath), '/') ?: '/';
            $error     = $this->childTemplateError($parentUrl, $page->template);
        }
        $missing = $this->requiredMissing($page, null);
        if ($error !== null || $errorKey !== null || $missing !== []) {
            return $this->renderEditForm($request, $response->withStatus(422), $page, null, [
                'error'           => $error,
                'errorKey'        => $errorKey,
                'requiredMissing' => $missing,
            ] + self::postedVersion($data) + self::postedSlug($data));
        }

        $previousPath = $page->urlPath;
        if ($renames) {
            try {
                $this->content->rename($page, $newSlug);
            } catch (\RuntimeException) {
                // Taken since the check above, or the folder is not writable.
                return $this->renderEditForm($request, $response->withStatus(422), $page, null, [
                    'errorKey' => $this->content->slugAvailable($page, $newSlug) ? 'slug_rename_failed' : 'slug_taken',
                ] + self::postedVersion($data) + self::postedSlug($data));
            }
        }

        try {
            $this->content->save($page);
        } catch (\Throwable $e) {
            // Nothing was saved, so the address must not have changed either.
            if ($page->urlPath !== $previousPath) {
                $this->undoMove($page, $previousPath, fn () => $this->content->rename($page, basename($previousPath)));
            }
            throw $e;
        }
        $this->cache->flush();
        if ($page->urlPath !== $previousPath) {
            $this->moves?->record($previousPath, $page->urlPath);
        }
        $this->events?->dispatch('page.saved', $this->pagePayload($page, $page->urlPath) + ['created' => false]
            + ($page->urlPath !== $previousPath ? ['previous_path' => $previousPath] : []));
        $this->dispatchReview($page, $before, $this->pagePayload($page, $page->urlPath));

        $editKey = $page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/');
        return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/pages/' . $editKey . '/edit');
    }

    /**
     * $page left $previousPath, but what belonged to the move could not be
     * written: take it back ($undo — a folder rename needs no disk space).
     * When that fails too, the new address stands and is announced like any
     * move, so the old one still leads to the page.
     */
    private function undoMove(Page $page, string $previousPath, \Closure $undo, bool $redirect = true): void
    {
        try {
            $undo();
        } catch (\Throwable) {
            // Announced below.
        }
        // Rendered in between, a page may hold the address that is gone again.
        $this->cache->flush();
        if ($page->urlPath !== $previousPath) {
            $this->moves?->record($previousPath, $page->urlPath);
            $this->events?->dispatch('page.moved', ['path' => $page->urlPath, 'previous_path' => $previousPath, 'redirect' => $redirect]);
        }
    }

    /**
     * Save a translation (`?lang=en`): the text — title, metatitle, body,
     * translatable page fields, display date, the translation's own
     * visibility and its slug (`Slug:`, empty = the folder slug). Template,
     * listing and cascade belong to the page and are edited in the default
     * language.
     */
    private function updateTranslation(Request $request, Response $response, string $urlPath, string $lang): Response
    {
        $page = $this->findFor($urlPath, $lang);
        $movedFrom = null;
        if ($page === null && ($page = $this->movedPage($urlPath, $lang)) !== null) {
            if (!$this->mayOpen($page->urlPath)) {
                return $this->forbidden($response);
            }
            $movedFrom = $urlPath;
        }
        if ($page === null) {
            return $response->withStatus(404);
        }
        if ($this->rights?->mayRevisePage($page)) {
            return $this->saveRevision($request, $response, $page, $lang, $movedFrom);
        }
        if (!$this->mayEdit($page)) {
            return $this->forbidden($response);
        }
        $created        = !$page->translated;
        $previousPublic = $page->publicPath;
        // A translation not written yet has the default's status: it starts as a draft.
        $before         = $page->translated ? $page->status : Visibility::DRAFT;

        $data = (array) $request->getParsedBody();
        $page->title     = trim((string) ($data['title'] ?? $page->title));
        $page->body      = (string) ($data['body'] ?? $page->body);
        // Shared block fields match by index: the block structure follows
        // the default language, whatever was posted (see BlockMerge::align()).
        if (array_key_exists('body', $data) && ($default = $this->defaultBody($page)) !== null) {
            $page->body = BlockMerge::align($default, $page->body, $this->blockFieldsOf(), $this->blocks->known(...));
        }
        $page->metatitle = trim((string) ($data['metatitle'] ?? '')) ?: null;
        $this->pageFields->apply($page, $this->postedFields($data), $this->translatableFields($page->template));
        $this->pluginFields?->apply($page, $this->postedFields($data), true);
        $page->publishedAt = Visibility::normalizeInput((string) ($data['published_at'] ?? ''));

        $visibility = $this->reviewedVisibility($data, $page->status, Visibility::fromForm($data, $page->status));
        unset($visibility['listing'], $visibility['cascade']);
        $this->applyVisibility($page, $visibility);
        $this->applyReviewNote($page, $data, $before);
        if ($movedFrom !== null) {
            return $this->movedForm($request, $response, $page, $lang, $movedFrom, $data);
        }
        if (ContentVersion::conflicts($data, $this->versionedFile($page, $lang))) {
            return $this->conflictForm($request, $response, $page, $lang, $data);
        }
        $errorKey = Visibility::validate($page->publishAt, $page->expireAt);

        // Translated slug: empty or the folder slug = none of its own.
        if (array_key_exists('slug', $data) && $page->urlPath !== '/') {
            $slug = Slug::sanitize((string) $data['slug']);
            $slug = $slug === '' || $slug === $page->slug ? null : $slug;
            if ($slug !== null && !$this->content->in($lang, true)->translatedSlugAvailable($page, $slug)) {
                $errorKey ??= 'lang_slug_taken';
            }
            $page->translatedSlug = $slug;
        }

        $missing = $this->requiredMissing($page, $lang);
        if ($errorKey !== null || $missing !== []) {
            return $this->renderEditForm($request, $response->withStatus(422), $page, $lang, [
                'errorKey'        => $errorKey,
                'requiredMissing' => $missing,
            ] + self::postedVersion($data));
        }

        $this->content->saveTranslation($page);
        $this->cache->flush();
        $this->events?->dispatch('page.saved', $this->pagePayload($page, $page->urlPath)
            + ['created' => false, 'lang' => $lang, 'translation_created' => $created, 'public_path' => $page->publicPath]
            + ($previousPublic !== $page->publicPath && !$created ? ['previous_public_path' => $previousPublic] : []));
        $this->dispatchReview($page, $before, $this->pagePayload($page, $page->urlPath) + ['lang' => $lang]);

        $editKey = $page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/');
        return $response->withStatus(302)->withHeader(
            'Location',
            $this->adminPath . '/pages/' . $editKey . '/edit?lang=' . rawurlencode($lang),
        );
    }

    /**
     * Required page fields and block fields left empty — only when $page is
     * saved as published ({@see RequiredFields::applies()}). A translation
     * checks what it edits: `translate: false` fields and block fields are
     * checked on the default language.
     *
     * @return list<array<string, mixed>>
     */
    private function requiredMissing(Page $page, ?string $lang): array
    {
        if (!RequiredFields::applies($page->status)) {
            return [];
        }
        $this->requiredCheck ??= new RequiredCheck($this->pageFields, $this->templateBlocks, $this->blocks);
        return $this->requiredCheck->page($page, $lang !== null);
    }

    /** Page-field definitions edited per language (without `translate: false`). */
    private function translatableFields(string $template): array
    {
        return array_values(array_filter(
            $this->pageFields->definitions($template),
            static fn (array $f): bool => ($f['translate'] ?? true) !== false,
        ));
    }

    // ─── Pending revisions (0.57, Support\Revision) ───

    /** `?revision=` notices of the edit form after a revision action. */
    private const REVISION_NOTICES = ['published', 'returned', 'discarded', 'conflict', 'gone', 'unsubmitted', 'incomplete'];

    /** The file this form's save compares base_version with: a revising contributor's revision, else the live one. */
    private function formFile(Page $page, ?string $lang): ?string
    {
        if ($this->rights?->mayRevisePage($page)) {
            $file = $this->content->revisionFile($page);
            if (is_file($file)) {
                return $file;
            }
        }
        return $this->versionedFile($page, $lang);
    }

    /**
     * A contributor saves their own live page: the posted text (title,
     * metatitle, page and plugin fields, body) becomes its revision —
     * `review=submit` ⇒ waiting for review, `draft` ⇒ not submitted, none
     * (Cmd+S) ⇒ as it was. Slug, template, status and dates are not theirs
     * to change here. Nothing live is written.
     */
    private function saveRevision(Request $request, Response $response, Page $live, ?string $lang, ?string $movedFrom = null): Response
    {
        $data     = (array) $request->getParsedBody();
        $revision = $this->content->revision($live);
        $page     = $revision !== null ? $this->content->withRevision($live, $revision) : clone $live;

        $page->title     = trim((string) ($data['title'] ?? $page->title)) ?: $live->title;
        $page->body      = (string) ($data['body'] ?? $page->body);
        if ($lang !== null && array_key_exists('body', $data) && ($default = $this->defaultBody($page)) !== null) {
            $page->body = BlockMerge::align($default, $page->body, $this->blockFieldsOf(), $this->blocks->known(...));
        }
        $page->metatitle = trim((string) ($data['metatitle'] ?? '')) ?: null;
        $this->pageFields->apply($page, $this->postedFields($data), $lang !== null ? $this->translatableFields($page->template) : null);
        $this->pluginFields?->apply($page, $this->postedFields($data), $lang !== null);

        // Posted to the page's old address (moved / renamed meanwhile).
        if ($movedFrom !== null) {
            return $this->movedForm($request, $response, $page, $lang, $movedFrom, $data);
        }
        // Two tabs of the same proposal, or one opened before the page changed.
        if (ContentVersion::conflicts($data, $revision['file'] ?? $this->versionedFile($live, $lang))) {
            return $this->conflictForm($request, $response, $page, $lang, $data);
        }

        $action = (string) ($data['review'] ?? '');
        $state  = match ($action) {
            'submit' => Revision::PENDING,
            'draft'  => Revision::DRAFT,
            default  => $revision['state'] ?? Revision::DRAFT,
        };
        if ($state === Revision::PENDING) {
            $missing = $this->requiredMissing($page, $lang);
            if ($missing !== []) {
                return $this->renderEditForm($request, $response->withStatus(422), $page, $lang, [
                    'requiredMissing' => $missing,
                ] + self::postedVersion($data));
            }
        }

        $this->content->saveRevision(
            $page,
            $state,
            $this->rights?->userId(),
            // The live version the change started from: publishing checks it (ContentVersion).
            $revision['base'] ?? ContentVersion::of($this->versionedFile($live, $lang)),
            // A return note stays with the draft it asked for; submitting clears it.
            $state === Revision::PENDING ? null : ($revision['note'] ?? null),
        );
        $this->recent?->record(\Station0\Service\RecentEntries::page($page->urlPath), $lang ?? '');
        if ($state === Revision::PENDING && ($revision['state'] ?? null) !== Revision::PENDING) {
            $this->events?->dispatch('page.submitted', $this->pagePayload($page, $page->urlPath) + [
                'revision'   => true,
                'by'         => $this->rights?->userId(),
                'created_by' => $page->createdBy,
                'note'       => null,
            ]);
        }

        return $response->withStatus(302)->withHeader('Location', $this->editUrl($page->urlPath, $lang) . '#revision');
    }

    /**
     * `POST /pages/{path}/revision` (`?lang=`): `revision_action` =
     * publish (editors: the revision over the live page, one save, events
     * `page.saved` + `page.approved`), force-publish (the same past a
     * conflict), return (editors: back to its author as a draft, with
     * `review_note`), discard (editors, or its author). Publishing checks
     * that the live file is still the one the revision started from and the
     * revision the one the editor looked at (`revision_version`). Neither
     * publish takes a revision its author has not submitted (`unsubmitted`)
     * or one with empty required fields (`incomplete`).
     */
    public function revision(Request $request, Response $response, array $args): Response
    {
        $urlPath = $this->argsToUrlPath($args);
        $lang    = $this->editLang($request);
        $live    = $this->findFor($urlPath, $lang);
        if ($live === null) {
            return $response->withStatus(404);
        }
        if (!$this->mayOpen($live->urlPath)) {
            return $this->forbidden($response);
        }
        $data     = (array) $request->getParsedBody();
        $action   = (string) ($data['revision_action'] ?? '');
        $revision = $this->content->revision($live);
        $back     = fn (string $notice): Response => $response->withStatus(303)
            ->withHeader('Location', $this->editUrl($live->urlPath, $lang, ['revision' => $notice]) . '#revision');

        $reviewer = $this->rights === null || !$this->rights->restricted();
        $author   = $this->rights !== null && $this->rights->mayRevisePage($live);
        if (!$reviewer && !($author && $action === 'discard')) {
            return $this->forbidden($response);
        }
        if ($revision === null) {
            return $back('gone');
        }

        $payload = $this->pagePayload($live, $live->urlPath) + [
            'revision'   => true,
            'by'         => $this->rights?->userId(),
            'created_by' => $live->createdBy,
        ];
        switch ($action) {
            case 'discard':
                $this->content->deleteRevision($live);
                return $back('discarded');

            case 'return':
                $note = trim(preg_replace('/\s+/u', ' ', (string) ($data['review_note'] ?? '')) ?? '');
                $note = $note !== '' ? mb_substr($note, 0, 2000) : null;
                Revision::mark($revision['file'], Revision::DRAFT, $note);
                $this->events?->dispatch('page.returned', ['note' => $note] + $payload);
                return $back('returned');

            case 'publish':
            case 'force-publish':
                // Taken back or returned meanwhile: only a submitted change goes live.
                if ($revision['state'] !== Revision::PENDING) {
                    return $back('unsubmitted');
                }
                $seen = trim((string) ($data['revision_version'] ?? ''));
                if ($action === 'publish' && (
                    ($seen !== '' && !hash_equals(ContentVersion::of($revision['file']), $seen))
                    || ($revision['base'] !== '' && !hash_equals(ContentVersion::of($this->versionedFile($live, $lang)), $revision['base']))
                )) {
                    return $back('conflict');
                }
                $page = $this->content->withRevision($live, $revision);
                // Checked on submit; the live entry or the schema may have changed since.
                if ($this->requiredMissing($page, $lang) !== []) {
                    return $back('incomplete');
                }
                $publish = fn () => $this->content->save($page);
                ($history = $this->content->history()) !== null ? $history->during(ContentHistory::REVISION, $publish) : $publish();
                $this->content->deleteRevision($live);
                $this->cache->flush();
                $this->events?->dispatch('page.saved', $this->pagePayload($page, $page->urlPath) + ['created' => false, 'revision' => true]
                    + ($lang !== null ? ['public_path' => $page->publicPath, 'translation_created' => !$live->translated] : []));
                $this->events?->dispatch('page.approved', ['title' => $page->title, 'note' => null] + $payload);
                return $back('published');
        }
        return $response->withStatus(400);
    }

    /**
     * The revision part of the edit form: whether the signed-in contributor
     * edits a revision (`revising`), the stored revision (state, note, date,
     * whether the live page changed since it began — `stale`, its version
     * for the publish check) with a field-by-field diff against the live
     * page, and where its actions post. Only for its author and reviewers.
     *
     * @return array<string, mixed>
     */
    private function revisionData(Page $page, ?string $lang): array
    {
        if ($this->rights === null || $page->filePath === '') {
            return [];
        }
        $live = $this->findFor($page->urlPath, $lang);
        if ($live === null) {
            return [];
        }
        $revising = $this->rights->mayRevisePage($live);
        $revision = $this->content->revision($live);
        if (!$revising && ($revision === null || $this->restricted())) {
            return [];
        }
        $data = [
            'revising'       => $revising,
            ...($revising ? ['placement' => null] : []),
            'revision'       => null,
            'revisionAction' => $this->adminPath . '/pages/' . ($live->urlPath === '/' ? '~' : ltrim($live->urlPath, '/'))
                . '/revision' . ($lang !== null ? '?lang=' . rawurlencode($lang) : ''),
        ];
        if ($revision !== null) {
            $proposed = $this->content->withRevision($live, $revision);
            $data['revision'] = [
                'state'   => $revision['state'],
                'at'      => $revision['at'],
                'note'    => $revision['note'],
                'version' => ContentVersion::of($revision['file']),
                'stale'   => $revision['base'] !== ''
                    && !hash_equals(ContentVersion::of($this->versionedFile($live, $lang)), $revision['base']),
                'missing' => $this->requiredMissing($proposed, $lang),
                'diff'    => ContentDiff::rows($this->diffRows($live, $lang), $this->diffRows($proposed, $lang)),
            ];
        }
        return $data;
    }

    /**
     * A page flattened for ContentDiff: title, metatitle, the fields the
     * form edits (template + plugin fields, labelled), other stored keys,
     * then the body block by block.
     *
     * @return array<string, array{0: string, 1: mixed}>
     */
    private function diffRows(Page $page, ?string $lang): array
    {
        $t    = (array) ($this->twig->getEnvironment()->getGlobals()['t'] ?? []);
        $rows = [
            'title'     => [(string) ($t['page_field_title'] ?? 'Title'), $page->title],
            'metatitle' => [(string) ($t['page_field_metatitle'] ?? 'Meta title'), $page->metatitle],
        ];
        $fields = [
            ...($lang === null ? $this->pageFields->definitions($page->template) : $this->translatableFields($page->template)),
            ...($this->pluginFields?->definitionsFor($page, $lang !== null) ?? []),
        ];
        foreach ($fields as $field) {
            if (FieldSchema::isDisplay($field)) {
                continue;
            }
            $key = strtolower((string) ($field['name'] ?? ''));
            $rows['f:' . $key] = [
                (string) ($field['label'] ?? $key) ?: $key,
                $page->extra[$key] ?? null,
                ($field['type'] ?? '') === 'markdown' ? 'markdown' : 'text',
            ];
        }
        foreach ($page->extra as $key => $value) {
            $rows['f:' . strtolower((string) $key)] ??= [(string) $key, $value];
        }
        $types = $this->blockTypeData($page->template)[1];
        $label = fn (string $type): string => $type === BodyBlocks::COLUMNS
            ? (string) ($t['block_columns'] ?? 'Layout')
            : (string) ($types[$type]['label'] ?? $this->blocks->schema($type)['label'] ?? $type);
        $blockRow = function (array $block, string $title): array {
            $type  = (string) ($block['type'] ?? 'text');
            $value = ContentDiff::filled(array_diff_key($block, ['type' => true]));
            return [$title, count($value) === 1 ? reset($value) : $value, $type === 'text' ? 'markdown' : 'block'];
        };
        foreach ($this->renderer->parseBlocks($page->body) as $i => $block) {
            $type  = (string) ($block['type'] ?? 'text');
            $title = sprintf((string) ($t['revision_block'] ?? 'Block %d · %s'), $i + 1, $label($type));
            if (!BodyBlocks::isContainer($block)) {
                $rows['b:' . $i] = $blockRow((array) $block, $title);
                continue;
            }
            // A Layout block (0.60): its layout, then one row per nested block
            // ("Block 3 · Layout · column 2 · Text").
            $rows['b:' . $i] = [$title, array_intersect_key($block, ['layout' => true, 'stack' => true]), 'block'];
            foreach (BodyBlocks::nested($block) as $c => $list) {
                foreach ($list as $j => $nested) {
                    $rows['b:' . $i . '.' . $c . '.' . $j] = $blockRow($nested, $title . ' · '
                        . sprintf((string) ($t['block_column_n'] ?? 'column %d'), $c + 1) . ' · ' . $label((string) $nested['type']));
                }
            }
        }
        return $rows;
    }

    // ─── History (0.61, ContentHistory) ───

    /** $live with the text of $version, plugin fields the user may not edit left as they are. */
    private function atVersion(Page $live, array $version): Page
    {
        $page = $this->content->withVersion($live, $version);
        foreach ($this->pluginFields?->hiddenKeys($live) ?? [] as $key) {
            unset($page->extra[$key]);
            if (array_key_exists($key, $live->extra)) {
                $page->extra[$key] = $live->extra[$key];
            }
        }
        // A translation follows the default's block structure (as when saved).
        if ($live->lang !== '' && !$this->languages?->isDefault($live->lang) && ($default = $this->defaultBody($live)) !== null) {
            $aligned = BlockMerge::align($default, $page->body, $this->blockFieldsOf(), $this->blocks->known(...));
            if ($aligned !== $page->body) {
                $page->body = BlockMerge::mergeBody($default, $aligned, $this->blockFieldsOf());
            }
        }
        return $page;
    }

    /** The "History" link of the edit form. @return array<string, mixed> */
    private function historyLink(Page $page, ?string $lang): array
    {
        $history = $this->content->history();
        if ($history === null || !$history->enabled() || $page->filePath === '' || !$this->mayEdit($page)) {
            return [];
        }
        $count = $history->count($page->filePath, $lang ?? '');
        return $lang !== null && !$page->translated && $count === 0 ? []
            : ['historyUrl' => $this->historyUrl($page->urlPath, $lang), 'historyCount' => $count];
    }

    private function historyUrl(string $urlPath, ?string $lang, array $query = []): string
    {
        $query = ($lang !== null ? ['lang' => $lang] : []) + $query;
        return $this->adminPath . '/pages/' . ($urlPath === '/' ? '~' : ltrim($urlPath, '/')) . '/history'
            . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    /**
     * What the conflict notice shows: the changes saved since the form was
     * opened, when that state is in the history; else how the stored page
     * differs from what is in the form.
     *
     * @return array{kind: string, rows: list<array<string, mixed>>}|null
     */
    private function conflictDiff(Page $posted, ?string $lang, string $base): ?array
    {
        $live = $this->findFor($posted->urlPath, $lang);
        if ($live === null || $this->rights?->mayRevisePage($live)) {
            return null;
        }
        $version = $this->content->history()?->versionByHash($live->filePath, $lang ?? '', $base);
        return $version !== null
            ? ['kind' => 'theirs', 'rows' => ContentDiff::rows($this->diffRows($this->atVersion($live, $version), $lang), $this->diffRows($live, $lang))]
            : ['kind' => 'yours', 'rows' => ContentDiff::rows($this->diffRows($live, $lang), $this->diffRows($posted, $lang))];
    }

    /**
     * The page a history request is about, when the user may see and restore
     * its versions: whoever may save the page. Else the refusal.
     */
    private function historyPage(Request $request, Response $response, array $args): Page|Response
    {
        $page = $this->findFor($this->argsToUrlPath($args), $this->editLang($request));
        if ($page === null || !($this->content->history()?->enabled() ?? false)) {
            return $response->withStatus(404);
        }
        return $this->mayOpen($page->urlPath) && $this->mayEdit($page) ? $page : $this->forbidden($response);
    }

    /** `GET /pages/{path}/history` (`?lang=`, `v` = version): the versions and what restoring one changes. */
    public function history(Request $request, Response $response, array $args): Response
    {
        $live = $this->historyPage($request, $response, $args);
        if ($live instanceof Response) {
            return $live;
        }
        $lang = $this->editLang($request);
        return $this->historyScreen(
            $request,
            $response,
            $this->content->history(),
            $live->filePath,
            $lang,
            $this->versionedFile($live, $lang),
            function (array $version) use ($live, $lang): array {
                $page = $this->atVersion($live, $version);
                return [
                    'diff'    => ContentDiff::rows($this->diffRows($live, $lang), $this->diffRows($page, $lang)),
                    'missing' => $this->requiredMissing($page, $lang),
                    'files'   => array_values(array_diff(
                        self::goneFiles(dirname($live->filePath), $page->extra, $page->body),
                        self::goneFiles(dirname($live->filePath), $live->extra, $live->body),
                    )),
                ];
            },
            [
                'entry'      => $live,
                'kind'       => 'page',
                'editUrl'    => $this->editUrl($live->urlPath, $lang),
                'historyUrl' => $this->historyUrl($live->urlPath, null),
                'restoreUrl' => $this->adminPath . '/pages/' . ($live->urlPath === '/' ? '~' : ltrim($live->urlPath, '/'))
                    . '/restore' . ($lang !== null ? '?lang=' . rawurlencode($lang) : ''),
                ...$this->navContext($this->parentPageOf($live->urlPath), $live->urlPath),
                ...$this->languageData($lang),
            ],
        );
    }

    /**
     * `POST /pages/{path}/restore`: the text of `version` over the live page,
     * saved like any other save — so the state it replaces is in the history
     * and the restore can be undone.
     */
    public function restore(Request $request, Response $response, array $args): Response
    {
        $live = $this->historyPage($request, $response, $args);
        if ($live instanceof Response) {
            return $live;
        }
        $lang    = $this->editLang($request);
        $data    = (array) $request->getParsedBody();
        $history = $this->content->history();
        $id      = is_string($data['version'] ?? null) ? $data['version'] : '';
        $back    = fn (string $notice): Response => $response->withStatus(303)
            ->withHeader('Location', $this->historyUrl($live->urlPath, $lang, ['v' => $id, 'history' => $notice]));

        $version = $history->version($live->filePath, $lang ?? '', $id);
        if ($version === null) {
            return $response->withStatus(303)->withHeader('Location', $this->historyUrl($live->urlPath, $lang, ['history' => 'gone']));
        }
        if (ContentVersion::conflicts($data, $this->versionedFile($live, $lang))) {
            return $back('conflict');
        }
        $page = $this->atVersion($live, $version);
        if ($live->translated && self::sameState(
            $live->extra + ['metatitle' => $live->metatitle], $live->title, $live->body,
            $page->extra + ['metatitle' => $page->metatitle], $page->title, $page->body,
        )) {
            return $back('same');
        }
        if ($this->requiredMissing($page, $lang) !== []) {
            return $back('incomplete');
        }
        if ($lang !== null && trim($version['body']) === '') {
            $page->body = '';   // it followed the default text: so it does again
        }
        $history->during(ContentHistory::RESTORE, fn () => $this->content->save($page));
        $this->cache->flush();
        $this->events?->dispatch('page.saved', $this->pagePayload($page, $page->urlPath) + ['created' => false, 'restored' => true]
            + ($lang !== null ? ['public_path' => $page->publicPath, 'translation_created' => !$live->translated] : []));
        return $response->withStatus(303)->withHeader('Location', $this->editUrl($page->urlPath, $lang, ['restored' => 1]));
    }

    /** The page's edit form URL in $lang, with query parameters. */
    private function editUrl(string $urlPath, ?string $lang, array $query = []): string
    {
        $query = ($lang !== null ? ['lang' => $lang] : []) + $query;
        return $this->adminPath . '/pages/' . ($urlPath === '/' ? '~' : ltrim($urlPath, '/')) . '/edit'
            . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    // ─── Delete ───

    public function delete(Request $request, Response $response, array $args): Response
    {
        $urlPath = $this->argsToUrlPath($args);
        // The page and its whole subtree go (a translation: the page only).
        $lang = $this->editLang($request);
        $target = $this->content->find($urlPath);
        if ($target !== null
            && !($lang !== null ? $this->mayOpen($urlPath) : $this->mayOpenSubtree($urlPath))) {
            return $this->forbidden($response);
        }
        // A contributor deletes only their own unpublished page (and its subtree).
        if ($this->restricted() && ($target === null
            || !($lang !== null ? $this->rights->mayEditPage($target) : $this->rights->mayEditSubtree($target)))) {
            return $this->forbidden($response);
        }
        // `?lang=en` deletes that translation only; the page stays.
        $data = (array) $request->getParsedBody();
        if ($lang !== null) {
            $page = $this->content->find($urlPath);
            if ($page === null) {
                return $response->withStatus(404);
            }
            if (($translated = $this->findFor($urlPath, $lang)) !== null
                && ContentVersion::conflicts($data, $this->versionedFile($translated, $lang))) {
                return $this->deleteConflict($response, $page, $lang);
            }
            if ($this->content->deleteTranslation($page, $lang)) {
                $this->cache->flush();
                $this->events?->dispatch('page.translation.deleted', $this->pagePayload($page, $urlPath) + ['lang' => $lang]);
            }
            $editKey = $page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/');
            return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/pages/' . $editKey . '/edit');
        }
        $page    = $this->content->find($urlPath);
        if ($page !== null && ContentVersion::conflicts($data, $page->filePath)) {
            return $this->deleteConflict($response, $page, null);
        }
        // Deleting inside a group returns to the group's tab (a deleted group
        // root may have been the group's only member, so its parent decides).
        $parent  = $this->parentPageOf($urlPath);
        $back    = $parent !== null && $this->groups?->groupOfPage($parent->urlPath) !== null
            ? $this->navContext($parent)['cancelUrl']
            : $this->adminPath . '/pages';
        // What the page's public URLs were, read before the files go: a
        // listener (redirects) may add rules for them.
        $urls    = $page !== null ? $this->deletedUrls($page, $urlPath) : [];
        // Sub-pages go with it (folder paths, depth-first).
        $urls['subpages'] = $page !== null ? $this->content->subtreePaths($urlPath) : [];
        $deleted = $this->content->delete($urlPath);
        $this->cache->flush();
        if ($deleted && $page !== null) {
            $this->events?->dispatch('page.deleted', $this->pagePayload($page, $urlPath) + $urls + [
                // The editor's answer to a plugin's delete question (e.g. the
                // redirects plugin: parent | gone | keep); '' = none posted.
                'on_delete' => preg_match('/^[a-z0-9-]{1,32}$/', (string) ($data['on_delete'] ?? '')) ? (string) $data['on_delete'] : '',
            ]);
        }
        return $response->withStatus(302)->withHeader('Location', $back);
    }

    /**
     * A delete posted from a form opened before someone changed the page (or
     * translation): nothing deleted, back to the edit form with a notice.
     */
    private function deleteConflict(Response $response, Page $page, ?string $lang): Response
    {
        $editKey = $page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/');
        return $response->withStatus(303)->withHeader('Location', $this->adminPath . '/pages/' . $editKey . '/edit?'
            . ($lang !== null ? 'lang=' . rawurlencode($lang) . '&' : '') . 'conflict=delete');
    }

    /**
     * `live` (the page was live in some language) and `public_paths` (code ⇒
     * public path in every other language the page resolves in, translated
     * slugs included) of a page about to be deleted.
     *
     * @return array{live: bool, public_paths: array<string, string>}
     */
    private function deletedUrls(Page $page, string $urlPath): array
    {
        $live  = $page->isLive();
        $paths = [];
        foreach ($this->languages?->codes() ?? [] as $code) {
            if ($this->languages->isDefault($code)) {
                continue;
            }
            $own = $this->content->in($code)->find($urlPath);
            $live = $live || ($own !== null && $own->isLive());
            $shown = $own ?? $this->content->in($code, true)->find($urlPath);
            if ($shown !== null) {
                $paths[$code] = $shown->publicPath;
            }
        }
        return ['live' => $live, 'public_paths' => $paths];
    }

    // ─── Helpers ───

    /**
     * Payload of a page event (see Events). `lang` only for a translation,
     * like the collection item events — never the default language's code.
     */
    private function pagePayload(Page $page, string $urlPath): array
    {
        return ['path' => $urlPath, 'title' => $page->title, 'template' => $page->template, 'status' => $page->status]
            + ($this->languages !== null && !$this->languages->isDefault($page->lang) ? ['lang' => $page->lang] : []);
    }

    /** Apply the visibility values from Visibility::fromForm() to a page. */
    private function applyVisibility(Page $page, array $visibility): void
    {
        $page->status    = $visibility['status'] ?? $page->status;
        $page->listing   = $visibility['listing'] ?? $page->listing;
        $page->cascade   = $visibility['cascade'] ?? $page->cascade;
        if (array_key_exists('publishAt', $visibility)) {
            $page->publishAt = $visibility['publishAt'];
        }
        if (array_key_exists('expireAt', $visibility)) {
            $page->expireAt = $visibility['expireAt'];
        }
    }

    /** Convert Slim route {path:.+} arg to a leading-slash URL path. '~' is the homepage sentinel. */
    private function argsToUrlPath(array $args): string
    {
        $raw = (string) ($args['path'] ?? '');
        if ($raw === '~') {
            return '/';
        }
        return '/' . ltrim($raw, '/');
    }

    /** Look up the parent Page for a given URL path, or null for root / root children. */
    private function parentPageOf(string $urlPath): ?Page
    {
        if ($urlPath === '/') {
            return null;
        }
        $parentUrl = rtrim(dirname($urlPath), '/') ?: '/';
        return $this->content->find($parentUrl);
    }

    // ─── Parent and template in the form: a question only where there is a choice ───

    /**
     * How the form of a NEW page shows its parent and template. `choice`:
     * `fixed` / `hidden` / `text` = nothing to choose (the value is posted
     * from a hidden input or select), `change` = text with a control that
     * reveals the select, `select`, `input` = no template to offer.
     *
     * $given: the form was opened for this parent (`?parent=`, posted back
     * as `parent_given`). In a stream it then stays: the editor chose the
     * stream; elsewhere *Change* opens the select, which clears the flag.
     *
     * @return array<string, mixed>
     */
    private function newPlacement(string $template, string $parentUrl, ?Page $parent, bool $given): array
    {
        $parentUrl = $parent->urlPath ?? $parentUrl; // as the options spell it (`/news/` ⇒ `/news`)
        $templates = $this->availablePageTemplates($parent);
        $stream    = $given && $parent !== null && $this->content->effectiveAllowedChildTemplates($parent) !== [];
        $parents   = $stream ? [] : $this->parentOptions($parentUrl);
        $only      = $stream || array_column($parents, 'url') === [$parentUrl];
        // A refused template (422) stays the selected one; the editor picks another.
        $known     = $templates === [] || in_array($template, $templates, true);

        return [
            'heading'  => $this->newHeading($template, $parentUrl, $parent),
            'given'    => $given,
            'parent'   => [
                'choice'  => $only ? 'fixed' : ($given ? 'change' : 'select'),
                'options' => $parents,
            ] + $this->parentView($parentUrl, $parent),
            'template' => [
                'choice'  => match (true) {
                    $templates === []                => 'input',
                    !$known || count($templates) > 1 => 'select',
                    $stream                          => 'hidden',
                    default                          => 'text',
                },
                'name'    => $template,
                'options' => $known ? $templates : [$template, ...$templates],
                'problem' => null,
            ],
        ];
    }

    /**
     * The same for an existing page: both are text; the template has
     * *Change* when another one is allowed. A stored template the parent
     * does not allow, or without a file on the site, stays the selected one
     * and is named in `problem` (`not_allowed` — a save is refused until it
     * is changed — | `missing`).
     *
     * @return array<string, mixed>
     */
    private function editPlacement(Page $page, ?Page $parent): array
    {
        $templates = $this->availablePageTemplates($parent);
        $others    = array_values(array_diff($templates, [$page->template]));
        $allowed   = $parent !== null ? $this->content->effectiveAllowedChildTemplates($parent) : [];
        $problem   = match (true) {
            $allowed !== [] && !in_array($page->template, $allowed, true) => 'not_allowed',
            $this->templatesPath !== ''
                && !in_array($page->template, PageTemplates::in($this->templatesPath), true) => 'missing',
            default => null,
        };
        $parentUrl = $page->urlPath === '/' ? null : (rtrim(dirname($page->urlPath), '/') ?: '/');

        return [
            'parent'   => $parentUrl === null ? null : ['choice' => 'fixed'] + $this->parentView($parentUrl, $parent, true),
            'template' => [
                'choice'  => $others !== [] && $this->mayEdit($page) ? 'change' : 'text',
                'name'    => $page->template,
                'options' => in_array($page->template, $templates, true) ? $templates : [$page->template, ...$templates],
                'problem' => $problem,
            ],
        ];
    }

    /** @return array{url: string, title: string, editUrl: ?string} */
    private function parentView(string $url, ?Page $parent, bool $link = false): array
    {
        return [
            'url'     => $url,
            'title'   => $parent !== null && $parent->title !== '' ? $parent->title : $url,
            'editUrl' => $link && $parent !== null && $this->maySee($parent) ? $this->editUrl($url, null) : null,
        ];
    }

    /** "New Article in News"; a plain `page` without a label is "New page". */
    private function newHeading(string $template, string $parentUrl, ?Page $parent): string
    {
        $label = $this->templateBlocks->label($template);
        $what  = $label === 'page'
            ? $this->str('page_new', 'New page')
            : $this->str('page_new_type', 'New {type}', ['{type}' => $label]);
        return $parentUrl === '/' || $parent === null
            ? $what
            : $this->str('page_new_in', '{new} in {parent}', ['{new}' => $what, '{parent}' => $parent->title]);
    }

    /** Why a page of $template may not be under $parentUrl (assertChildTemplateAllowed()), in the admin's words; null = it may. */
    private function childTemplateError(string $parentUrl, string $template): ?string
    {
        try {
            $this->content->assertChildTemplateAllowed($parentUrl, $template);
            return null;
        } catch (\RuntimeException) {
            $parent = $this->content->find($parentUrl);
            return $this->str('template_not_allowed', 'The template “{template}” is not allowed in “{parent}”. Allowed: {allowed}.', [
                '{template}' => $this->templateBlocks->label($template),
                '{parent}'   => (string) $parent?->title,
                '{allowed}'  => implode(', ', array_map(
                    $this->templateBlocks->label(...),
                    $parent !== null ? $this->content->effectiveAllowedChildTemplates($parent) : [],
                )),
            ]);
        }
    }

    /** @param array<string, string> $vars */
    private function str(string $key, string $fallback, array $vars = []): string
    {
        $s = $this->lang[$key] ?? null;
        return strtr(is_string($s) ? $s : $fallback, $vars);
    }

    /**
     * The "Parent" select: root "/", ordinary pages, and a stream as one entry.
     * Pages below a stream, at any depth, are its records and left out, except
     * one that is a stream by its own AllowedChildTemplates (not by the implicit
     * rule of the `stream` template, which every record there meets).
     * $current, the parent the form has, is always offered: without its option
     * the browser would select, and post, another parent.
     *
     * @return list<array{url: string, label: string}>
     */
    private function parentOptions(string $current): array
    {
        $opts  = $this->mayCreateUnder('/') ? [['url' => '/', 'label' => '/ (root)']] : [];
        $below = []; // urlPath => [are its sub-pages records?, left-out pages down to it]
        foreach ($this->content->all() as $p) {
            [$inStream, $gaps] = $p->urlPath === '/' ? [false, 0] : ($below[$p->parent->urlPath ?? '/'] ?? [false, 0]);
            $leftOut = $inStream && $p->allowedChildTemplates === [] && $p->urlPath !== $current;
            $below[$p->urlPath] = [
                $inStream || $this->content->effectiveAllowedChildTemplates($p) !== [],
                $gaps + ($leftOut ? 1 : 0),
            ];
            if ($p->urlPath !== '/' && !$leftOut && $this->mayCreateUnder($p->urlPath)) {
                // Indented under the nearest page of the list.
                $indent = str_repeat('— ', $p->depth() - 1 - $gaps);
                $opts[] = ['url' => $p->urlPath, 'label' => $indent . $p->urlPath . ' (' . $p->title . ')'];
            }
        }
        return $opts;
    }

    /**
     * Editor view data that follows the page's template: the block palette,
     * whether the page builder is shown, and the template's page fields with
     * their current values.
     *
     * @return array<string, mixed>
     */
    private function editorData(Page $page, ?string $lang = null): array
    {
        [$blockTypes, $blockTypesMap] = $this->blockTypeData($page->template);
        // The Layout block (0.60): what its columns offer, its layouts.
        $columns     = $this->templateBlocks->columns($page->template);
        $columnTypes = [];
        foreach ($columns['allowed'] as $type) {
            if (isset($blockTypesMap[$type])) {
                $columnTypes[] = $blockTypesMap[$type];
            }
        }
        // A translation edits only the fields that differ per language.
        $fields = $lang === null ? $this->pageFields->definitions($page->template) : $this->translatableFields($page->template);

        // Translation: blocks whose `translate: false` fields come from the
        // default body (same index and type, see BlockMerge) — locked in the form.
        // When any default block has shared fields, the block structure
        // (order, count, types) follows the default language: no reordering,
        // adding or removing on the translation tab.
        $sharedBlocks    = [];
        $structureLocked = false;
        if ($lang !== null && ($default = $this->defaultBody($page)) !== null) {
            $sharedBlocks    = array_keys(BlockMerge::matched($default, $page->body, $this->blockFieldsOf()));
            $structureLocked = BlockMerge::locksStructure($default, $this->blockFieldsOf());
        }

        return [
            'blockTypes'      => $blockTypes,
            'blockTypesMap'   => $blockTypesMap,
            // Types with a (readable) schema on this site, offered by the template or not.
            'siteBlockTypes'  => array_values(array_filter(
                $this->blocks->available(),
                fn (string $type): bool => $this->blocks->unreadable($type) === null,
            )),
            // Types in this body the site no longer has (UnknownBlocks).
            'unknownBlockTypes' => $this->unknownTypes($page->body),
            'sharedBlocks'    => $sharedBlocks,
            'structureLocked' => $structureLocked,
            'pasteTargets'    => self::pasteTargets($blockTypes, $structureLocked),
            'columnsAllowed'  => array_column($columnTypes, 'type'),
            'columnsLayouts'  => $columns['layouts'],
            'columnTypes'     => $columnTypes,
            'pasteTargetsColumns' => self::pasteTargets($columnTypes, $structureLocked),
            // Every type the form can build (palette + column palette): one <template> each.
            'blockTemplates'  => array_values($blockTypesMap),
            'builder'       => $this->templateBlocks->builderEnabled($page->template),
            'textImages'    => $this->templateBlocks->textImages($page->template),
            'textBlock'     => $this->templateBlocks->textBlock($page->template),
            'pageFields'    => $this->fieldOptions->resolveFields($fields),
            'fieldLayout'   => $this->templateBlocks->layout($page->template),
            'fieldValues'   => $this->pageFields->values($page, $fields),
            'pluginFieldSections' => $this->pluginFieldSections($page, $lang !== null),
        ];
    }

    /**
     * Plugin field sections (Registrar::pageFields()) for the form, with
     * resolved select options and the current values.
     *
     * @return list<array<string, mixed>>
     */
    private function pluginFieldSections(Page $page, bool $translation): array
    {
        if ($this->pluginFields === null) {
            return [];
        }
        $out = [];
        foreach ($this->pluginFields->sectionsFor($page, $translation) as $section) {
            $out[] = $section + [
                'values' => $this->pageFields->values($page, $section['fields']),
            ];
            $out[array_key_last($out)]['fields'] = $this->fieldOptions->resolveFields($section['fields']);
        }
        return $out;
    }

    /**
     * Page-field values posted by the editor — a JSON object (field name ⇒
     * value) serialized by edit.twig into the `fields` input. Absent/invalid ⇒ [].
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function postedFields(array $data): array
    {
        $decoded = json_decode((string) ($data['fields'] ?? ''), true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Returns [list, map] of block types available to a page using $template.
     * list  → ordered array for rendering "+ Add block" buttons
     * map   → keyed by type for O(1) lookup in Twig partials
     *
     * When $template declares an allow-list (via its <template>.blocks.yaml
     * manifest) the palette is restricted to those types, in declared order.
     * No allow-list (or $template === null) ⇒ all blocks, sorted as globbed.
     *
     * @return array{list<array<string, mixed>>, array<string, array<string, mixed>>}
     */
    private function blockTypeData(?string $template = null): array
    {
        $allowed = $template !== null ? $this->templateBlocks->allowedBlocks($template) : [];
        // Empty allow-list ⇒ unrestricted: fall back to every available block.
        $types   = $allowed !== [] ? $allowed : $this->blocks->available();

        // Types a Layout column offers count for the map (and the JS
        // templates) even when the page palette does not list them.
        $extra = $template !== null ? array_diff($this->templateBlocks->columns($template)['allowed'], $types) : [];

        $list = [];
        $more = [];
        foreach ([...$types, ...$extra] as $type) {
            if ($type === BodyBlocks::COLUMNS) {
                $list[] = [
                    'type'   => BodyBlocks::COLUMNS,
                    'label'  => (string) ($this->twig->getEnvironment()->getGlobals()['t']['block_columns'] ?? 'Layout'),
                    'icon'   => null,
                    'fields' => [],
                    'paste'  => null,
                ];
                continue;
            }
            $schema = $this->blocks->schema($type);
            if ($schema === null) {
                continue;
            }
            $entry = [
                'type'   => $type,
                'label'  => $schema['label'] ?? $type,
                // Picker icon: inline <svg> or text / emoji (schema `icon:`), else a generic one.
                'icon'   => is_string($schema['icon'] ?? null) ? trim($schema['icon']) : null,
                'fields' => $this->fieldOptions->resolveFields(FieldSchema::normalize($schema['fields'] ?? [])),
                // "Paste as blocks": the fields that take pasted images (schema `paste:`).
                'paste'  => PasteTarget::of($schema['paste'] ?? null, FieldSchema::normalize($schema['fields'] ?? [])),
            ];
            if (in_array($type, $types, true)) {
                $list[] = $entry;
            } else {
                $more[] = $entry;
            }
        }
        $all = [...$list, ...$more];
        $map = array_combine(array_column($all, 'type'), $all);
        return [$list, $map];
    }

    /**
     * Block types of the palette that take pasted images ("Paste as blocks",
     * PasteTarget), in palette order. None when the palette has no `text`
     * block (text segments go there) or the block structure is locked.
     *
     * @param list<array<string, mixed>> $blockTypes
     * @return list<array{type: string, list: ?string, src: string, alt: ?string, caption: ?string}>
     */
    private static function pasteTargets(array $blockTypes, bool $structureLocked): array
    {
        if ($structureLocked || !in_array('text', array_column($blockTypes, 'type'), true)) {
            return [];
        }
        $out = [];
        foreach ($blockTypes as $bt) {
            if ($bt['type'] !== 'text' && is_array($bt['paste'] ?? null)) {
                $out[] = ['type' => $bt['type']] + $bt['paste'];
            }
        }
        return $out;
    }

    /** Body of the page in the default language (translations align to it). */
    private function defaultBody(Page $page): ?string
    {
        return $this->content->in('')->find($page->urlPath)?->body;
    }

    /**
     * Normalized schema fields of any block type (not only the template's
     * palette) — what BlockMerge matches shared fields by.
     *
     * @return \Closure(string): list<array<string, mixed>>
     */
    private function blockFieldsOf(): \Closure
    {
        return fn (string $type): array => FieldSchema::normalize((array) ($this->blocks->schema($type)['fields'] ?? []));
    }

    /** @return list<string> */
    private function unknownTypes(string $body): array
    {
        $types = [];
        BodyBlocks::each(BodyBlocks::parse($body) ?? [], function (array $block) use (&$types): void {
            $type = $block['type'] ?? null;
            if (is_scalar($type) && !$this->blocks->known((string) $type)) {
                $types[(string) $type] = true;
            }
        });
        return array_map('strval', array_keys($types));
    }

    /** @return list<string> */
    private function availablePageTemplates(?Page $parent = null): array
    {
        if ($this->templatesPath === '') {
            return [];
        }
        $names = PageTemplates::in($this->templatesPath);

        if ($parent !== null) {
            $allowed = $this->content->effectiveAllowedChildTemplates($parent);
            if (!empty($allowed)) {
                // Parent restricts: show only what it permits.
                return array_values(array_filter($names, fn ($n) => in_array($n, $allowed, true)));
            }
        }

        // No restriction from parent: hide templates that are dedicated child
        // templates (listed in some page's AllowedChildTemplates but never used
        // as an own template themselves).
        $childOnly = $this->content->childOnlyTemplates();
        if (!empty($childOnly)) {
            $names = array_values(array_filter($names, fn ($n) => !in_array($n, $childOnly, true)));
        }

        return $names;
    }

    /**
     * Normalize a posted template name to a safe, existing template.
     *
     * The value drives both the on-disk content filename (`<template>.txt`) and
     * the public Twig template, so it must never contain path separators or
     * traversal sequences. Anything that isn't a bare `[A-Za-z0-9_-]` name backed
     * by a real `<name>.twig` file collapses to $fallback ('page' by default).
     * 'layout' is rejected too — it is the base layout, not a page template
     * (`PageTemplates::isName()`, the rule of the template lists).
     * A child-only template (hidden from the select) is accepted only under a
     * $parent that lists it; $parent = null is the root page.
     */
    private function safeTemplate(string $template, ?Page $parent, string $fallback = 'page'): string
    {
        $template = trim($template);
        if (!PageTemplates::isName($template)) {
            return $fallback;
        }
        if ($this->templatesPath !== ''
            && !is_file(rtrim($this->templatesPath, '/') . '/' . $template . '.twig')) {
            return $fallback;
        }
        if (!$this->content->templateAllowedUnder($parent, $template)) {
            return $fallback;
        }
        return $template;
    }

    /** @return list<string> */
    private function parseTemplateList(string $raw): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
    }
}
