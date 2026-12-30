<?php

declare(strict_types=1);

namespace Station0\Plugin\Redirects;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\Page;
use Station0\Support\Csv;
use Station0\Support\LocalFormat;
use Station0\Support\SqliteOnHold;

/**
 * Admin: rule list + form + "Test a URL" ({adminPath}/redirects), the 404
 * log (/redirects/404) and the JSON endpoints the page panel uses.
 *
 * Editors manage exact, non-force rules; patterns, regexes and force rules
 * redirect broadly or hide pages, so they need an admin.
 */
final class AdminController
{
    /**
     * @param \Closure(): Log   $log
     * @param \Closure(): array $user  the signed-in admin user (id, email, roles, isAdmin)
     * @param ?\Closure(string, array): string $translate  admin string by key (for chart labels)
     */
    public function __construct(
        private readonly Store $store,
        private readonly \Closure $log,
        private readonly Twig $twig,
        private readonly ContentRepository $pages,
        private readonly \Closure $user,
        private readonly string $adminPath,
        private readonly ?Languages $languages = null,
        private readonly ?\Closure $translate = null,
        private readonly bool $countAll = false,
        private readonly LocalFormat $format = new LocalFormat(),
    ) {}

    public const RULES_PER_PAGE = 50;
    /** Rule list filter `kind` ⇒ test on a normalized rule. */
    public const KINDS = ['manual', 'auto', 'pattern', 'force', 'gone'];
    public const RULE_SORTS = ['from', 'hits', 'last'];

    public function index(Request $request, Response $response, array $args = [], array $form = [], ?string $error = null): Response
    {
        $query  = $request->getQueryParams();
        $list   = self::listFilter($query);
        $loaded = $this->store->load();
        $hits   = $this->hits($loaded['rules']);

        $build = function (array $list) use ($loaded, $hits): array {
            $rows = [];
            foreach ($loaded['rules'] as $i => $rule) {
                if (self::listed($rule, $list)) {
                    $rows[] = [
                        'rule'     => $rule,
                        'warnings' => [],
                        'hits'     => $hits[$rule['id']] ?? null,
                        'counted'  => $rule['count'] ?? $this->countAll,
                        'editable' => $this->mayEdit($rule),
                        'pos'      => $i,
                    ];
                }
            }
            return self::sortRows($rows, $list['sort']);
        };
        $rows = $build($list);

        // Back from saving a rule: open the page that shows it (no filter if it hides it).
        $savedId = (string) ($query['saved'] ?? '');
        $at      = null;
        if ($savedId !== '' && $savedId !== '1') {
            $at = array_search($savedId, array_map(fn ($r) => $r['rule']['id'], $rows), true);
            if ($at === false && ($list['q'] !== '' || $list['kind'] !== '')) {
                $list = ['q' => '', 'kind' => ''] + $list;
                $rows = $build($list);
                $at   = array_search($savedId, array_map(fn ($r) => $r['rule']['id'], $rows), true);
            }
            $at = $at === false ? null : $at;
        }

        $total = count($loaded['rules']);
        $found = count($rows);
        $pages = max(1, (int) ceil($found / self::RULES_PER_PAGE));
        $page  = $at !== null ? intdiv($at, self::RULES_PER_PAGE) + 1 : (int) ($query['p'] ?? 1);
        $page  = max(1, min($pages, $page));
        $rows  = array_slice($rows, ($page - 1) * self::RULES_PER_PAGE, self::RULES_PER_PAGE);
        foreach ($rows as &$row) {
            $row['warnings'] = $this->warnings($row['rule']);   // page lookups: shown rows only
        }
        unset($row);
        $listQuery = self::listQuery($list + ['p' => $page > 1 ? (string) $page : '']);

        $editing = isset($query['edit']) ? $this->store->find((string) $query['edit']) : null;
        $prefill = isset($query['from']) || isset($query['to']);
        if ($form === [] && ($editing === null || !$this->mayEdit($editing))) {
            $editing = null;
            [$lang, $from] = $this->splitLang((string) ($query['from'] ?? ''));
            $form = ['from' => $from, 'to' => (string) ($query['to'] ?? ''), 'status' => 301, 'lang' => $lang !== '' ? $lang : null];
        }
        $form = $form ?: $editing;
        $form['back'] ??= isset($query['back']) ? self::logQuery((string) $query['back']) : null;

        $test = null;
        if (isset($query['test']) && trim((string) $query['test']) !== '') {
            [$path, $q] = array_pad(explode('?', trim((string) $query['test']), 2), 2, '');
            [$lang, $path] = $this->splitLang($path);
            $hit = $this->store->matcher()->test($path, $q, $lang);
            $page404 = $hit === null ? $this->pageAt(Rules::normalizePath($path), $lang) : null;
            $test = ['input' => (string) $query['test'], 'hit' => $hit, 'page' => $page404 !== null && $page404->isLive()];
        }

        return $this->twig->render($response->withStatus($error !== null ? 422 : 200), '@redirects/list.twig', [
            'rows'      => $rows,
            'total'     => $total,
            'found'     => $found,
            'page'      => $page,
            'pages'     => $pages,
            'list'      => $list,
            'listQuery' => $listQuery,
            'kinds'     => self::KINDS,
            'showForm'  => $error !== null || $editing !== null || $prefill || isset($query['new']),
            'counting'  => $this->countAll || in_array(true, array_column($loaded['rules'], 'count'), true),
            'countAll'  => $this->countAll,
            'invalid'   => $loaded['invalid'],
            'broken'    => $loaded['broken'],
            'form'      => $form,
            'error'     => $error,
            'test'      => $test,
            'isAdmin'   => $this->isAdmin(),
            'saved'     => isset($query['saved']),
            'savedId'   => $at !== null ? $savedId : null,
            'file'      => $this->store->file(),
            'languages' => $this->languages?->all() ?? [],
            'activeNav' => 'plugin-redirects',
        ]);
    }

