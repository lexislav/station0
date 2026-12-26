<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Station0\Service\NavGroups;
use Station0\Service\CollectionItem;
use Station0\Service\CollectionRepository;
use Station0\Service\FieldOptions;
use Station0\Service\FileCache;
use Station0\Service\ItemList;
use Station0\Service\ListFilters;
use Station0\Service\Languages;
use Station0\Support\Events;
use Station0\Support\ContentVersion;
use Station0\Support\ContentDiff;
use Station0\Support\Revision;
use Station0\Service\PageFields;
use Station0\Service\PageMoves;
use Station0\Service\TemplateBlocks;
use Station0\Support\FieldSchema;
use Station0\Service\RequiredCheck;
use Station0\Support\RequiredFields;
use Station0\Support\Slug;
use Station0\Support\Visibility;
use Station0\Service\ContentHistory;
use Station0\Service\ContentRights;

final class CollectionController
{
    use Responds;
    use ShowsHistory;

    public function __construct(
        private readonly CollectionRepository $collections,
        private readonly Twig $twig,
        private readonly Guard $csrf,
        private readonly FileCache $cache,
        private readonly string $adminPath,
        private readonly FieldOptions $fieldOptions = new FieldOptions(),
        private readonly ?NavGroups $groups = null,
        private readonly ?Events $events = null,
        private readonly ?Languages $languages = null,
        /**
         * Admin "Used by": fn (kind, target, lang) ⇒ referrer rows (ContentQuery::usedBy()).
         *
         * @var (\Closure(string, string, string): list<array<string, mixed>>)|null
         */
        private readonly ?\Closure $usedBy = null,
        /** Contributor rules (0.52): own drafts only, no publishing; null = unrestricted. */
        private readonly ?ContentRights $rights = null,
        /** Where items renamed in the admin went (a save to an old slug says so); shared with the pages. */
        private readonly ?PageMoves $moves = null,
        /** "Continue where you left off": a revision save fires no `collection.item.saved`. */
        private readonly ?\Station0\Service\RecentEntries $recent = null,
    ) {}

    // ─── Languages ───

    /**
     * Translation being edited (`?lang=en`): a non-default site language, or
     * null for the default one.
     */
    private function editLang(Request $request): ?string
    {
        $lang = (string) ($request->getQueryParams()['lang'] ?? '');
        return $this->languages !== null && $this->languages->has($lang) && !$this->languages->isDefault($lang)
            ? $lang
            : null;
    }

    /** The repository as the editor sees it: in $lang with the default text as fallback. */
    private function repoFor(?string $lang): CollectionRepository
    {
        return $lang === null ? $this->collections->in('') : $this->collections->in($lang, true);
    }

    /**
     * View data for the language tabs and the translation form; on a
     * translation, `originalItem` = the item in the default language ("Show
     * original" references, @admin/_original.twig).
     */
    private function languageData(string $name, ?string $lang, string $slug = ''): array
    {
        return [
            'editLang'      => $lang,
            'editLanguages' => $this->languages?->all() ?? [],
            'sharedFields'  => $lang === null ? [] : $this->collections->sharedFields($name),
            'originalItem'  => $lang === null || $slug === '' ? null : $this->collections->in('')->find($name, $slug),
        ];
    }

    // ─── Collection list ───

    /** Generic "Collections" tab — only collections not assigned to a group (and open to the user). */
    public function index(Request $request, Response $response): Response
    {
        $collections = array_values(array_filter(
            $this->collections->collections(),
            fn (array $col) => $this->groups?->groupOfCollection($col['name']) === null
                && $this->canAccess($col['name']),
        ));

        return $this->twig->render($response, '@admin/collections/list.twig', [
            'collections' => $collections,
            'activeNav'   => 'collections',
            'csrf'        => $this->csrfFields($request),
        ]);
    }

    // ─── Group tab ───

    /**
     * Old group URL; groups now have one view for collections and pages.
     *
     * @deprecated link to `{adminPath}/groups/{group}`; the redirect is removed in the next minor release
     */
    public function group(Request $request, Response $response, array $args): Response
    {
        return $response->withStatus(301)->withHeader(
            'Location',
            $this->adminPath . '/groups/' . rawurlencode((string) ($args['group'] ?? '')),
        );
    }

    // ─── Item list ───

    public function items(Request $request, Response $response, array $args): Response
    {
        $name   = (string) ($args['name'] ?? '');
        if (!$this->canAccess($name)) {
            return $this->forbidden($response);
        }
        $schema = $this->collections->schema($name);
        $items  = $this->collections->in('')->items($name, true);
        // A contributor does not see other people's drafts / entries in review.
        if ($this->rights !== null && $this->rights->restricted()) {
            $items = array_values(array_filter($items, fn (CollectionItem $i): bool => $this->rights->maySeeItem($i)));
        }

        $list   = (new ItemList($this->fieldOptions, fn (object $i): ?int => CollectionRepository::mtimeOf($i) ?: null))
            ->query($items, $schema, $request->getQueryParams());
        $result = $list['result'];
        $p      = $list['params'];
        $base   = $this->adminPath . '/collections/' . $name;
        $url    = function (array $override) use ($p, $base): string {
            $query = ItemList::queryString($p, $override);
            return $query !== '' ? '?' . $query : $base;
        };
        // Column headers: ascending first, the active one toggles.
        $sortUrls = [];
        foreach ($list['columns'] as $column) {
            $active = $list['sort'] !== null && $list['sort']['key'] === $column['key'] && $list['sort']['dir'] === 'asc';
            $sortUrls[$column['key']] = $url(['sort' => $column['key'], 'dir' => $active ? 'desc' : 'asc', 'page' => 1]);
        }

        return $this->twig->render($response, '@admin/collections/items.twig', [
            ...$this->navContext($name),
            'collectionName'  => $name,
            'collectionLabel' => $schema['label'] ?? Slug::label($name),
            'schema'          => $schema,
            ...$list,
            ...ListFilters::pager($result, $url),
            // Page sizes only where they make a difference.
            'perUrls'         => $result->total > ListFilters::PER_PAGE[0]
                ? array_combine(ListFilters::PER_PAGE, array_map(fn (int $n): string => $url(['per' => $n, 'page' => 1]), ListFilters::PER_PAGE))
                : [],
            'sortUrls'        => $sortUrls,
            'sortResetUrl'    => $url(['sort' => '', 'dir' => '', 'page' => 1]),
            'clearUrl'        => $url(['q' => '', 'state' => '', 'f' => [], 'page' => 1]),
            'formFixed'       => array_filter(['sort' => $p['sort'], 'dir' => $p['dir']]),
            'listQuery'       => ItemList::queryString($p),
            'csrf'            => $this->csrfFields($request),
        ]);
    }

