<?php

declare(strict_types=1);

namespace Station0\Plugin\Redirects;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Monolog\Logger;
use Slim\Views\Twig;
use Station0\Plugin\BasePlugin;
use Station0\Plugin\Plugins;
use Station0\Plugin\Registrar;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\Page;
use Station0\Support\AfterResponse;
use Station0\Support\LocalFormat;
use Station0\Support\Sqlite;

/**
 * Redirect manager — bundled plugin `redirects` (docs/redirects.md).
 *
 *   'plugins' => ['redirects' => ['auto' => true, 'log404' => true]],
 *
 * Rules live in site/content/_redirects.yaml, compiled to
 * writable/cache/redirects.php. They are consulted only on the 404/410 path
 * (plus `force` rules, whose middleware exists only while there are any).
 * The 404 log and the hit counters are in writable/redirects.sqlite (Log).
 */
final class Plugin extends BasePlugin
{
    public function name(): string
    {
        return 'redirects';
    }

    /** Default `ignore404`: scanner noise — probes for other software and leaked files. */
    public const IGNORE404 = ['/wp-*', '*.php', '/.well-known/*', '/favicon.ico', '/apple-touch-icon*',
        '/.env*', '/.git*', '/.aws*', '/.ds_store', '/cgi-bin/*', '/phpmyadmin*', '/xmlrpc*',
        '*.asp', '*.aspx', '*.jsp', '*.cgi', '*.sql', '*.bak', '*.old', '*.swp'];

    protected function defaults(): array
    {
        return [
            'auto'      => true,                                    // rule on slug change / move
            'askOnMove' => true,                                    // drag & drop move: ask the editor first
            'askOnDelete' => true,                                  // deleting a live page: ask what its URL does
            'onDelete'  => 'parent',                                // parent | gone | keep: the offered (or, not asking, applied) choice
            'log404'    => true,                                    // record misses
            'ignore404' => self::IGNORE404,                         // globs never logged
            'maxAge'    => 3600,                                    // Cache-Control of 301 / 308
            'logLimit'  => 5000,                                    // rows kept in the 404 log
            'logDays'   => 90,                                      // days of daily history (trend, sparklines)
            'countAll'  => true,                                    // count hits of every rule (else `count: true` rules)
        ];
    }

    protected function configure(array $config): array
    {
        if (!is_array($config['ignore404'])) {
            throw new \InvalidArgumentException('ignore404 must be a list of glob patterns');
        }
        $config['auto']      = (bool) $config['auto'];
        $config['askOnMove'] = (bool) $config['askOnMove'];
        $config['askOnDelete'] = (bool) $config['askOnDelete'];
        if (!in_array($config['onDelete'], Store::DELETE_CHOICES, true)) {
            throw new \InvalidArgumentException('onDelete must be one of ' . implode(', ', Store::DELETE_CHOICES));
        }
        $config['log404']    = (bool) $config['log404'];
        $config['ignore404'] = array_values(array_map('strval', $config['ignore404']));
        $config['maxAge']    = max(0, (int) $config['maxAge']);
        $config['logLimit']  = max(100, (int) $config['logLimit']);
        $config['logDays']   = max(7, min(730, (int) $config['logDays']));
        $config['countAll']  = (bool) $config['countAll'];
        return $config;
    }