    /** @return array{q: string, kind: string, sort: string} */
    private static function listFilter(array $query): array
    {
        $kind = (string) ($query['kind'] ?? '');
        $sort = (string) ($query['sort'] ?? '');
        return [
            'q'    => trim((string) ($query['q'] ?? '')),
            'kind' => in_array($kind, self::KINDS, true) ? $kind : '',
            'sort' => in_array($sort, self::RULE_SORTS, true) ? $sort : '',
        ];
    }

    /** The rule list's query string (q, kind, sort, p), reduced to known values. */
    private static function listQuery(array $values): string
    {
        $page = (int) ($values['p'] ?? 0);
        $out  = self::listFilter($values) + ['p' => $page > 1 ? (string) $page : ''];
        return http_build_query(array_filter($out, fn ($v) => $v !== ''));
    }

    /** A posted `list` (the list the form was opened from) as a query string. */
    private static function postedList(mixed $list): string
    {
        parse_str(ltrim((string) $list, '?'), $query);
        return self::listQuery($query);
    }

    private static function listed(array $rule, array $list): bool
    {
        $ok = match ($list['kind']) {
            'manual'  => $rule['auto'] === null,
            'auto'    => $rule['auto'] !== null,
            'pattern' => $rule['type'] !== 'exact',
            'force'   => $rule['force'],
            'gone'    => $rule['status'] === 410,
            default   => true,
        };
        if (!$ok || $list['q'] === '') {
            return $ok;
        }
        $hay = mb_strtolower(implode("\n", [$rule['from'], $rule['to'] ?? '', $rule['note'] ?? '', $rule['lang'] ?? '', (string) $rule['status']]));
        return str_contains($hay, mb_strtolower($list['q']));
    }

    /** File order by default; `from` A–Z, `hits` / `last` (last hit) most first, uncounted last. */
    private static function sortRows(array $rows, string $sort): array
    {
        if ($sort === '') {
            return $rows;
        }
        usort($rows, function (array $a, array $b) use ($sort): int {
            $cmp = match ($sort) {
                'from'  => strnatcasecmp($a['rule']['from'], $b['rule']['from']),
                'hits'  => ($b['hits']['hits'] ?? -1) <=> ($a['hits']['hits'] ?? -1),
                'last'  => strcmp((string) ($b['hits']['last_hit'] ?? ''), (string) ($a['hits']['last_hit'] ?? '')),
            };
            return $cmp ?: $a['pos'] <=> $b['pos'];
        });
        return $rows;
    }