    // ─── Create form ───

    public function createForm(Request $request, Response $response, array $args): Response
    {
        $name   = (string) ($args['name'] ?? '');
        if (!$this->canAccess($name)) {
            return $this->forbidden($response);
        }
        $schema = $this->collections->schema($name);

        return $this->twig->render($response, '@admin/collections/form.twig', [
            ...$this->navContext($name),
            'collectionName'  => $name,
            'collectionLabel' => $schema['label'] ?? Slug::label($name),
            'schema'          => $schema,
            'fields'          => $this->fieldOptions->resolveFields(FieldSchema::normalize($schema['fields'] ?? [])),
            'fieldLayout'     => TemplateBlocks::arrange($schema['tabs'] ?? null, FieldSchema::normalize($schema['fields'] ?? []), true, false),
            'item'            => null,
            'listQuery'       => self::listQuery($request),
            ...$this->titleContext($name, null),
            ...$this->reviewData(null),
            'csrf'            => $this->csrfFields($request),
        ]);
    }

    // ─── Store (create) ───

    public function store(Request $request, Response $response, array $args): Response
    {
        $name = (string) ($args['name'] ?? '');
        if (!$this->canAccess($name)) {
            return $this->forbidden($response);
        }
        $data = (array) $request->getParsedBody();

        $schema = $this->collections->schema($name);
        $item   = new CollectionItem(
            collection: $name,
            slug:       Slug::sanitize((string) ($data['slug'] ?? '')),
            title:      trim((string) ($data['title'] ?? '')),
            body:       rtrim((string) ($data['body'] ?? '')),
            sort:       ($data['sort'] ?? '') !== '' ? (int) $data['sort'] : null,
            extra:      $this->extractExtraFields($data, $schema),
        );

        // A computed title is known before the slug, which derives from it.
        $titleError = $this->resolveTitle($item);
        if ($item->title === '' && $titleError === null) {
            return $this->redirectToItems($request, $response, $name);
        }

        $slug = $item->slug !== '' ? $item->slug : Slug::sanitize($item->title);
        // Ensure uniqueness by appending -2, -3, …
        $base = $slug;
        $i    = 2;
        while (!$this->collections->slugAvailable($name, $slug)) {
            $slug = $base . '-' . $i++;
        }
        $item->slug = $slug;

        $errorKey = $this->applyVisibility($item, $data) ?? $titleError;
        $missing  = $this->requiredMissing($item, false);
        if ($errorKey !== null || $missing !== []) {
            return $this->invalidForm($request, $response, $item, true, $errorKey, missing: $missing);
        }
        // Who created it: a contributor's "own" content (ContentRights).
        $item->createdBy = $this->rights?->userId();

        $filePath = rtrim($this->collections->itemDir($name, $slug), '/') . '/item.txt';
        $this->collections->save($item, $filePath);
        $this->cache->flush();
        $this->events?->dispatch('collection.item.saved', [
            'collection' => $name, 'slug' => $slug, 'title' => $item->title, 'created' => true,
        ]);
        $this->dispatchReview($item, Visibility::DRAFT);

        return $this->redirectToItems($request, $response, $name);
    }

    // ─── Edit form ───

    public function editForm(Request $request, Response $response, array $args): Response
    {
        $name = (string) ($args['name'] ?? '');
        if (!$this->canAccess($name)) {
            return $this->forbidden($response);
        }
        $slug = (string) ($args['slug'] ?? '');
        $lang = $this->editLang($request);

        $item = $this->repoFor($lang)->find($name, $slug);
        if ($item === null) {
            return $response->withStatus(404);
        }
        if ($this->rights !== null && !$this->rights->maySeeItem($item)) {
            return $this->forbidden($response);
        }
        // Its author's own live item: the form opens their pending revision (0.57).
        $live = $item;
        if ($this->rights?->mayReviseItem($item) && ($proposed = $this->repoFor($lang)->withRevision($item)) !== null) {
            $item = $proposed;
        }

        $schema = $this->collections->schema($name);

        // `?from=default` on a translation: start from the default text (not stored until saved).
        $fromDefault = false;
        if ($lang !== null && $item->translated && ($request->getQueryParams()['from'] ?? '') === 'default'
            && ($default = $this->collections->in('')->find($name, $slug)) !== null) {
            $item->title = $default->title;
            $item->body  = $default->body;
            $item->extra = $default->extra;
            $fromDefault = true;
        }

        // `?version=<id>`: the form filled with an earlier version (0.61), nothing stored until saved.
        $fromVersion = null;
        $wanted = $request->getQueryParams()['version'] ?? null;
        if (is_string($wanted) && $this->mayEdit($item)) {
            $fromVersion = $this->collections->history()?->version($item->filePath, $lang ?? '', $wanted);
            if ($fromVersion !== null) {
                $item = $this->repoFor($lang)->withVersion($item, $fromVersion);
            }
        }

        return $this->twig->render($response, '@admin/collections/form.twig', [
            ...$this->navContext($name),
            'collectionName'  => $name,
            'collectionLabel' => $schema['label'] ?? Slug::label($name),
            'schema'          => $schema,
            'fields'          => $this->fieldOptions->resolveFields(FieldSchema::normalize($schema['fields'] ?? [])),
            'fieldLayout'     => TemplateBlocks::arrange($schema['tabs'] ?? null, FieldSchema::normalize($schema['fields'] ?? []), true, false),
            'item'            => $item,
            'listQuery'       => self::listQuery($request),
            ...$this->titleContext($name, $item, $lang),
            ...$this->languageData($name, $lang, $slug),
            'fromDefault'     => $fromDefault,
            'fromVersion'     => $fromVersion,
            'restored'        => ($request->getQueryParams()['restored'] ?? '') === '1',
            ...$this->historyLink($live, $lang),
            // A delete refused because the item changed since its form was opened.
            'deleteConflict'  => ($request->getQueryParams()['conflict'] ?? '') === 'delete',
            'csrf'            => $this->csrfFields($request),
            ...$this->versionContext($item, $lang),
            'usedBy'          => $this->usedByRows($name, $item->slug, $lang),
            ...$this->reviewData($item),
            ...$this->revisionData($live, $lang),
            'revisionNotice'  => in_array($notice = (string) ($request->getQueryParams()['revision'] ?? ''), self::REVISION_NOTICES, true) ? $notice : null,
        ]);
    }