    public function register(Registrar $r): void
    {
        $options = $this->config();

        // ── Services ──────────────────────────────────────────────────────
        $r->service(Store::class, fn (ContainerInterface $c) => new Store(
            $c->get('config')['paths']['content'] . '/_redirects.yaml',
            $c->get('config')['paths']['cache'] . '/redirects.php',
            // Only needed when rules are validated (writes, recompiles).
            fn (): array => Plugins::systemPaths($c),
            $c->get(Logger::class),
        ));
        $r->service(Log::class, fn (ContainerInterface $c) => new Log(
            dirname((string) $c->get('config')['paths']['cache']) . '/' . Log::FILE,
            $options['ignore404'],
            $options['logLimit'],
            $options['logDays'],
            legacy: $c->get('config')['paths']['db'] ?? null,
            sqlite: Sqlite::options($c->get('config')),
            logger: $c->get(Logger::class),
        ));
        $r->service(Redirector::class, fn (ContainerInterface $c) => new Redirector(
            $c->get(Store::class),
            fn () => $c->get(Log::class),
            fn () => $c->get(Twig::class),
            fn (callable $job) => $c->get(AfterResponse::class)->defer($job),
            $options['maxAge'],
            $options['log404'],
            $c->get(Logger::class),
            $options['countAll'],
        ));
        $r->service(ForceMiddleware::class, fn (ContainerInterface $c) => new ForceMiddleware($c->get(Redirector::class)));
        $r->service(AdminController::class, fn (ContainerInterface $c) => new AdminController(
            $c->get(Store::class),
            fn () => $c->get(Log::class)->patient(),
            $c->get(Twig::class),
            $c->get(ContentRepository::class),
            $c->get('admin.user'),
            $c->get('config')['adminPath'],
            $c->has(Languages::class) ? $c->get(Languages::class) : null,
            fn (string $key, array $params = []): string => strtr((string) ($c->get('lang')[$key] ?? $key), $params),
            $options['countAll'],
            $c->get(LocalFormat::class),
        ));

        // ── Public side ───────────────────────────────────────────────────
        $r->notFound(fn (ServerRequestInterface $request, ResponseInterface $response, string $path, int $status)
            => $r->get(Redirector::class)->notFound($request, $response, $path, $status));
        // Present only while some rule has `force: true` — then one isset()
        // (+ one preg_match for force patterns) per request.
        $r->middleware(ForceMiddleware::class, fn (): bool => $r->get(Store::class)->forceMatcher()->hasForce());

        // ── Auto rules ────────────────────────────────────────────────────
        if ($options['auto']) {
            $move = function (array $event, string $how) use ($r): void {
                if (!is_string($event['previous_path'] ?? null) || !is_string($event['path'] ?? null)) {
                    return;
                }
                $email = ($r->get('admin.user'))()['email'] ?? '';
                $r->get(Store::class)->recordMove($event['previous_path'], $event['path'], trim($how . ($email !== '' ? ' by ' . $email : '')));
            };
            $r->on('page.saved', fn (array $event) => $move($event, 'Renamed in admin'));
            // A translated slug changed: the old public path in that language follows.
            $r->on('page.saved', function (array $event) use ($r): void {
                if (!is_string($event['lang'] ?? null) || !is_string($event['previous_public_path'] ?? null)
                    || !is_string($event['public_path'] ?? null)) {
                    return;
                }
                $email = ($r->get('admin.user'))()['email'] ?? '';
                $r->get(Store::class)->recordMove($event['previous_public_path'], $event['public_path'],
                    trim('Slug (' . $event['lang'] . ') renamed in admin' . ($email !== '' ? ' by ' . $email : '')), $event['lang']);
            });
            // `redirect: false` = the editor declined it in the move dialog.
            $r->on('page.moved', function (array $event) use ($move): void {
                if (($event['redirect'] ?? true) !== false) {
                    $move($event, 'Moved in admin');
                }
            });
            // The Structure tree asks before a move when this is 'ask'.
            $r->twigGlobal('redirects_on_move', $options['askOnMove'] ? 'ask' : 'auto');
        }

        // ── Deleted pages ─────────────────────────────────────────────────
        // A live page's delete asks (askOnDelete) what its URL does; the
        // answer comes as `on_delete` in the event. None posted (scripts,
        // tree without JS) = `onDelete` when not asking, else keep.
        $r->on('page.deleted', function (array $event) use ($r, $options): void {
            if (!($event['live'] ?? false) || !is_string($event['path'] ?? null)) {
                return;
            }
            $choice = (string) ($event['on_delete'] ?? '');
            if (!in_array($choice, Store::DELETE_CHOICES, true)) {
                $choice = $options['askOnDelete'] ? 'keep' : $options['onDelete'];
            }
            if ($choice === 'keep') {
                return;
            }
            $email = ($r->get('admin.user'))()['email'] ?? '';
            $note  = 'Deleted in admin' . ($email !== '' ? ' by ' . $email : '');
            self::recordDelete($r, $event['path'], (array) ($event['public_paths'] ?? []), $choice, $note);
        });
        $r->twigGlobal('redirects_on_delete', [
            'ask'     => $options['askOnDelete'],
            'default' => $options['onDelete'],
        ]);

        // ── Admin ─────────────────────────────────────────────────────────
        // Settings → Plugins → redirects; a key set in site/config.php wins (read-only).
        $r->settings([
            'countAll'  => ['type' => 'boolean', 'label' => 'redirects_setting_count_all', 'help' => 'redirects_setting_count_all_help', 'default' => true],
            'askOnMove' => ['type' => 'boolean', 'label' => 'redirects_setting_ask_on_move', 'help' => 'redirects_setting_ask_on_move_help', 'default' => true],
            'askOnDelete' => ['type' => 'boolean', 'label' => 'redirects_setting_ask_on_delete', 'help' => 'redirects_setting_ask_on_delete_help', 'default' => true],
            'onDelete'  => ['type' => 'select', 'label' => 'redirects_setting_on_delete', 'help' => 'redirects_setting_on_delete_help', 'default' => 'parent',
                'options' => ['parent' => 'redirects_delete_parent', 'gone' => 'redirects_delete_gone', 'keep' => 'redirects_delete_keep']],
        ], 'admin', 'redirects_settings');
        $r->templates('redirects', __DIR__ . '/templates');
        $r->translations(['en' => require __DIR__ . '/lang/en.php', 'cs' => require __DIR__ . '/lang/cs.php']);
        $r->adminNav('redirects_nav', null, 'editor', '↪');
        $r->adminRoutes(function ($group) {
            $group->get('', [AdminController::class, 'index']);
            $group->post('/rules', [AdminController::class, 'save']);
            $group->post('/rules/{id}/delete', [AdminController::class, 'delete']);
            $group->get('/delete-info', [AdminController::class, 'deleteInfo']);
            $group->get('/404', [AdminController::class, 'log']);
            $group->get('/404/export', [AdminController::class, 'export']);
            $group->post('/404/ignore', [AdminController::class, 'ignore']);
            $group->post('/404/redirect', [AdminController::class, 'bulkRedirect']);
            $group->post('/404/clear', [AdminController::class, 'clear']);
        }, 'editor');

        $r->contentPanel('page', 'redirects', 'redirects_panel', '@redirects/panel.twig',
            function (?Page $page, array $user) use ($r): array {
                if ($page === null) {
                    return ['new' => true];
                }
                $matcher = $r->get(Store::class)->matcher();
                return [
                    'new'      => false,
                    'path'     => $page->urlPath,
                    'incoming' => self::incoming($r, $page),
                    'blocking' => $matcher->blocking($page->urlPath),
                    'shadowed' => $matcher->shadowed($page->urlPath),
                    'isAdmin'  => (bool) ($user['isChief'] ?? $user['isAdmin'] ?? false),
                ];
            }, 'editor');
        $r->contentBadge('page', function (Page $page) use ($r): ?array {
            $matcher = $r->get(Store::class)->matcher();
            if ($matcher->blocking($page->urlPath) !== []) {
                return ['label' => '↪ ✕', 'title' => 'A force redirect makes this page unreachable', 'tone' => 'danger'];
            }
            $n = count(self::incoming($r, $page));
            return $n > 0 ? ['label' => '↪ ' . $n, 'title' => $n . ' redirect(s) lead here'] : null;
        }, 'editor');

        // 404 trend on the dashboard (only while misses are logged): people's, the others as a note.
        if ($options['log404']) {
            $r->dashboardWidget('404-trend', 'redirects_widget_title', '@redirects/widget.twig',
                function () use ($r): array {
                    $log = $r->get(Log::class);
                    try {
                        $log->sortSelfReferrers();
                    } catch (\Throwable) {
                        // Busy or not writable: next time. The numbers can still be read.
                    }
                    $trend = $log->trend(14);
                    $daily = array_map(fn (array $d) => $d['open'] + $d['closed'], $trend);
                    return [
                        'total' => array_sum($daily),
                        'open'  => array_sum(array_column($trend, 'open')),
                        'new'   => array_sum(array_column($trend, 'new')),
                        'engines' => array_sum(array_column($trend, 'engines')),
                        'bots'  => array_sum(array_column($trend, 'bots')),
                        'days'  => count($trend),
                        'spark' => Charts::spark($daily, '', 280, 44),
                    ];
                }, 'editor', lazy: true);
        }

        // ── Console ───────────────────────────────────────────────────────
        Console::register($r);
    }