    public function save(Request $request, Response $response): Response
    {
        $data      = (array) $request->getParsedBody();
        $replaceId = trim((string) ($data['id'] ?? '')) ?: null;
        $raw = [
            'from'     => (string) ($data['from'] ?? ''),
            'to'       => (string) ($data['to'] ?? ''),
            'type'     => (string) ($data['type'] ?? ''),
            'status'   => (int) ($data['status'] ?? 301),
            'force'    => !empty($data['force']),
            'caseless' => !empty($data['caseless']),
            // Checkbox (with a hidden 0): stored only where it differs from `countAll`.
            'count'    => $this->countChoice($data['count'] ?? null),
            'query'    => ($data['query'] ?? '') === 'drop' ? 'drop' : 'keep',
            'note'     => (string) ($data['note'] ?? ''),
            'lang'     => trim((string) ($data['lang'] ?? '')),
        ];
        // A logged `/en/x` miss: the rule is English, from `/x`.
        [$fromLang, $raw['from']] = $this->splitLang($raw['from']);
        if ($fromLang !== '' && $raw['lang'] === '') {
            $raw['lang'] = $fromLang;
        }
        if ($replaceId !== null && ($existing = $this->store->find($replaceId)) !== null) {
            $raw['auto'] = $existing['auto'];
        }

        try {
            $rule = Rules::normalize($raw);
            $old  = $replaceId !== null ? $this->store->find($replaceId) : null;
            if (!$this->mayEdit($rule) || ($old !== null && !$this->mayEdit($old))) {
                throw new \InvalidArgumentException('Only an admin or a chief editor can manage pattern, regex or force rules.');
            }
            $rule = $this->store->save($raw, $replaceId);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            if ($this->wantsJson($request)) {
                return $this->json($response, ['ok' => false, 'error' => $e->getMessage()], 422);
            }
            $back = isset($data['back']) ? self::logQuery((string) $data['back']) : null;
            return $this->index($request->withQueryParams(self::posted($data)), $response, [], ['id' => $replaceId, 'back' => $back] + $raw, $e->getMessage());
        }

        if ($this->wantsJson($request)) {
            return $this->json($response, ['ok' => true, 'rule' => $rule]);
        }
        if (isset($data['back'])) {
            return $this->redirect($response, self::logUrl(self::logQuery((string) $data['back'])));
        }
        return $this->redirect($response, self::rulesUrl(self::postedList($data['list'] ?? ''), $rule['id']));
    }

    /** The list's filter / page from a posted `list` field, as query params. */
    private static function posted(array $data): array
    {
        parse_str(self::postedList($data['list'] ?? ''), $query);
        return $query;
    }

    private static function rulesUrl(string $listQuery, ?string $ruleId = null): string
    {
        return '/redirects?saved=' . rawurlencode($ruleId ?? '1') . ($listQuery !== '' ? '&' . $listQuery : '')
            . ($ruleId !== null ? '#rule-' . $ruleId : '');
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $rule = $this->store->find((string) ($args['id'] ?? ''));
        if ($rule === null || !$this->mayEdit($rule)) {
            return $this->wantsJson($request)
                ? $this->json($response, ['ok' => false, 'error' => $rule === null ? 'Not found.' : 'Forbidden.'], $rule === null ? 404 : 403)
                : $response->withStatus($rule === null ? 404 : 403);
        }
        try {
            $this->store->remove($rule['id']);
        } catch (\RuntimeException $e) {
            return $this->json($response, ['ok' => false, 'error' => $e->getMessage()], 422);
        }
        return $this->wantsJson($request)
            ? $this->json($response, ['ok' => true])
            : $this->redirect($response, self::rulesUrl(self::postedList(((array) $request->getParsedBody())['list'] ?? '')));
    }

    public const LOG_PER_PAGE = 100;
    public const SPARK_DAYS   = 30;
    public const RANGES       = [7, 30, 90, 365];