    /** "Used by" card: who points at this item through a select field (see PageController). */
    private function usedByRows(string $name, string $slug, ?string $lang): array
    {
        if ($this->usedBy === null || $slug === '') {
            return [];
        }
        try {
            $rows = ($this->usedBy)('item', $name . '/' . $slug, $lang ?? '');
        } catch (\Throwable) {
            return [];
        }
        return PageController::withEditUrls($rows, $this->adminPath, $lang, $this->groups);
    }

        /** Optimistic locking (ContentVersion): the file a save of $item writes in $lang. */
    private function versionedFile(CollectionItem $item, ?string $lang): ?string
    {
        if ($lang === null) {
            return $item->filePath;
        }
        return $item->translated ? $item->translationFile : null;
    }

    /** The posted base version a re-rendered form keeps (none after "overwrite anyway"). */
    private static function postedBase(array $data): ?string
    {
        $base = trim((string) ($data['base_version'] ?? ''));
        return $base === '' || !empty($data['force_overwrite']) ? null : $base;
    }

    /** PageMoves key of an item (`:` never is in a page path, so the two kinds cannot meet). */
    private static function moveKey(string $name, string $slug): string
    {
        return 'item:' . Slug::sanitize($name) . '/' . Slug::sanitize($slug);
    }

    /** The item that was at $slug before a rename in the admin, in $lang; null when none is recorded or it is gone. */
    private function movedItem(string $name, string $slug, ?string $lang): ?CollectionItem
    {
        $to = $this->moves?->resolve(self::moveKey($name, $slug));
        return $to === null ? null : $this->repoFor($lang)->find($name, basename($to));
    }

    /**
     * A save posted to the item's old slug (renamed since the form was
     * opened): the form again at its new address with the editor's input and
     * a notice (409), nothing saved — see PageController::movedForm().
     */
    private function movedForm(Request $request, Response $response, CollectionItem $item, ?string $lang, string $from, array $data): Response
    {
        return $this->invalidForm($request, $response, $item, false, null, $lang, self::postedBase($data), extra: [
            // Changed as well (not only renamed): "overwrite anyway" at once.
            'conflict'   => ContentVersion::conflicts($data, $this->formFile($item, $lang)),
            'movedFrom'  => $from,
            'movedUrl'   => self::keepList($request, $this->itemEditUrl($item->collection, $item->slug, $lang)),
            'postedSlug' => null,
        ]);
    }

    /** The file this form's save compares base_version with: a revising contributor's revision, else the live one. */
    private function formFile(CollectionItem $item, ?string $lang): ?string
    {
        if ($this->rights?->mayReviseItem($item) && is_file($file = $this->repoFor($lang)->revisionFile($item))) {
            return $file;
        }
        return $this->versionedFile($item, $lang);
    }

    /** `baseVersion` + `reloadUrl` for the edit form; a conflict re-render keeps the posted base. */
    private function versionContext(CollectionItem $item, ?string $lang, ?string $base = null): array
    {
        return [
            'baseVersion' => $base ?? ContentVersion::of($this->formFile($item, $lang)),
            'reloadUrl'   => $this->adminPath . '/collections/' . $item->collection . '/' . $item->slug . '/edit'
                . ($lang !== null ? '?lang=' . rawurlencode($lang) : ''),
        ];
    }

    // ─── Update ───

    public function update(Request $request, Response $response, array $args): Response
    {
        $name = (string) ($args['name'] ?? '');
        if (!$this->canAccess($name)) {
            return $this->forbidden($response);
        }
        $slug = (string) ($args['slug'] ?? '');
        if (($lang = $this->editLang($request)) !== null) {
            return $this->updateTranslation($request, $response, $name, $slug, $lang);
        }

        $item      = $this->collections->in('')->find($name, $slug);
        $movedFrom = null;
        if ($item === null && ($item = $this->movedItem($name, $slug, null)) !== null) {
            $movedFrom = $slug;
        }
        if ($item === null) {
            return $response->withStatus(404);
        }
        // Their own live item: a contributor's save is a pending revision (0.57).
        if ($this->rights?->mayReviseItem($item)) {
            return $this->saveRevision($request, $response, $item, null, $movedFrom);
        }
        if (!$this->mayEdit($item)) {
            return $this->forbidden($response);
        }
        $before = $item->status;

        $data = (array) $request->getParsedBody();

        $item->title     = trim((string) ($data['title'] ?? $item->title));
        $item->body      = rtrim((string) ($data['body'] ?? ''));
        $item->sort      = ($data['sort'] ?? '') !== '' ? (int) $data['sort'] : null;

        // Over the stored keys: one the schema does not declare (a task's sync
        // id, a field dropped from the schema) stays, like on pages.
        $schema      = $this->collections->schema($name);
        $item->extra = array_replace($item->extra, $this->extractExtraFields($data, $schema));

        if ($movedFrom !== null) {
            $this->applyVisibility($item, $data);
            return $this->movedForm($request, $response, $item, null, $movedFrom, $data);
        }
        if (ContentVersion::conflicts($data, $this->versionedFile($item, null))) {
            $this->applyVisibility($item, $data);
            return $this->invalidForm($request, $response, $item, false, null, null, (string) $data['base_version']);
        }
        $errorKey = $this->applyVisibility($item, $data) ?? $this->resolveTitle($item);
        $newSlug  = Slug::sanitize((string) ($data['slug'] ?? ''));
        $renames  = $newSlug !== '' && $newSlug !== $item->slug;
        if ($renames && !$this->collections->slugAvailable($name, $newSlug)) {
            $errorKey ??= 'slug_taken_item';
        }
        $missing  = $this->requiredMissing($item, false);
        if ($errorKey !== null || $missing !== []) {
            return $this->invalidForm($request, $response, $item, false, $errorKey, null, self::postedBase($data), $missing);
        }

        $previousSlug = $item->slug;
        if ($renames) {
            try {
                $this->collections->rename($item, $newSlug);
            } catch (\RuntimeException) {
                // Taken since the check above, or the folder is not writable.
                return $this->invalidForm($request, $response, $item, false,
                    $this->collections->slugAvailable($name, $newSlug) ? 'slug_rename_failed' : 'slug_taken_item', null, self::postedBase($data));
            }
        }

        try {
            $this->collections->save($item);
        } catch (\Throwable $e) {
            // Nothing was saved, so the slug must not have changed either.
            if ($item->slug !== $previousSlug) {
                try {
                    $this->collections->rename($item, $previousSlug);
                } catch (\Throwable) {
                    // The new slug stands; the old address leads to it.
                    $this->moves?->record(self::moveKey($name, $previousSlug), self::moveKey($name, $item->slug));
                }
                $this->cache->flush();
            }
            throw $e;
        }
        if ($item->slug !== $previousSlug) {
            $this->moves?->record(self::moveKey($name, $previousSlug), self::moveKey($name, $item->slug));
        }
        $this->cache->flush();
        $this->events?->dispatch('collection.item.saved', [
            'collection' => $name, 'slug' => $item->slug, 'title' => $item->title, 'created' => false,
        ] + ($item->slug !== $previousSlug ? ['previous_slug' => $previousSlug] : []));
        $this->dispatchReview($item, $before);

        return $this->redirectToItems($request, $response, $name);
    }