    /**
     * Rules leading to a page: neutral ones (folder path) and, on a
     * multilingual site, the `lang` rules of every language the page is
     * translated into (its public path there). Entries carry `lang`.
     *
     * @return list<array{rule: array, via: ?string, lang: ?string}>
     */
    public static function incoming(Registrar $r, Page $page): array
    {
        $matcher = $r->get(Store::class)->matcher();
        $out     = array_map(fn (array $e) => $e + ['lang' => null], $matcher->incoming($page->urlPath));
        $languages = $r->get(Languages::class);
        foreach ($page->translations as $code) {
            if ($languages->isDefault($code)) {
                continue;
            }
            $translated = $r->get(ContentRepository::class)->in($code)->find($page->urlPath);
            if ($translated === null || !$translated->translated) {
                continue;
            }
            foreach ($matcher->incoming($translated->publicPath, $code) as $e) {
                $out[] = $e + ['lang' => $code];
            }
        }
        return $out;
    }

    /**
     * Rules for a deleted page: the neutral one on its folder path, then per
     * language the `lang` rules — a rule of its own only where the public
     * path differs from the folder path (translated slugs), retargeting in
     * every language. The parent in a language = the nearest ancestor that
     * exists there (its public path), else the homepage.
     *
     * @param array<string, string> $publicPaths code ⇒ public path (page.deleted)
     */
    public static function recordDelete(Registrar $r, string $path, array $publicPaths, string $choice, string $note): void
    {
        $store  = $r->get(Store::class);
        $parent = Rules::normalizePath(dirname(Rules::normalizePath($path)));
        $store->recordDelete($path, $parent, $choice, $note);
        foreach ($publicPaths as $code => $public) {
            if (!is_string($code) || !is_string($public) || $public === '') {
                continue;
            }
            $repo  = $r->get(ContentRepository::class)->in($code);
            $at    = $parent;
            $found = null;
            while ($found === null && $at !== '/') {
                $found = $repo->find($at);
                $at    = $found === null ? Rules::normalizePath(dirname($at)) : $at;
            }
            $target = $found?->publicPath ?? '/';
            $store->recordDelete($public, $target, $choice, $note, $code, Rules::normalizePath($public) !== Rules::normalizePath($path));
        }
    }
}