    /**
     * 404 log: drops the misses a rule or a live page now answers, then lists
     * a filtered, sorted page with a suggested target per path.
     */
    public function log(Request $request, Response $response): Response
    {
        $query  = $request->getQueryParams();
        $filter = self::logFilter($query);
        $kind   = self::kindOf($filter);
        $page   = max(1, (int) ($query['page'] ?? 1));
        $log    = ($this->log)();

        // Live public paths per language ('' = default / not multilingual).
        $live = ['' => array_map(fn ($p) => $p->urlPath, $this->pages->in('')->all(false))];
        foreach ($this->languages?->codes() ?? [] as $code) {
            if (!$this->languages->isDefault($code)) {
                $live[$code] = array_map(fn ($p) => $p->publicPath, $this->pages->in($code)->all(false));
            }
        }
        $isLive  = array_map('array_flip', $live);
        $matcher = $this->store->matcher();
        $resolved = 0;
        try {
            $log->sortSelfReferrers();
            $resolved = $log->forgetResolved(function (string $logged) use ($isLive, $matcher): bool {
                [$lang, $path] = $this->splitLang($logged);
                return isset($isLive[$lang][$path]) || $matcher->test($path, '', $lang) !== null;
            });
        } catch (SqliteOnHold) {
            // The file waits for its repair: tidied up on a later view, it can still be read.
        }

        $result     = $log->search(['kind' => $kind] + $filter, self::LOG_PER_PAGE, ($page - 1) * self::LOG_PER_PAGE);
        $paths      = array_column($result['entries'], 'path');
        $series     = $log->series($paths, self::SPARK_DAYS, $kind);
        $referrers  = $log->referrers($paths);
        $suggesters = [];
        $weekAgo    = date('c', time() - 7 * 86400);
        foreach ($result['entries'] as &$entry) {
            [$lang, $path] = $this->splitLang($entry['path']);
            $entry['lang']   = $lang;
            $entry['prefix'] = $lang !== '' ? $this->languages->prefix($lang) : '';
            $entry['suggest'] = $filter['ignored'] ? null
                : ($suggesters[$lang] ??= new Suggester($live[$lang] ?? []))->suggest($path);
            $days  = $series[$entry['path']] ?? [];
            $last7 = array_sum(array_slice($days, -7));
            $prev7 = array_sum(array_slice($days, -14, 7));
            $entry['last7'] = $last7;
            $entry['spark'] = Charts::spark($days, $this->t('redirects_log_spark', ['{n}' => $this->format->number($last7)]));
            $entry['new']    = $entry['first_seen'] >= $weekAgo;
            $entry['rising'] = !$entry['new'] && $last7 >= 3 && $last7 >= 2 * max(1, $prev7);
            $entry['refs']   = array_map(fn (array $r) => $r + ['source' => $r['internal'] ? $this->sourcePage($r['referrer']) : null],
                $referrers[$entry['path']] ?? []);
        }
        unset($entry);

        $range = in_array((int) ($query['range'] ?? 0), self::RANGES, true) ? (int) $query['range'] : 30;
        $range = min($range, $log->keptDays());
        $trend = $log->trend($range);

        return $this->twig->render($response, '@redirects/log.twig', [
            'entries'     => $result['entries'],
            'total'       => $result['total'],
            'page'        => $page,
            'pages'       => max(1, (int) ceil($result['total'] / self::LOG_PER_PAGE)),
            'filter'      => $filter,
            // Whose misses are listed; the ignored view shows everybody's.
            'kind'        => $kind,
            'kinds'       => MissKind::FILTERS,
            'kindCounts'  => $filter['ignored'] ? [] : $log->kindCounts($filter),
            'params'      => array_filter($filter, fn ($v) => $v !== '' && $v !== false),
            'resolved'    => $resolved,
            'showIgnored' => $filter['ignored'],
            // The ignored view also lists the globs that are never logged.
            'ignoreGlobs' => $filter['ignored'] ? $log->patterns() : [],
            'ignoreDefault' => $log->patterns() === Plugin::IGNORE404,
            'isAdmin'     => $this->isAdmin(),
            'trend'       => Charts::trend($trend, [
                'open'   => $this->t('redirects_log_trend_open'),
                'closed' => $this->t('redirects_log_trend_closed'),
                'new'    => $this->t('redirects_log_trend_new'),
                'engines' => $this->t('redirects_log_trend_engines'),
                'bots'   => $this->t('redirects_log_trend_bots'),
                'aria'   => $this->t('redirects_log_trend_title'),
                'day'    => $this->t('chart_day'),
            ], format: $this->format),
            'trendTotals' => [
                'open'   => array_sum(array_column($trend, 'open')),
                'closed' => array_sum(array_column($trend, 'closed')),
                'new'    => array_sum(array_column($trend, 'new')),
                'engines' => array_sum(array_column($trend, 'engines')),
                'bots'   => array_sum(array_column($trend, 'bots')),
            ],
            'range'       => $range,
            'ranges'      => array_values(array_filter(self::RANGES, fn ($d) => $d <= $log->keptDays())),
            'internal'    => $filter['ignored'] ? 0 : $log->internalCount($kind),
            'clusters'    => $filter['ignored'] ? [] : $this->clusters($log, $live, $kind),
            'onHold'      => isset($query['onhold']),
            'bulk'        => isset($query['created']) ? ['created' => (int) $query['created'], 'failed' => (int) ($query['failed'] ?? 0)] : null,
            'activeNav'   => 'plugin-redirects',
        ]);
    }