    /**
     * Save a translation (`?lang=en`): title, body, the translatable fields
     * and the translation's own visibility. Slug, sort and `translate: false`
     * fields belong to the item and are edited in the default language.
     */
    private function updateTranslation(Request $request, Response $response, string $name, string $slug, string $lang): Response
    {
        $repo      = $this->repoFor($lang);
        $item      = $repo->find($name, $slug);
        $movedFrom = null;
        if ($item === null && ($item = $this->movedItem($name, $slug, $lang)) !== null) {
            $movedFrom = $slug;
        }
        if ($item === null) {
            return $response->withStatus(404);
        }
        if ($this->rights?->mayReviseItem($item)) {
            return $this->saveRevision($request, $response, $item, $lang, $movedFrom);
        }
        if (!$this->mayEdit($item)) {
            return $this->forbidden($response);
        }
        $created = !$item->translated;
        // A translation not written yet has the default's status: it starts as a draft.
        $before  = $item->translated ? $item->status : Visibility::DRAFT;
        $data    = (array) $request->getParsedBody();
        $schema  = $this->collections->schema($name);

        $item->title = trim((string) ($data['title'] ?? $item->title));
        $item->body  = rtrim((string) ($data['body'] ?? ''));
        $shared      = array_flip($this->collections->sharedFields($name));
        foreach ($this->extractExtraFields($data, $schema) as $key => $value) {
            if (!isset($shared[$key])) {
                $item->extra[$key] = $value;
            }
        }

        if ($movedFrom !== null) {
            $this->applyVisibility($item, $data);
            return $this->movedForm($request, $response, $item, $lang, $movedFrom, $data);
        }
        if (ContentVersion::conflicts($data, $this->versionedFile($item, $lang))) {
            $this->applyVisibility($item, $data);
            return $this->invalidForm($request, $response, $item, false, null, $lang, (string) $data['base_version']);
        }
        $errorKey = $this->applyVisibility($item, $data) ?? $this->resolveTitle($item);
        $missing  = $this->requiredMissing($item, true);
        if ($errorKey !== null || $missing !== []) {
            return $this->invalidForm($request, $response, $item, false, $errorKey, $lang, self::postedBase($data), $missing);
        }

        $repo->saveTranslation($item);
        $this->cache->flush();
        $this->events?->dispatch('collection.item.saved', [
            'collection' => $name, 'slug' => $item->slug, 'title' => $item->title, 'created' => false,
            'lang' => $lang, 'translation_created' => $created,
        ]);
        $this->dispatchReview($item, $before, ['lang' => $lang]);

        return $response->withStatus(302)->withHeader(
            'Location',
            self::keepList($request, $this->itemEditUrl($name, $item->slug, $lang)),
        );
    }

    // ─── Pending revisions (0.57, Support\Revision) ───

    private const REVISION_NOTICES = ['published', 'returned', 'discarded', 'conflict', 'gone', 'unsubmitted', 'incomplete'];

    /**
     * A contributor saves their own live item: title, fields and body become
     * its revision (`review=submit` ⇒ waiting for review, `draft` ⇒ not
     * submitted, none ⇒ as it was). Slug, sort, status and dates stay live.
     */
    private function saveRevision(Request $request, Response $response, CollectionItem $live, ?string $lang, ?string $movedFrom = null): Response
    {
        $repo     = $this->repoFor($lang);
        $data     = (array) $request->getParsedBody();
        $revision = $repo->revision($live);
        $item     = $revision !== null ? $repo->withRevision($live, $revision) : clone $live;
        $schema   = $this->collections->schema($live->collection);

        $item->title = trim((string) ($data['title'] ?? $item->title));
        $item->body  = rtrim((string) ($data['body'] ?? ''));
        $shared      = $lang !== null ? array_flip($this->collections->sharedFields($live->collection)) : [];
        foreach ($this->extractExtraFields($data, $schema) as $key => $value) {
            if (!isset($shared[$key])) {
                $item->extra[$key] = $value;
            }
        }

        if ($movedFrom !== null) {
            return $this->movedForm($request, $response, $item, $lang, $movedFrom, $data);
        }
        if (ContentVersion::conflicts($data, $revision['file'] ?? $this->versionedFile($live, $lang))) {
            return $this->invalidForm($request, $response, $item, false, null, $lang, (string) $data['base_version']);
        }
        $errorKey = $this->resolveTitle($item);
        $state    = match ((string) ($data['review'] ?? '')) {
            'submit' => Revision::PENDING,
            'draft'  => Revision::DRAFT,
            default  => $revision['state'] ?? Revision::DRAFT,
        };
        $missing = $state === Revision::PENDING ? $this->requiredMissing($item, $lang !== null) : [];
        if ($errorKey !== null || $missing !== []) {
            return $this->invalidForm($request, $response, $item, false, $errorKey, $lang, self::postedBase($data), $missing);
        }

        $repo->saveRevision(
            $item,
            $state,
            $this->rights?->userId(),
            $revision['base'] ?? ContentVersion::of($this->versionedFile($live, $lang)),
            $state === Revision::PENDING ? null : ($revision['note'] ?? null),
        );
        $this->recent?->record(\Station0\Service\RecentEntries::item($item->collection, $item->slug), $lang ?? '');
        if ($state === Revision::PENDING && ($revision['state'] ?? null) !== Revision::PENDING) {
            $this->events?->dispatch('collection.item.submitted', [
                'collection' => $item->collection, 'slug' => $item->slug, 'title' => $item->title,
                'status' => $live->status, 'revision' => true, 'by' => $this->rights?->userId(),
                'created_by' => $item->createdBy, 'note' => null,
            ] + ($lang !== null ? ['lang' => $lang] : []));
        }
        return $response->withStatus(302)->withHeader('Location', self::keepList($request, $this->itemEditUrl($item->collection, $item->slug, $lang) . '#revision'));
    }