    /** CSV of the filtered log (all pages), with 7-day hits, top referrers and the hits of each kind. */
    public function export(Request $request, Response $response): Response
    {
        $filter = self::logFilter($request->getQueryParams());
        $kind   = self::kindOf($filter);
        $log    = ($this->log)();
        try {
            $log->sortSelfReferrers();
        } catch (SqliteOnHold) {
            // As in the log view.
        }
        $result = $log->search(['kind' => $kind] + $filter, 100000);
        $paths  = array_column($result['entries'], 'path');
        $byPath = array_column($result['entries'], null, 'path');
        $rows   = function () use ($log, $paths, $byPath, $kind): iterable {
            yield ['path', 'hits', 'hits_7d', 'first_seen', 'last_seen', 'linked_from_site', 'referrers', 'people', 'engines', 'bots'];
            foreach (array_chunk($paths, 500) as $chunk) {
                $series = $log->series($chunk, 7, $kind);
                $refs   = $log->referrers($chunk);
                foreach ($chunk as $path) {
                    $e = $byPath[$path];
                    $r = $refs[$path] ?? [];
                    yield [
                        $path, $e['hits'], array_sum($series[$path] ?? []), $e['first_seen'], $e['last_seen'],
                        in_array(true, array_column($r, 'internal'), true) ? 1 : 0,
                        implode(' ', array_column($r, 'referrer') ?: array_filter([(string) $e['referrer']])),
                        $e['people'], $e['engines'], $e['bots'],
                    ];
                }
            }
        };
        return Csv::response($response, '404-' . $kind . '-' . date('Y-m-d') . '.csv', $rows());
    }

    /**
     * One exact 301 rule per checked path (`paths[]`) to `to`. Editors may:
     * exact rules only. Back to the log with `created` / `failed` counts.
     */
    public function bulkRedirect(Request $request, Response $response): Response
    {
        $data  = (array) $request->getParsedBody();
        $to    = trim((string) ($data['to'] ?? ''));
        $paths = array_values(array_filter(array_map('strval', array_filter((array) ($data['paths'] ?? []), 'is_scalar')), fn ($p) => $p !== ''));
        $created = $failed = 0;
        if ($to !== '') {
            foreach ($paths as $path) {
                [$lang, $from] = $this->splitLang($path);
                try {
                    $raw = ['from' => $from, 'to' => $to, 'status' => 301, 'lang' => $lang !== '' ? $lang : ''];
                    if (Rules::normalize($raw)['type'] !== 'exact') {
                        throw new \InvalidArgumentException('not an exact path');
                    }
                    $this->store->save($raw);
                    $created++;
                } catch (\InvalidArgumentException | \RuntimeException) {
                    $failed++;
                }
            }
        } else {
            $failed = count($paths);
        }
        $query = self::logQuery((string) ($data['back'] ?? ''));
        $query .= ($query !== '' ? '&' : '') . http_build_query(['created' => $created, 'failed' => $failed]);
        return $this->redirect($response, self::logUrl($query));
    }

    /** Ignore (or with `undo` show again) one `path` or the checked `paths[]`. */
    public function ignore(Request $request, Response $response): Response
    {
        $data  = (array) $request->getParsedBody();
        $paths = array_map('strval', array_filter((array) ($data['paths'] ?? [$data['path'] ?? '']), 'is_scalar'));
        $query = self::logQuery((string) ($data['back'] ?? ''));
        try {
            ($this->log)()->ignore(array_values(array_filter($paths, fn ($p) => $p !== '')), empty($data['undo']));
        } catch (SqliteOnHold) {
            $query .= ($query !== '' ? '&' : '') . 'onhold=1';
        }
        return $this->redirect($response, self::logUrl($query));
    }