    /**
     * `POST /collections/{name}/{slug}/revision` (`?lang=`): publish,
     * force-publish, return (editors) or discard (editors, or the author) —
     * see PageController::revision().
     */
    public function revision(Request $request, Response $response, array $args): Response
    {
        $name = (string) ($args['name'] ?? '');
        if (!$this->canAccess($name)) {
            return $this->forbidden($response);
        }
        $slug = (string) ($args['slug'] ?? '');
        $lang = $this->editLang($request);
        $repo = $this->repoFor($lang);
        $live = $repo->find($name, $slug);
        if ($live === null) {
            return $response->withStatus(404);
        }
        $data     = (array) $request->getParsedBody();
        $action   = (string) ($data['revision_action'] ?? '');
        $revision = $repo->revision($live);
        $back     = fn (string $notice): Response => $response->withStatus(303)
            ->withHeader('Location', self::keepList($request, $this->itemEditUrl($name, $slug, $lang, ['revision' => $notice]) . '#revision'));

        $reviewer = $this->rights === null || !$this->rights->restricted();
        $author   = $this->rights !== null && $this->rights->mayReviseItem($live);
        if (!$reviewer && !($author && $action === 'discard')) {
            return $this->forbidden($response);
        }
        if ($revision === null) {
            return $back('gone');
        }
        $payload = [
            'collection' => $name, 'slug' => $slug, 'title' => $live->title, 'status' => $live->status,
            'revision' => true, 'by' => $this->rights?->userId(), 'created_by' => $live->createdBy,
        ] + ($lang !== null ? ['lang' => $lang] : []);

        switch ($action) {
            case 'discard':
                $repo->deleteRevision($live);
                return $back('discarded');

            case 'return':
                $note = trim(preg_replace('/\s+/u', ' ', (string) ($data['review_note'] ?? '')) ?? '');
                $note = $note !== '' ? mb_substr($note, 0, 2000) : null;
                Revision::mark($revision['file'], Revision::DRAFT, $note);
                $this->events?->dispatch('collection.item.returned', ['note' => $note] + $payload);
                return $back('returned');

            case 'publish':
            case 'force-publish':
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
                $item = $repo->withRevision($live, $revision);
                if ($this->requiredMissing($item, $lang !== null) !== []) {
                    return $back('incomplete');
                }
                $publish = fn () => $lang !== null ? $repo->saveTranslation($item) : $repo->save($item);
                ($history = $repo->history()) !== null ? $history->during(ContentHistory::REVISION, $publish) : $publish();
                $repo->deleteRevision($live);
                $this->cache->flush();
                $this->events?->dispatch('collection.item.saved', [
                    'collection' => $name, 'slug' => $slug, 'title' => $item->title, 'created' => false, 'revision' => true,
                ] + ($lang !== null ? ['lang' => $lang, 'translation_created' => !$live->translated] : []));
                $this->events?->dispatch('collection.item.approved', ['title' => $item->title, 'note' => null] + $payload);
                return $back('published');
        }
        return $response->withStatus(400);
    }

    /**
     * Revision part of the item form (see PageController::revisionData()).
     *
     * @return array<string, mixed>
     */
    private function revisionData(CollectionItem $live, ?string $lang): array
    {
        if ($this->rights === null || $live->filePath === '') {
            return [];
        }
        $repo     = $this->repoFor($lang);
        $revising = $this->rights->mayReviseItem($live);
        $revision = $repo->revision($live);
        if (!$revising && ($revision === null || $this->rights->restricted())) {
            return [];
        }
        $data = [
            'revising'       => $revising,
            'revision'       => null,
            'revisionAction' => $this->adminPath . '/collections/' . rawurlencode($live->collection) . '/' . rawurlencode($live->slug)
                . '/revision' . ($lang !== null ? '?lang=' . rawurlencode($lang) : ''),
        ];
        if ($revision !== null) {
            $proposed = $repo->withRevision($live, $revision);
            $data['revision'] = [
                'state'   => $revision['state'],
                'at'      => $revision['at'],
                'note'    => $revision['note'],
                'version' => ContentVersion::of($revision['file']),
                'stale'   => $revision['base'] !== ''
                    && !hash_equals(ContentVersion::of($this->versionedFile($live, $lang)), $revision['base']),
                'missing' => $this->requiredMissing($proposed, $lang !== null),
                'diff'    => ContentDiff::rows($this->diffRows($live, $lang), $this->diffRows($proposed, $lang)),
            ];
        }
        return $data;
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    private function diffRows(CollectionItem $item, ?string $lang): array
    {
        $t      = (array) ($this->twig->getEnvironment()->getGlobals()['t'] ?? []);
        $shared = $lang !== null ? array_flip($this->collections->sharedFields($item->collection)) : [];
        $rows   = ['title' => [(string) ($t['page_field_title'] ?? 'Title'), $item->title]];
        foreach (FieldSchema::normalize($this->collections->schema($item->collection)['fields'] ?? []) as $field) {
            $key = strtolower((string) ($field['name'] ?? ''));
            if (FieldSchema::isDisplay($field) || isset($shared[$key])) {
                continue;
            }
            $rows['f:' . $key] = [
                (string) ($field['label'] ?? $key) ?: $key,
                $item->extra[$key] ?? null,
                ($field['type'] ?? '') === 'markdown' ? 'markdown' : 'text',
            ];
        }
        foreach ($item->extra as $key => $value) {
            $rows['f:' . strtolower((string) $key)] ??= [(string) $key, $value];
        }
        $rows['body'] = [(string) ($t['revision_body'] ?? 'Text'), $item->body, 'markdown'];
        return $rows;
    }

    // ─── History (0.61, ContentHistory; see PageController) ───

    /** The "History" link of the edit form. @return array<string, mixed> */
    private function historyLink(CollectionItem $item, ?string $lang): array
    {
        $history = $this->collections->history();
        if ($history === null || !$history->enabled() || $item->filePath === '' || !$this->mayEdit($item)) {
            return [];
        }
        $count = $history->count($item->filePath, $lang ?? '');
        return $lang !== null && !$item->translated && $count === 0 ? []
            : ['historyUrl' => $this->historyUrl($item, $lang), 'historyCount' => $count];
    }

    private function historyUrl(CollectionItem $item, ?string $lang, array $query = []): string
    {
        $query = ($lang !== null ? ['lang' => $lang] : []) + $query;
        return $this->adminPath . '/collections/' . $item->collection . '/' . $item->slug . '/history'
            . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    /** @return array{kind: string, rows: list<array<string, mixed>>}|null see PageController::conflictDiff() */
    private function conflictDiff(CollectionItem $posted, ?string $lang, string $base): ?array
    {
        $repo = $this->repoFor($lang);
        $live = $repo->find($posted->collection, $posted->slug);
        if ($live === null || $this->rights?->mayReviseItem($live)) {
            return null;
        }
        $version = $base !== '' ? $repo->history()?->versionByHash($live->filePath, $lang ?? '', $base) : null;
        return $version !== null
            ? ['kind' => 'theirs', 'rows' => ContentDiff::rows($this->diffRows($repo->withVersion($live, $version), $lang), $this->diffRows($live, $lang))]
            : ['kind' => 'yours', 'rows' => ContentDiff::rows($this->diffRows($live, $lang), $this->diffRows($posted, $lang))];
    }

    /** The item a history request is about, when the user may save it; else the refusal. */
    private function historyItem(Request $request, Response $response, array $args): CollectionItem|Response
    {
        $name = (string) ($args['name'] ?? '');
        if (!$this->canAccess($name)) {
            return $this->forbidden($response);
        }
        $item = $this->repoFor($this->editLang($request))->find($name, (string) ($args['slug'] ?? ''));
        if ($item === null || !($this->collections->history()?->enabled() ?? false)) {
            return $response->withStatus(404);
        }
        return $this->mayEdit($item) ? $item : $this->forbidden($response);
    }

    public function history(Request $request, Response $response, array $args): Response
    {
        $live = $this->historyItem($request, $response, $args);
        if ($live instanceof Response) {
            return $live;
        }
        $lang = $this->editLang($request);
        $name = $live->collection;
        return $this->historyScreen(
            $request,
            $response,
            $this->collections->history(),
            $live->filePath,
            $lang,
            $this->versionedFile($live, $lang),
            function (array $version) use ($live, $lang): array {
                $item = $this->repoFor($lang)->withVersion($live, $version);
                return [
                    'diff'    => ContentDiff::rows($this->diffRows($live, $lang), $this->diffRows($item, $lang)),
                    'missing' => $this->requiredMissing($item, $lang !== null),
                    'files'   => array_values(array_diff(
                        self::goneFiles(dirname($live->filePath), $item->extra, $item->body),
                        self::goneFiles(dirname($live->filePath), $live->extra, $live->body),
                    )),
                ];
            },
            [
                'entry'      => $live,
                'kind'       => 'item',
                'editUrl'    => $this->itemEditUrl($name, $live->slug, $lang),
                'historyUrl' => $this->historyUrl($live, null),
                'restoreUrl' => $this->adminPath . '/collections/' . $name . '/' . $live->slug . '/restore'
                    . ($lang !== null ? '?lang=' . rawurlencode($lang) : ''),
                ...$this->navContext($name),
                ...$this->languageData($name, $lang),
            ],
        );
    }

    /** `POST /collections/{name}/{slug}/restore`: see PageController::restore(). */
    public function restore(Request $request, Response $response, array $args): Response
    {
        $live = $this->historyItem($request, $response, $args);
        if ($live instanceof Response) {
            return $live;
        }
        $lang    = $this->editLang($request);
        $repo    = $this->repoFor($lang);
        $data    = (array) $request->getParsedBody();
        $history = $repo->history();
        $id      = is_string($data['version'] ?? null) ? $data['version'] : '';
        $back    = fn (string $notice): Response => $response->withStatus(303)
            ->withHeader('Location', $this->historyUrl($live, $lang, ['v' => $id, 'history' => $notice]));

        $version = $history->version($live->filePath, $lang ?? '', $id);
        if ($version === null) {
            return $response->withStatus(303)->withHeader('Location', $this->historyUrl($live, $lang, ['history' => 'gone']));
        }
        if (ContentVersion::conflicts($data, $this->versionedFile($live, $lang))) {
            return $back('conflict');
        }
        $item = $repo->withVersion($live, $version);
        if ($live->translated && self::sameState($live->extra, $live->title, $live->body, $item->extra, $item->title, $item->body)) {
            return $back('same');
        }
        if ($this->requiredMissing($item, $lang !== null) !== []) {
            return $back('incomplete');
        }
        if ($lang !== null && trim($version['body']) === '') {
            $item->body = '';   // it followed the default text: so it does again
        }
        $history->during(ContentHistory::RESTORE, fn () => $lang !== null ? $repo->saveTranslation($item) : $repo->save($item));
        $this->cache->flush();
        $this->events?->dispatch('collection.item.saved', [
            'collection' => $item->collection, 'slug' => $item->slug, 'title' => $item->title, 'created' => false, 'restored' => true,
        ] + ($lang !== null ? ['lang' => $lang, 'translation_created' => !$live->translated] : []));
        return $response->withStatus(303)->withHeader('Location', $this->itemEditUrl($item->collection, $item->slug, $lang, ['restored' => 1]));
    }

    private function itemEditUrl(string $name, string $slug, ?string $lang, array $query = []): string
    {
        $query = ($lang !== null ? ['lang' => $lang] : []) + $query;
        return $this->adminPath . '/collections/' . $name . '/' . $slug . '/edit' . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    // ─── Delete ───

    public function delete(Request $request, Response $response, array $args): Response
    {
        $name = (string) ($args['name'] ?? '');
        if (!$this->canAccess($name)) {
            return $this->forbidden($response);
        }
        $slug = (string) ($args['slug'] ?? '');
        // A contributor deletes only their own unpublished item.
        if ($this->rights !== null && !$this->rights->mayEditItemRef($name, $slug)) {
            return $this->forbidden($response);
        }

        $data = (array) $request->getParsedBody();

        // `?lang=en` deletes that translation only; the item stays.
        if (($lang = $this->editLang($request)) !== null) {
            $item = $this->collections->in('')->find($name, $slug);
            if ($item === null) {
                return $response->withStatus(404);
            }
            if (($translated = $this->repoFor($lang)->find($name, $slug)) !== null
                && ContentVersion::conflicts($data, $this->versionedFile($translated, $lang))) {
                return $this->deleteConflict($request, $response, $name, $slug, $lang);
            }
            if ($this->collections->deleteTranslation($item, $lang)) {
                $this->cache->flush();
                $this->events?->dispatch('collection.item.translation.deleted', [
                    'collection' => $name, 'slug' => $slug, 'title' => $item->title, 'lang' => $lang,
                ]);
            }
            return $response->withStatus(302)->withHeader(
                'Location',
                self::keepList($request, $this->itemEditUrl($name, $slug, null)),
            );
        }

        $item    = $this->collections->in('')->find($name, $slug);
        if ($item !== null && ContentVersion::conflicts($data, $this->versionedFile($item, null))) {
            return $this->deleteConflict($request, $response, $name, $slug, null);
        }
        $deleted = $this->collections->delete($name, $slug);
        $this->cache->flush();
        if ($deleted && $item !== null) {
            $this->events?->dispatch('collection.item.deleted', [
                'collection' => $name, 'slug' => $slug, 'title' => $item->title,
            ]);
        }

        return $this->redirectToItems($request, $response, $name);
    }

    /**
     * A delete posted from a form opened before someone changed the item (or
     * translation): nothing deleted, back to the edit form with a notice.
     */
    private function deleteConflict(Request $request, Response $response, string $name, string $slug, ?string $lang): Response
    {
        return $response->withStatus(303)->withHeader('Location', self::keepList($request, $this->itemEditUrl($name, $slug, $lang, ['conflict' => 'delete'])));
    }

    // ─── Helpers ───

    /** May this user change the item (save, rename, delete, upload)? */
    private function mayEdit(CollectionItem $item): bool
    {
        return $this->rights === null || $this->rights->mayEditItem($item);
    }

    /** "Return to author" stores the editor's note; submitting or publishing clears it. */
    private function applyReviewNote(CollectionItem $item, array $data, string $before): void
    {
        if (($data['review'] ?? '') === 'return' && !($this->rights?->restricted() ?? false)) {
            $note = trim(preg_replace('/\s+/u', ' ', (string) ($data['review_note'] ?? '')) ?? '');
            $item->reviewNote = $note !== '' ? mb_substr($note, 0, 2000) : null;
        } elseif ($item->status !== Visibility::DRAFT || $before === Visibility::PENDING) {
            $item->reviewNote = null;
        }
    }

    /** `collection.item.submitted` / `.approved` / `.returned` for a save from $before. */
    private function dispatchReview(CollectionItem $item, string $before, array $extra = []): void
    {
        $kind = $this->rights?->transition($before, $item->status);
        if ($kind === null) {
            return;
        }
        $this->events?->dispatch('collection.item.' . $kind, [
            'collection' => $item->collection, 'slug' => $item->slug, 'title' => $item->title,
            'status' => $item->status, 'by' => $this->rights->userId(), 'created_by' => $item->createdBy,
            'note' => $item->reviewNote,
        ] + $extra);
    }

    /** Edit-form flags of the review workflow (null = new item). */
    private function reviewData(?CollectionItem $item): array
    {
        $restricted = $this->rights !== null && $this->rights->restricted();
        return [
            'contributor' => $restricted,
            'reviewer'    => $this->rights !== null && !$restricted,
            'readOnly'    => $item !== null && !$this->mayEdit($item) && !($this->rights?->mayReviseItem($item) ?? false),
        ];
    }

    private function canAccess(string $name): bool
    {
        return $this->groups === null || $this->groups->canAccessCollection($name);
    }

    /**
     * Which nav tab is active, its label (for the page title) and where "back"
     * leads, for a collection's pages.
     * A single-collection group has no list page of its own — its tab links
     * straight to the items, so there is nothing to go back to.
     */
    private function navContext(string $name): array
    {
        $group = $this->groups?->groupOfCollection($name);
        if ($group === null) {
            return [
                'activeNav'    => 'collections',
                'sectionLabel' => null,
                'backUrl'      => $this->adminPath . '/collections',
                'backLabel'    => null,
            ];
        }
        $single = $this->groups->path($group) !== '/groups/' . $group['id'];
        return [
            'activeNav'    => 'group-' . $group['id'],
            'sectionLabel' => $group['label'],
            'backUrl'      => $single ? null : $this->adminPath . '/groups/' . $group['id'],
            'backLabel'    => $group['label'],
        ];
    }

    /**
     * Fills in a computed title (see CollectionRepository::titleSpec()) so
     * the form can derive the slug from it; the repository recomputes on save.
     * Returns an error key when the pattern comes out empty and there is no
     * typed title to use instead.
     */
    private function resolveTitle(CollectionItem $item): ?string
    {
        $spec = $this->collections->titleSpec($item->collection);
        if ($spec === null) {
            return null;
        }
        $computed = (string) $this->collections->computeTitle($item);
        if ($spec['input'] !== 'editable' || $item->title === '') {
            if ($computed === '') {
                return 'collections_title_from_empty';
            }
            $item->title = $computed;
        }
        return null;
    }

    /**
     * Computed-title data for the item form: the spec, the labels of the
     * fields it uses, and whether an existing item still follows it.
     */
    private function titleContext(string $name, ?CollectionItem $item, ?string $lang = null): array
    {
        $spec = $this->collections->titleSpec($name);
        if ($spec === null) {
            return ['titleSpec' => null];
        }
        $labels = [];
        foreach (FieldSchema::normalize($this->collections->schema($name)['fields'] ?? []) as $field) {
            $labels[strtolower((string) ($field['name'] ?? ''))] = (string) ($field['label'] ?? $field['name'] ?? '');
        }
        return [
            'titleSpec'   => $spec + [
                'labels' => array_map(fn (string $f) => $labels[$f] ?? $f, $spec['fields']),
            ],
            'titleInSync' => $item === null || $item->filePath === '' || $this->repoFor($lang)->titleInSync($item),
        ];
    }

    /**
     * Status / PublishAt / ExpireAt from the form (see Visibility::fromForm());
     * returns a translation key when the schedule is invalid.
     */
    private function applyVisibility(CollectionItem $item, array $data): ?string
    {
        $before = $item->status;
        $v = Visibility::fromForm($data, $item->status);
        if ($this->rights !== null) {
            // The `review` button decides (ContentRights::statusFor()); a
            // contributor's save never schedules.
            $v['status'] = $this->rights->statusFor(
                (string) ($data['review'] ?? ''),
                $this->rights->restricted() ? $item->status : ($v['status'] ?? $item->status),
            );
            if ($this->rights->restricted()) {
                unset($v['publishAt'], $v['expireAt']);
            }
        }
        $item->status = $v['status'] ?? $item->status;
        $this->applyReviewNote($item, $data, $before);
        if (array_key_exists('publishAt', $v)) {
            $item->publishAt = $v['publishAt'];
        }
        if (array_key_exists('expireAt', $v)) {
            $item->expireAt = $v['expireAt'];
        }
        return Visibility::validate($item->publishAt, $item->expireAt);
    }

    /**
     * Required schema fields the item leaves empty — only when it is saved as
     * published ({@see RequiredFields::applies()}). A translation skips the
     * `translate: false` fields (checked on the default language).
     *
     * @return list<array<string, mixed>>
     */
    private function requiredMissing(CollectionItem $item, bool $translation): array
    {
        if (!RequiredFields::applies($item->status)) {
            return [];
        }
        return RequiredCheck::itemMissing($this->collections->schema($item->collection), $item, $translation);
    }

    /**
     * Re-render the item form with the posted values and an error (422) —
     * or, with no $errorKey and no $missing, the edit-conflict notice
     * (409, ContentVersion).
     *
     * @param list<array<string, mixed>> $missing  Required fields left empty (RequiredFields).
     * @param array<string, mixed>       $extra    View data over the defaults.
     */
    private function invalidForm(Request $request, Response $response, CollectionItem $item, bool $isNew, ?string $errorKey, ?string $lang = null, ?string $base = null, array $missing = [], array $extra = []): Response
    {
        $name     = $item->collection;
        $schema   = $this->collections->schema($name);
        $conflict = $errorKey === null && $missing === [];
        $posted   = ((array) $request->getParsedBody())['slug'] ?? null;
        return $this->twig->render($response->withStatus($conflict ? 409 : 422), '@admin/collections/form.twig', [
            ...$this->navContext($name),
            'collectionName'  => $name,
            'collectionLabel' => $schema['label'] ?? Slug::label($name),
            'schema'          => $schema,
            'fields'          => $this->fieldOptions->resolveFields(FieldSchema::normalize($schema['fields'] ?? [])),
            'fieldLayout'     => TemplateBlocks::arrange($schema['tabs'] ?? null, FieldSchema::normalize($schema['fields'] ?? []), true, false),
            'item'            => $item,
            'isNew'           => $isNew,
            'listQuery'       => self::listQuery($request),
            ...$this->titleContext($name, $item, $lang),
            ...($isNew ? [] : $this->languageData($name, $lang, $item->slug)),
            'errorKey'        => $errorKey,
            'requiredMissing' => $missing,
            'conflict'        => $conflict,
            'conflictDiff'    => $conflict ? $this->conflictDiff($item, $lang, (string) $base) : null,
            'csrf'            => $this->csrfFields($request),
            ...($isNew ? [] : $this->versionContext($item, $lang, $base !== '' ? $base : null)),
            ...($isNew ? [] : ['reloadUrl' => self::keepList($request, $this->itemEditUrl($name, $item->slug, $lang))]),
            'usedBy'          => $isNew ? [] : $this->usedByRows($name, $item->slug, $lang),
            ...$this->reviewData(null),
            ...($isNew || ($live = $this->repoFor($lang)->find($name, $item->slug)) === null
                ? [] : [...$this->revisionData($live, $lang), ...$this->historyLink($live, $lang)]),
            // The slug as typed; the item still has the old one.
            'postedSlug'      => !$isNew && is_scalar($posted) ? trim((string) $posted) : null,
            ...$extra,
        ]);
    }

    /**
     * Schema fields from the form, keyed as front matter stores them
     * (lower-cased) and sanitized like page fields. Only declared fields
     * the form posted — the caller lays them over the stored ones.
     *
     * @return array<string, mixed>
     */
    private function extractExtraFields(array $data, array $schema): array
    {
        $extra = [];
        foreach (FieldSchema::normalize($schema['fields'] ?? []) as $field) {
            $name = (string) ($field['name'] ?? '');
            if ($name === '' || FieldSchema::isDisplay($field)) {
                continue;
            }
            $type  = (string) ($field['type'] ?? 'text');
            $value = $data[$name] ?? null;
            $key   = strtolower($name);

            if ($type === 'list') {
                continue; // no list field in the item form: a stored one stays
            }
            if ($type === 'boolean') {
                $extra[$key] = isset($data[$name]) ? 'true' : 'false';
            } elseif (FieldSchema::isMultiple($field)) {
                // Chips post `name[]`; a form without any chip posts the empty
                // marker `name` = '' — either way the list replaces the stored one.
                if (array_key_exists($name, $data)) {
                    $extra[$key] = PageFields::sanitizeValue($field, $value);
                }
            } elseif (is_array($value)) {
                continue;
            } elseif ($value !== null) {
                $extra[$key] = PageFields::sanitizeValue($field, $value);
            }
        }

        return $extra;
    }

    /** Back to the item list: the page of it the form was opened from ({@see listQuery()}). */
    private function redirectToItems(Request $request, Response $response, string $name): Response
    {
        $query = self::listQuery($request);
        return $response
            ->withHeader('Location', $this->adminPath . '/collections/' . $name . ($query !== '' ? '?' . $query : ''))
            ->withStatus(302);
    }

    /**
     * The item list's query string the editor came from: `list_query` posted by a form (a field name no
     * schema is likely to use), else `list` in the form's URL; '' = none.
     */
    private static function listQuery(Request $request): string
    {
        return ItemList::cleanQuery(((array) $request->getParsedBody())['list_query'] ?? $request->getQueryParams()['list'] ?? '');
    }

    /** An edit-form URL that keeps the request's `list=`. */
    private static function keepList(Request $request, string $url): string
    {
        $query = self::listQuery($request);
        if ($query === '') {
            return $url;
        }
        [$path, $anchor] = array_pad(explode('#', $url, 2), 2, null);
        return $path . (str_contains($path, '?') ? '&' : '?') . 'list=' . rawurlencode($query) . ($anchor !== null ? '#' . $anchor : '');
    }
}