    public function clear(Request $request, Response $response): Response
    {
        if (!$this->isAdmin()) {
            return $response->withStatus(403);
        }
        try {
            ($this->log)()->clear();
        } catch (SqliteOnHold) {
            return $this->redirect($response, self::logUrl('onhold=1'));
        }
        return $this->redirect($response, '/redirects/404');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * For the page delete dialog (`?path=` folder path): whether to ask (the
     * page is live in some language — drafts never had a public URL), the
     * parent the subtree would redirect to and how many rules point into the
     * page (neutral + every language's `lang` rules) — the ones a delete
     * retargets.
     */
    public function deleteInfo(Request $request, Response $response): Response
    {
        $path = Rules::normalizePath((string) ($request->getQueryParams()['path'] ?? ''));
        $page = $path !== '/' ? $this->pages->find($path) : null;
        if ($page === null) {
            return $this->json($response, ['ask' => false, 'live' => false, 'incoming' => 0, 'parent' => null])
                ->withHeader('Cache-Control', 'private, no-store');
        }
        $live     = $page->isLive();
        $incoming = count($this->store->pointingInto($path));
        foreach ($this->languages?->codes() ?? [] as $code) {
            if ($this->languages->isDefault($code)) {
                continue;
            }
            $own   = $this->pages->in($code)->find($path);
            $live  = $live || ($own !== null && $own->isLive());
            $shown = $own ?? $this->pages->in($code, true)->find($path);
            if ($shown !== null) {
                $incoming += count($this->store->pointingInto($shown->publicPath, $code));
            }
        }
        return $this->json($response, [
            'ask'      => $live,
            'live'     => $live,
            'incoming' => $incoming,
            'parent'   => Rules::normalizePath(dirname($path)),
        ])->withHeader('Cache-Control', 'private, no-store');
    }

    private function t(string $key, array $params = []): string
    {
        return $this->translate !== null ? ($this->translate)($key, $params) : strtr($key, $params);
    }

    /**
     * The page an internal referrer points at, for "fix the link there":
     * `['title', 'edit']` or null when no page answers that URL.
     *
     * @return ?array{title: string, edit: string}
     */
    private function sourcePage(string $referrer): ?array
    {
        $path = parse_url($referrer, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }
        $path = rtrim(rawurldecode($path), '/') ?: '/';
        [$lang, $inner] = $this->splitLang($path);
        $page = $this->pageAt(strtolower($inner), $lang) ?? $this->pageAt($inner, $lang);
        if ($page === null) {
            return null;
        }
        $edit = $this->adminPath . '/pages/' . ($page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/')) . '/edit'
            . ($lang !== '' ? '?lang=' . rawurlencode($lang) : '');
        return ['title' => $page->title, 'edit' => $edit];
    }

    /**
     * Log clusters with a suggested target for the folder; a bare language
     * prefix (`/en`) is not a folder.
     *
     * @param array<string, list<string>> $live
     */
    private function clusters(Log $log, array $live, string $kind): array
    {
        $out = [];
        foreach ($log->clusters(kind: $kind) as $c) {
            [$lang, $folder] = $this->splitLang($c['prefix']);
            if ($lang !== '' && $folder === '/') {
                continue;
            }
            $c['lang']    = $lang;
            $c['from']    = $c['prefix'] . '/{path*}';
            $c['suggest'] = (new Suggester($live[$lang] ?? []))->suggest($folder);
            $out[] = $c;
        }
        return $out;
    }

    /**
     * `kind` = '' for people, the default view, and in the ignored view, which shows every kind.
     *
     * @return array{q: string, ref: string, min: string, days: string, sort: string, dir: string, kind: string, ignored: bool}
     */
    private static function logFilter(array $query): array
    {
        $sort    = (string) ($query['sort'] ?? '');
        $ignored = isset($query['ignored']) && $query['ignored'] !== '0';
        $kind    = MissKind::filter($query['kind'] ?? null);
        return [
            'q'       => trim((string) ($query['q'] ?? '')),
            'ref'     => trim((string) ($query['ref'] ?? '')),
            'min'     => (int) ($query['min'] ?? 0) > 1 ? (string) (int) $query['min'] : '',
            'days'    => (int) ($query['days'] ?? 0) > 0 ? (string) (int) $query['days'] : '',
            'sort'    => isset(Log::SORTS[$sort]) && $sort !== 'hits' ? $sort : '',
            'dir'     => in_array($query['dir'] ?? '', ['asc', 'desc'], true) ? (string) $query['dir'] : '',
            'kind'    => $ignored || $kind === MissKind::PEOPLE ? '' : $kind,
            'ignored' => $ignored,
        ];
    }

    /** The kind a logFilter() stands for. */
    private static function kindOf(array $filter): string
    {
        return $filter['ignored'] ? MissKind::ALL : MissKind::filter($filter['kind']);
    }

    /** A posted / linked log query string, reduced to the known filters. */
    private static function logQuery(string $back): string
    {
        parse_str(ltrim($back, '?'), $query);
        $filter = self::logFilter($query);
        $filter['ignored'] = $filter['ignored'] ? '1' : '';
        return http_build_query(array_filter($filter, fn ($v) => $v !== ''));
    }

    private static function logUrl(string $query): string
    {
        return '/redirects/404' . ($query !== '' ? '?' . $query : '');
    }

    /** @return list<string> translation keys */
    private function warnings(array $rule): array
    {
        $warnings = [];
        $lang = (string) ($rule['lang'] ?? '');
        if ($rule['type'] === 'exact' && !$rule['force']) {
            $page = $this->pageAt($rule['from'], $lang);
            if ($page !== null && $page->isLive() && ($lang === '' || $page->publicPath === $rule['from'])) {
                $warnings[] = 'redirects_warn_shadowed';
            }
        }
        $target = Rules::staticTarget($rule);
        if ($target !== null && !str_starts_with($target, '/media/')) {
            $page = $this->pageAt($target, $lang);
            if ($page === null || !$page->isLive()) {
                $warnings[] = 'redirects_warn_target';
            }
        }
        return $warnings;
    }

    /**
     * `/en/x` ⇒ ['en', '/x']; a path without a non-default prefix ⇒ ['', path].
     *
     * @return array{string, string}
     */
    private function splitLang(string $path): array
    {
        if ($this->languages === null || !$this->languages->enabled()) {
            return ['', $path];
        }
        [$lang, $inner] = $this->languages->split($path);
        return $inner !== $path ? [$lang, $inner] : ['', $path];
    }

    /** The page answering $path: a folder path, or with $lang a public path in that language. */
    private function pageAt(string $path, string $lang = ''): ?Page
    {
        if ($lang === '' || $this->languages === null || !$this->languages->has($lang)) {
            return $this->pages->in('')->find($path);
        }
        $pages  = $this->pages->in($lang);
        $folder = $pages->resolvePublicPath($path);
        return $folder !== null ? $pages->find($folder) : null;
    }

    /** The posted "Count hits" box: stored only when it differs from `countAll`. */
    private function countChoice(mixed $posted): ?bool
    {
        if ($posted === null) {
            return null;
        }
        $on = filter_var($posted, FILTER_VALIDATE_BOOLEAN);
        return $on === $this->countAll ? null : $on;
    }

    private function hits(array $rules): array
    {
        if (!$this->countAll && !in_array(true, array_column($rules, 'count'), true)) {
            return [];
        }
        try {
            return ($this->log)()->hits();
        } catch (\Throwable) {
            return [];
        }
    }

    private function mayEdit(array $rule): bool
    {
        return $this->isAdmin() || ($rule['type'] === 'exact' && !$rule['force']);
    }

    private function isAdmin(): bool
    {
        $user = ($this->user)();
        // Admins and chief editors manage every kind of rule (Support\Roles).
        return (bool) ($user['isChief'] ?? $user['isAdmin'] ?? false);
    }

    private function wantsJson(Request $request): bool
    {
        return str_contains($request->getHeaderLine('Accept'), 'application/json');
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }

    private function redirect(Response $response, string $path): Response
    {
        return $response->withStatus(303)->withHeader('Location', $this->adminPath . $path);
    }
}
