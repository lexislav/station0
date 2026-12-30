<?php

declare(strict_types=1);

namespace Station0;

use DI\Container;
use Delight\Auth\Auth;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\FrontMatter\FrontMatterExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Environment\Environment;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use PDO;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use Twig\Loader\FilesystemLoader;
use Station0\Controller\Admin\AuthController;
use Station0\Controller\Admin\CollectionController;
use Station0\Controller\Admin\DashboardController;
use Station0\Controller\Admin\PageController as AdminPageController;
use Station0\Controller\Admin\SettingsController;
use Station0\Controller\Admin\PluginSettingsController;
use Station0\Controller\Admin\SetupController;
use Station0\Controller\Admin\TaskController;
use Station0\Controller\Admin\UploadController;
use Station0\Controller\Admin\UserController;
use Station0\Controller\AssetController;
use Station0\Controller\MemberAuthController;
use Station0\Controller\PageController;
use Station0\Middleware\AccessMiddleware;
use Station0\Middleware\AuthMiddleware;
use Station0\Middleware\RoleMiddleware;
use Station0\Middleware\VisitorMiddleware;
use Station0\Plugin\Migrations;
use Station0\Plugin\Plugins;
use Station0\Plugin\FieldDefaults;
use Station0\Plugin\PluginFields;
use Station0\Plugin\PluginSettings;
use Station0\Plugin\TwigExtension as PluginTwigExtension;
use Station0\Service\AccessPolicy;
use Station0\Service\ActionContext;
use Station0\Service\ActionRegistry;
use Station0\Service\ActionState;
use Station0\Service\BlockRegistry;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentIndex;
use Station0\Service\ContentRepository;
use Station0\Service\FieldOptions;
use Station0\Service\FileCache;
use Station0\Service\Languages;
use Station0\Service\SiteStrings;
use Station0\Service\EmailChanges;
use Station0\Service\LoginLinks;
use Station0\Service\MediaService;
use Station0\Service\Members;
use Station0\Service\PassStore;
use Station0\Service\RateLimiter;
use Station0\Service\NavGroups;
use Station0\Service\MailerService;
use Station0\Service\PageFields;
use Station0\Service\PageRenderer;
use Station0\Service\TaskHooks;
use Station0\Service\TaskLauncher;
use Station0\Service\TaskRegistry;
use Station0\Service\TemplateBlocks;
use Station0\Service\ThumbService;
use Station0\Service\UserPrefs;
use Station0\Service\Impersonation;
use Station0\Service\UserRepository;
use Station0\Service\VisibilityHorizon;
use Station0\Service\Visitor;
use Station0\Support\Events;
use Station0\Support\ClientIp;
use Station0\Support\LocalFormat;
use Station0\Support\Session;
use Station0\Service\PageCache;

final class Bootstrap
{
    public static function createApp(): App
    {
        $station0Root = dirname(__DIR__);
        $projectRoot  = self::findProjectRoot($station0Root);
        $siteRoot     = rtrim(getenv('SITE_PATH') ?: ($projectRoot . '/site'), '/');
        $configFactory = require $siteRoot . '/config.php';
        $config = $configFactory($station0Root, $siteRoot, $projectRoot);
        $roles = require $station0Root . '/config/roles.php';
        self::applyTimezone($config);
        $config = self::preparePaths($config);

        $logger    = self::logger($config);
        $container = self::container($config, $roles, $station0Root, self::plugins($config, $logger), $logger);
        // Session name, cookie parameters, no cache limiter — not started:
        // that happens on use (Session, SessionMiddleware).
        $container->get(Session::class)->configure();
        return self::app($container);
    }

    /**
     * The Slim app around a container from container(): middleware stack and
     * routes. Split from createApp() so tests can swap services first.
     */
    public static function app(Container $container): App
    {
        $config = $container->get('config');

        AppFactory::setContainer($container);
        $app = AppFactory::create();

        $app->addRoutingMiddleware();
        $app->add(TwigMiddleware::createFromContainer($app, Twig::class));
        // The request for plugin head contributors (head_tags()) and the search
        // log, as the plugin middleware passes it on.
        if ($container->get(Plugins::class)->all('head') !== [] || !empty($config['search']['log'])) {
            $current = $container->get(\Station0\Support\CurrentRequest::class);
            $app->add(function ($request, $handler) use ($current) {
                $current->set($request);
                return $handler->handle($request);
            });
        }
        self::addPluginMiddleware($app);
        $app->add(new \Station0\Middleware\CsrfTwigGlobalMiddleware(
            $container->get(Guard::class),
            $container->get(Twig::class),
        ));
        // Inside the visitor and the CSRF token, outside everything that renders.
        $app->add(\Station0\Middleware\ImpersonationBarMiddleware::class);
        $app->add(VisitorMiddleware::class);
        $app->add($container->get(Guard::class));

        // `/en/about` → `/about` + current language (translated slugs → folder
        // path); first, so everything inside sees unprefixed folder paths.
        $app->add(new \Station0\Middleware\LanguageMiddleware(
            $container->get(Languages::class),
            $config['adminPath'],
            $container->get(Twig::class),
            $container->get(ContentRepository::class),
            (bool) ($config['languageDetect'] ?? false),
        ));

        // Session only where needed (cookie, admin, sign-in routes); private,
        // no-store for responses that used it.
        $app->add(new \Station0\Middleware\SessionMiddleware(
            $container->get(Session::class),
            array_values(array_filter([$config['adminPath'], $container->get(AccessPolicy::class)->loginPath()])),
        ));

        $app->addErrorMiddleware($config['debug'], true, true, $container->get(Logger::class));
        // Outermost, so admin error pages get the headers too.
        $app->add(new \Station0\Middleware\SecurityHeadersMiddleware(
            $config['adminPath'],
            $container->get(\Station0\Support\CspNonce::class),
        ));
        // Outermost of all: the client address (and https) behind a trusted
        // proxy, for everything inside (config `proxy`, ClientIp).
        $clientIp = $container->get(ClientIp::class);
        if ($clientIp->configured()) {
            $app->add(fn ($request, $handler) => $handler->handle($clientIp->apply($request)));
        }

        self::registerRoutes($app);

        return $app;
    }

    /**
     * The admin sign-in of this request. Resync interval 0: the account is
     * read on every request with a session, so a suspended, demoted or
     * deleted one is out at once (Delight's default would let it work for 5
     * more minutes); so is an admin signed in as someone else.
     */
    public static function auth(PDO $pdo, ?string $ip): Auth
    {
        $auth = new Auth($pdo, $ip, null, null, 0);
        Impersonation::guard($auth, $pdo);
        return $auth;
    }

    /** The app log (writable/logs/app.log). Shared with bin/console. */
    public static function logger(array $config): Logger
    {
        $logger = new Logger('station0');
        $logger->pushHandler(new StreamHandler($config['paths']['logs'] . '/app.log', Logger::DEBUG));
        return $logger;
    }

    /**
     * Enabled plugins (`plugins` config, see Plugins). Unlisted plugins are
     * never loaded; with none listed this is free. Shared with bin/console.
     */
    public static function plugins(array $config, ?LoggerInterface $logger = null): Plugins
    {
        $list = (array) ($config['plugins'] ?? []);
        if ($list === []) {
            return Plugins::none();
        }
        // Settings saved in the admin (Registrar::settings()).
        $settingsDir = isset($config['paths']['content']) ? $config['paths']['content'] . '/_plugins' : null;
        return Plugins::load($list, $config['adminPath'] ?? '/admin', $logger, Plugins::BUNDLED_NAMESPACE, $settingsDir);
    }

    /**
     * The DI container with every core service and the plugins' services.
     * Lazy: nothing is built until asked for. bin/console takes its services
     * (repositories, tasks, the database) from here too, so a command or a
     * background task sees the same site as a request.
     */
    public static function container(
        array $config,
        array $roles,
        string $station0Root,
        ?Plugins $plugins = null,
        ?LoggerInterface $logger = null,
    ): Container {
        $plugins ??= Plugins::none();
        $container = new Container();

        $container->set('config', $config);
        $container->set('roles', $roles);
        $container->set('station0Root', $station0Root);
        $container->set(Plugins::class, $plugins);
        $container->set(\Station0\Support\CurrentRequest::class, fn () => new \Station0\Support\CurrentRequest());
        // The admin CSP nonce of this request (SecurityHeadersMiddleware, csp_nonce()).
        $container->set(\Station0\Support\CspNonce::class, fn () => new \Station0\Support\CspNonce());

        // Admin UI translations — set 'admin_locale' in site/config.php ('en' default).
        // Missing keys always fall back to the English base. Shared by Twig (as the
        // `t` global) and by controllers that emit user-facing messages.
        // Plugin strings sit under the core ones (core keys win).
        $container->set('lang', function () use ($config, $station0Root, $plugins) {
            $locale   = preg_replace('/[^a-z]/', '', strtolower($config['admin_locale'] ?? 'en'));
            $langFile = $station0Root . '/admin/lang/' . $locale . '.php';
            $base     = require $station0Root . '/admin/lang/en.php';
            $core     = is_file($langFile) && $langFile !== $station0Root . '/admin/lang/en.php'
                ? array_merge($base, require $langFile)
                : $base;
            return $plugins->isEmpty() ? $core : array_merge($plugins->translations($locale), $core);
        });

        // Dates, numbers and sizes in the admin's language (|admin_date …).
        $container->set(LocalFormat::class, fn ($c) => new LocalFormat($c->get('lang')));

        $container->set(Logger::class, $logger ?? self::logger($config));

        $container->set(PDO::class, function ($c) use ($config, $plugins) {
            $dbPath = $config['paths']['db'];
            // An empty file (left by an earlier failed run) still needs the schema.
            $fresh = !file_exists($dbPath) || filesize($dbPath) === 0;
            $pdo = new PDO('sqlite:' . $dbPath);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            // `sqlite.busyMs`: how long to wait for a lock (PDO's own default otherwise).
            $busy = \Station0\Support\Sqlite::options($config)['busyMs'];
            if ($busy !== null) {
                $pdo->setAttribute(PDO::ATTR_TIMEOUT, max(1, (int) ceil($busy / 1000)));
                $pdo->exec('PRAGMA busy_timeout = ' . $busy);
            }
            if ($fresh) {
                $schema = file_get_contents($config['paths']['projectRoot'] . '/vendor/delight-im/auth/Database/SQLite.sql');
                $pdo->exec($schema);
            }
            // Plugin schema changes, once each (see Registrar::migration()).
            $migrations = $plugins->migrations();
            if ($migrations !== []) {
                Migrations::apply($pdo, $migrations, $c->get(Logger::class));
            }
            return $pdo;
        });

        $container->set(Session::class, fn () => Session::fromConfig($config));
        $container->set(ClientIp::class, fn () => ClientIp::fromConfig($config));

        $container->set(Auth::class, function ($c) {
            // Auth starts the session itself; ours first, with the app's settings.
            $c->get(Session::class)->start();
            return self::auth($c->get(PDO::class), $c->get(ClientIp::class)->fromServer($_SERVER) ?: null);
        });

        $container->set(Twig::class, function ($c) use ($config, $station0Root, $plugins) {
            $paths = [
                FilesystemLoader::MAIN_NAMESPACE => $config['paths']['templates'],
                'admin'                          => $config['paths']['adminTemplates'],
                // Core site-side defaults (the Layout block's markup, 0.60).
                'station0'                       => $station0Root . '/templates',
            ];
            // Plugin template namespaces (@redirects/…).
            foreach ($plugins->all('templates') as [, $dir, $namespace]) {
                $paths[$namespace] ??= $dir;
            }
            $twig = Twig::create($paths, [
                'cache'       => $config['debug'] ? false : $config['paths']['cache'] . '/twig',
                'auto_reload' => true,
            ]);
            // Plugin functions / filters / globals and the admin hooks
            // plugin_nav(), plugin_panels(), plugin_badges().
            $twig->addExtension(new PluginTwigExtension(
                $plugins,
                fn (string $role): bool => ($c->get('admin.can'))($role),
                fn (): array => ($c->get('admin.user'))(),
                $config['adminPath'],
                $c->get(Logger::class),
                fn () => $c->get(\Station0\Support\CurrentRequest::class)->get(),
            ));
            $twig->getEnvironment()->addGlobal('app', [
                'name'          => $config['name'] ?? '',
                'version'       => self::packageVersion(),
                // Cache-buster for /admin/assets (immutable when it matches).
                'assetVersion'  => self::assetVersion($station0Root),
                'baseUrl'       => $config['baseUrl'],
                'adminPath'     => $config['adminPath'],
                'blockCollapse' => $config['admin']['blockCollapse'] ?? 'remember',
                // "Import N images" after a paste (POST {adminPath}/paste/import).
                'pasteImport'   => self::pasteImport($config),
            ]);

            $twig->getEnvironment()->addGlobal('t', $c->get('lang'));
            // Admin screens, core and plugins: dates, numbers and file sizes in
            // the admin's language (LocalFormat); the public site has its own.
            $format = $c->get(LocalFormat::class);
            $twig->getEnvironment()->addFilter(new \Twig\TwigFilter('admin_date', $format->date(...)));
            $twig->getEnvironment()->addFilter(new \Twig\TwigFilter('admin_datetime', $format->dateTime(...)));
            $twig->getEnvironment()->addFilter(new \Twig\TwigFilter('admin_number', $format->number(...)));
            $twig->getEnvironment()->addFilter(new \Twig\TwigFilter('admin_size', $format->size(...)));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('admin_separators', $format->separators(...)));
            // Members-only access (see AccessPolicy) — paths for sign-in forms.
            $loginPath = $c->get(AccessPolicy::class)->loginPath();
            $twig->getEnvironment()->addGlobal('access', [
                'mode'         => $c->get(AccessPolicy::class)->mode(),
                'loginPath'    => $loginPath,
                'linkPath'     => $loginPath !== null ? $loginPath . '/link' : null,
                'passwordPath' => $loginPath !== null ? $loginPath . '/password' : null,
                'logoutPath'   => $loginPath !== null ? $loginPath . '/logout' : null,
                'deletePath'   => $loginPath !== null ? $loginPath . '/delete' : null,
                'emailPath'    => $loginPath !== null ? $loginPath . '/email' : null,
            ]);
            // ── Languages (see Languages) ─────────────────────────────────────
            // `lang` / `languages` are refreshed per request by LanguageMiddleware.
            $languages = $c->get(Languages::class);
            $twig->getEnvironment()->addGlobal('lang', $languages->current());
            $twig->getEnvironment()->addGlobal('languages', \Station0\Middleware\LanguageMiddleware::languagesGlobal($languages));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'url',
                // Public URL of a page or path in a language (current by default):
                // url(page), url('/contact'), url(page, 'en'). Folder paths get
                // the translated slugs of that language (`/o-nas` → `/en/about-us`);
                // external and relative URLs, /media, /thumb and the admin are
                // left alone (LanguageMiddleware::localizeTo()).
                function (mixed $target, ?string $lang = null) use ($c, $languages, $config): string {
                    $lang ??= $languages->current();
                    if ($target instanceof \Station0\Service\Page) {
                        $path = $target->lang === $lang && $target->publicPath !== ''
                            ? $target->publicPath
                            : $c->get(ContentRepository::class)->in($lang)->publicPathOf($target->urlPath);
                        return $languages->url($path, $lang);
                    }
                    $path = (string) $target;
                    return \Station0\Middleware\LanguageMiddleware::localizeTo(
                        $languages,
                        $c->get(ContentRepository::class),
                        $config['adminPath'],
                        $path === '' ? '/' : $path,
                        $lang,
                    );
                }
            ));
            $translationsMemo = [];
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'translations',
                // Language switcher / hreflang: [{code, label, locale, url, current, default}]
                // for each language the page is live in. Members-only pages are left
                // out for anonymous visitors, as in the listings. Memoized per request.
                function (?\Station0\Service\Page $page = null) use ($c, $languages, &$visible, &$translationsMemo): array {
                    $memo = &$translationsMemo;
                    if ($page === null || !$languages->enabled()) {
                        return [];
                    }
                    $key = $page->urlPath . '|' . $languages->current();
                    if (isset($memo[$key])) {
                        return $memo[$key];
                    }
                    $out = [];
                    foreach ($languages->all() as $l) {
                        $found = $c->get(ContentRepository::class)->in($l['code'])->find($page->urlPath);
                        if ($found === null || !$found->isLive() || $visible([$found]) === []) {
                            continue;
                        }
                        $out[] = $l + [
                            'url'     => $languages->url($found->publicPath, $l['code']),
                            'current' => $l['code'] === $languages->current(),
                        ];
                    }
                    return $memo[$key] = $out;
                }
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                't',
                // Site strings from site/lang/<lang>.yaml: t('nav.home'), t('hello', {name: 'Eva'}).
                fn (string $key, array $params = [], ?string $default = null)
                    => $c->get(SiteStrings::class)->get($key, $params, $default)
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'action_state',
                // State of a site action (site/actions/), see ActionState; flashed
                // values are consumed by this read.
                function (string $namespace) use ($c): array {
                    // No session ⇒ nothing was flashed (an action would have started one).
                    if (!$c->get(Session::class)->started()) {
                        return [];
                    }
                    return (new ActionState($_SESSION, $namespace))->pull();
                }
            ));
            // Members-only pages (AccessPolicy) are left out of listings for
            // anonymous visitors; `includeGated: true` keeps them (teasers).
            $visible = fn (array $pages, bool $includeGated = false): array => $includeGated
                ? $pages
                : $c->get(AccessPolicy::class)->visiblePages($pages, $c->get(Visitor::class)->isAuthenticated());
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'top_level_pages',
                // Main menu: live top-level pages with `Listing: listed`.
                // `order` = a ChildOrder mode overriding the homepage's.
                fn (bool $includeGated = false, ?string $order = null)
                    => $visible($c->get(ContentRepository::class)->navChildren('/', $order), $includeGated)
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'nav_pages',
                // Menu / submenu items under a path: live, `Listing: listed`.
                fn (string $parentUrl = '/', bool $includeGated = false, ?string $order = null)
                    => $visible($c->get(ContentRepository::class)->navChildren($parentUrl, $order), $includeGated)
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'page_fields',
                // Typed, asset-resolved template fields of any page (e.g. a child
                // in a listing); the current page's are also passed as `fields`.
                fn (\Station0\Service\Page $page) => $c->get(PageFields::class)->resolved($page)
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'page',
                // A published page by URL path, e.g. the value of an
                // `options_from: pages` select; null when missing or not live.
                // Members-only pages are null for anonymous visitors unless includeGated.
                function (?string $urlPath, bool $includeGated = false) use ($c, $visible) {
                    if ($urlPath === null || trim($urlPath) === '') {
                        return null;
                    }
                    $page = $c->get(ContentRepository::class)->find('/' . trim($urlPath, '/'));
                    if ($page === null || !$page->isLive()) {
                        return null;
                    }
                    return $visible([$page], $includeGated) === [] ? null : $page;
                }
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'child_pages',
                // Content listing: live children incl. nav-hidden; unlisted only on request.
                // Ordered by the parent's ChildOrder; `order: 'title-asc'` overrides it.
                fn (string $parentUrl, bool $includeUnlisted = false, bool $includeGated = false, ?string $order = null)
                    => $visible($c->get(ContentRepository::class)->children($parentUrl, $includeUnlisted, $order), $includeGated)
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'has_streams',
                function () use ($c) {
                    // Grouped streams live under their group's tab.
                    $groups = $c->get(NavGroups::class);
                    foreach ($c->get(ContentRepository::class)->all(false) as $page) {
                        if (!empty($page->allowedChildTemplates) && $groups->groupOfPage($page->urlPath) === null
                            && $groups->canAccessPage($page->urlPath)) {
                            return true;
                        }
                    }
                    return false;
                }
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'has_collections',
                function () use ($c) {
                    // True only when some collection is left for the generic tab;
                    // grouped collections live under their own group tabs.
                    $groups = $c->get(NavGroups::class);
                    foreach ($c->get(CollectionRepository::class)->names() as $name) {
                        if ($groups->groupOfCollection($name) === null && $groups->canAccessCollection($name)) {
                            return true;
                        }
                    }
                    return false;
                }
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                // Signed-in admin user for the layout (sidebar footer, admin-only
                // links): id, email, roles, isAdmin; [] when nobody is signed in.
                'admin_user',
                fn (): array => ($c->get('admin.user'))()
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                // {id, email} of the admin signed in as this user; null = the user is themself.
                'admin_impersonator',
                fn (): ?array => $c->get(Impersonation::class)->inAdmin()
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                // User id ⇒ user name (else e-mail) for the history screen; null = the account is gone.
                'account_name',
                function (int $id) use ($c): ?string {
                    static $names = null;
                    $names ??= array_map(
                        static fn (array $u): string => trim((string) $u['username']) ?: (string) $u['email'],
                        array_column($c->get(UserRepository::class)->all(), null, 'id'),
                    );
                    return $names[$id] ?? null;
                }
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                // Entries waiting for review (sidebar badge): editors and
                // above only, 0 for a contributor (0.52, ReviewQueue).
                'review_count',
                fn (): int => $c->get(\Station0\Service\ContentRights::class)->mayPublish()
                    && (($c->get('admin.user'))()['id'] ?? null) !== null
                    ? $c->get(\Station0\Service\ReviewQueue::class)->pendingCount()
                    : 0
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                // The admin CSP nonce: <script nonce="{{ csp_nonce() }}">. A
                // function, not a global — globals freeze after the first render.
                'csp_nonce',
                fn (): string => $c->get(\Station0\Support\CspNonce::class)->value()
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                // The signed-in user's admin colour scheme for <html data-theme>:
                // 'dark' / 'light', '' = follow the system (also when nobody is
                // signed in — sign-in and setup pages).
                'admin_theme',
                function () use ($c): string {
                    $id = (int) (($c->get('admin.user'))()['id'] ?? 0);
                    if ($id <= 0) {
                        return '';
                    }
                    $theme = $c->get(UserPrefs::class)->theme($id);
                    return $theme === UserPrefs::THEME_SYSTEM ? '' : $theme;
                }
            ));
            // ── Uploads (UploadRules) ─────────────────────────────────────────
            // upload_rule(field): limit + accept of an image / file field (null
            // = uploads without a field); upload_fields(fields): `upload` added
            // to image / file (sub-)fields for JS-built list rows;
            // upload_config(): settings for admin/assets/upload.js.
            // markdown_attrs(field): the `.md-field` attributes of a `type:
            // markdown` field (data-format, data-tools, data-images; MarkdownFormat).
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'markdown_attrs',
                fn (array $field): string => \Station0\Support\MarkdownFormat::attributes($field),
                ['is_safe' => ['html']]
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'upload_rule',
                fn (?array $field = null): array => $c->get(\Station0\Service\UploadRules::class)->display($field)
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'upload_fields',
                fn (array $fields): array => $c->get(\Station0\Service\UploadRules::class)->annotate(array_values($fields))
            ));
            // image_info(url): size + pixel dimensions of a /media image (admin
            // image field, @admin/_image_field.twig); null otherwise.
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'image_info',
                fn (?string $url): ?array => $c->get(MediaService::class)->imageInfo($url)
            ));
            // image_meta(src, own = {}) / src|image_meta(own): the file's
            // defaults from `_media.yaml` in the current language (alt, title,
            // caption, copyright; '' when unset), each non-empty value of
            // `own` (e.g. the gallery row) winning — `{% set m =
            // img.src|image_meta(img) %}<img alt="{{ m.alt }}">`.
            $imageMeta = function (?string $src, mixed $own = []) use ($c): array {
                $defaults = $c->get(\Station0\Service\MediaMeta::class)->forUrl($src);
                return \Station0\Service\MediaMeta::merge($defaults, is_array($own) ? $own : []);
            };
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('image_meta', $imageMeta));
            $twig->getEnvironment()->addFilter(new \Twig\TwigFilter('image_meta', $imageMeta));
            // Admin: the name editors see for a page template (`label:` in its manifest).
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'template_label',
                fn (?string $template): string => $c->get(TemplateBlocks::class)->label((string) $template)
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'upload_config',
                fn (): array => $c->get(\Station0\Service\UploadRules::class)->clientConfig()
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'nav_groups',
                function () use ($c, $config) {
                    // Menu tabs the current user may see (collections + page subtrees).
                    $groups = $c->get(NavGroups::class);
                    return array_map(function (array $g) use ($config, $groups) {
                        $g['url'] = $config['adminPath'] . $groups->path($g);
                        return $g;
                    }, $groups->visible());
                }
            ));
            // ── Thumbnails ────────────────────────────────────────────────────
            // {{ image.src|thumb(600) }}, |thumb(400, 400, 'cover'), |thumb(600, format='webp'),
            // srcset="{{ image.src|thumb_srcset([400, 800, 1200]) }}"
            $twig->getEnvironment()->addFilter(new \Twig\TwigFilter(
                'thumb',
                fn (?string $src, int $width, int $height = 0, string $fit = 'contain', ?string $format = null)
                    => $c->get(ThumbService::class)->url($src, $width, $height, $fit, $format)
            ));
            $twig->getEnvironment()->addFilter(new \Twig\TwigFilter(
                'thumb_srcset',
                fn (?string $src, array $widths, ?string $format = null)
                    => $c->get(ThumbService::class)->srcset($src, $widths, $format)
            ));
            // ── Markdown ──────────────────────────────────────────────────────
            // {{ block.body|markdown }} — same converter, page-local images and
            // thumbnails as text blocks. Images resolve against `page_path`
            // (block templates) or `page` (page templates); pass a page,
            // collection item or URL path to resolve elsewhere:
            // {{ item.extra.intro|markdown(item) }}. `markdown_to_html` is an alias.
            // `format` = a markdown field's `format:` (inline | basic | full):
            // {{ item.extra.intro|markdown(item, 'inline') }} (MarkdownFormat);
            // `tools` narrows it: |markdown(item, 'inline', ['bold', 'italic', 'link']).
            // `typography: false` (0.55) skips the site's typography for this call:
            // {{ block.figures|markdown(typography: false) }}.
            // A `type: markdown` field arrives rendered (RichText): returned as is.
            $markdown = function (array $context, mixed $markdown, mixed $base = null, ?string $format = null, mixed $tools = null, mixed $typography = true) use ($c): string {
                if ($markdown instanceof \Station0\Support\RichText) {
                    return $markdown->html;
                }
                $markdown = is_scalar($markdown) || $markdown instanceof \Stringable ? (string) $markdown : '';
                $base ??= $context['page_path'] ?? $context['page'] ?? null;
                $path = match (true) {
                    $base instanceof \Station0\Service\Page           => $base->urlPath ?: null,
                    $base instanceof \Station0\Service\CollectionItem => CollectionRepository::virtualPath($base->collection, $base->slug),
                    is_string($base) && $base !== ''                   => $base,
                    default                                            => null,
                };
                return $c->get(PageRenderer::class)->markdown($markdown, $path, \Station0\Support\MarkdownFormat::normalize($format),
                    \Station0\Support\MarkdownFormat::normalizeTools($tools),
                    \Station0\Support\Typography::flag($typography) !== false);
            };
            // `type: markdown` values print their HTML unescaped: {{ fields.intro }}.
            $twig->getEnvironment()->getRuntime(\Twig\Runtime\EscaperRuntime::class)
                ->addSafeClass(\Station0\Support\RichText::class, ['html']);
            foreach (['markdown', 'markdown_to_html'] as $name) {
                $twig->getEnvironment()->addFilter(new \Twig\TwigFilter(
                    $name,
                    $markdown,
                    ['needs_context' => true, 'is_safe' => ['html']],
                ));
            }
            // sizes="{{ block_sizes({content: '…', wide: '…'}, 'content') }}" —
            // the block's `size` at top level, the column's width inside a
            // Layout block (0.60, config `blocks`).
            $blockSizes = \Station0\Support\BlockSizes::fromConfig($config);
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'block_sizes',
                fn (array $context, mixed $sizes, ?string $default = null): string => $blockSizes->of(
                    is_array($context['container'] ?? null) ? $context['container'] : null,
                    $sizes,
                    is_array($context['block'] ?? null) ? ($context['block']['size'] ?? null) : null,
                    $default,
                ),
                ['needs_context' => true],
            ));
            // {{ page.title|typo }} — typography of the current language
            // (config `typography`) for plain strings; unchanged when off.
            $twig->getEnvironment()->addFilter(new \Twig\TwigFilter(
                'typo',
                fn (?string $text): string => $c->get(PageRenderer::class)->typo($text),
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'has_tasks',
                // Site tasks (site/tasks/*.php) the current user may run.
                fn () => $c->get(TaskRegistry::class)->visible() !== []
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'search_log_enabled',
                // Admin nav: the "Search log" link (search.log on).
                fn (): bool => !empty($config['search']['log'])
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'search',
                // Site search: search(q, {limit, offset, kinds, collections}) ⇒
                // {query, total, results: [{kind, title, url, page, item, collection,
                // titleHtml, snippet}]} — live content in the current language,
                // members-only pages for signed-in visitors only (ContentSearch).
                function (?string $query, array $options = []) use ($c): array {
                    $res = $c->get(\Station0\Service\ContentSearch::class)->site(
                        (string) $query,
                        $options,
                        $c->get(Visitor::class)->isAuthenticated(),
                    );
                    foreach ($res['results'] as &$r) {
                        $r['titleHtml'] = new \Twig\Markup($r['titleHtml'], 'UTF-8');
                        $r['snippet']   = new \Twig\Markup($r['snippetHtml'], 'UTF-8');
                        unset($r['snippetHtml']);
                    }
                    return $res;
                }
            ));
            // ── Collections Twig functions ────────────────────────────────────
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'collection',
                // collection('name') ⇒ live items (sort, title); with options
                // (where, sort, limit, offset, page, references, via) ⇒ a
                // QueryResult (iterable, .total, .pageCount) — see ContentQuery.
                function (string $name, ?array $options = null) use ($c) {
                    return $options === null
                        ? $c->get(CollectionRepository::class)->items($name)
                        : $c->get(\Station0\Service\ContentQuery::class)->items($name, $options);
                }
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'pages',
                // Content query over pages: pages({parent, deep, template, where,
                // sort, limit, offset, page, includeUnlisted, includeGated,
                // references, via, count, facets}) ⇒ QueryResult of live pages (ContentQuery).
                fn (array $options = []) => $c->get(\Station0\Service\ContentQuery::class)->pages(
                    $options,
                    $c->get(Visitor::class)->isAuthenticated(),
                )
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'referrers',
                // "What links here": live pages and items pointing at a page /
                // item / path / "collection/slug" through a select field
                // (RelationIndex), filtered like pages() ⇒ QueryResult.
                fn (mixed $target, array $options = []) => $c->get(\Station0\Service\ContentQuery::class)->referrers(
                    $target,
                    $options,
                    $c->get(Visitor::class)->isAuthenticated(),
                )
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'collection_item',
                function (?string $name, ?string $slug = null) use ($c) {
                    // One argument: "<collection>/<slug>" (an `options_from: collections` value).
                    if ($slug === null) {
                        [$name, $slug] = array_pad(explode('/', trim((string) $name, '/'), 2), 2, '');
                    }
                    if ((string) $name === '' || (string) $slug === '') {
                        return null;
                    }
                    // Live items only, like collection() (drafts / scheduled / expired → null).
                    $item = $c->get(CollectionRepository::class)->find($name, $slug);
                    return $item !== null && $item->isLive() ? $item : null;
                }
            ));
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                'render_collection_item',
                function (\Station0\Service\CollectionItem $item) use ($c) {
                    $renderer = $c->get(PageRenderer::class);
                    $virtualPath = CollectionRepository::virtualPath($item->collection, $item->slug);
                    // Wrap item into a temporary Page-like structure for PageRenderer.
                    $page = new \Station0\Service\Page(
                        slug:      $item->slug,
                        title:     $item->title,
                        body:      $item->body,
                        status:    $item->status,
                    );
                    $page->urlPath  = $virtualPath;
                    $page->filePath = $item->filePath;
                    // Cached per language; the translation file's mtime counts too.
                    $page->lang     = $item->lang;
                    return $renderer->render($page, CollectionRepository::mtimeOf($item));
                },
                ['is_safe' => ['html']]
            ));
            return $twig;
        });

        // CSRF on the lazily started session (see SessionGuard).
        $container->set(Guard::class, fn ($c) => new \Station0\Middleware\SessionGuard(new ResponseFactory(), $c->get(Session::class)));

        $container->set(FileCache::class, fn () => new FileCache($config['paths']['cache']));

        $container->set(MarkdownConverter::class, function () {
            // Escape raw HTML and drop unsafe (javascript:, data:) links so a
            // semi-trusted editor cannot inject script into rendered page content.
            $env = new Environment([
                'html_input'         => 'escape',
                'allow_unsafe_links' => false,
            ]);
            $env->addExtension(new CommonMarkCoreExtension());
            $env->addExtension(new GithubFlavoredMarkdownExtension());
            $env->addExtension(new FrontMatterExtension());
            \Station0\Support\TableBreaks::register($env);
            return new MarkdownConverter($env);
        });

        $container->set(Languages::class, fn () => Languages::fromConfig($config));
        $container->set(SiteStrings::class, fn ($c) => new SiteStrings(
            $c->get(Languages::class),
            $config['paths']['lang'] ?? dirname($config['paths']['templates']) . '/lang',
        ));

        $container->set(ContentIndex::class, fn ($c) => self::contentIndex($config, $c->get(Languages::class), $c->get(Logger::class)));

        // Previous versions of pages and items (0.61, config `history`): writable/history/.
        $container->set(\Station0\Service\ContentHistory::class, fn ($c) => new \Station0\Service\ContentHistory(
            dirname((string) $config['paths']['cache']) . '/' . \Station0\Service\ContentHistory::DIR,
            $config['paths']['content'] . '/pages',
            $config['paths']['content'] . '/collections',
            \Station0\Service\ContentHistory::keepFrom($config['history'] ?? null),
            // No session ⇒ nobody is signed in: don't build Auth (it would start one).
            fn (): ?int => $c->get(Session::class)->started() ? (($c->get('admin.user'))()['id'] ?? null) : null,
            $c->get(Logger::class),
        ));

        $container->set(ContentRepository::class, fn ($c) => self::collated($config, new ContentRepository(
            $config['paths']['content'] . '/pages',
            $config['paths']['templates'],
            $c->get(Logger::class),
            $c->get(Languages::class),
            // `translate: false` page fields (template + plugin); resolved on use (TemplateBlocks needs Twig).
            $plugins->all('pageFields') === []
                ? fn (string $template): array => $c->get(TemplateBlocks::class)->sharedFields($template)
                : fn (string $template): array => [
                    ...$c->get(TemplateBlocks::class)->sharedFields($template),
                    ...$c->get(PluginFields::class)->sharedKeys(),
                ],
            self::blockFields($c),
            $c->get(ContentIndex::class),
            $c->get(\Station0\Service\ContentHistory::class),
        )));

        $container->set(BlockRegistry::class, fn ($c) => new BlockRegistry(
            $config['paths']['templates'] . '/blocks',
            $c->get(Twig::class),
            $c->get(Logger::class),
            (bool) $config['debug'],
        ));

        $container->set(TemplateBlocks::class, fn ($c) => new TemplateBlocks(
            $config['paths']['templates'],
            $c->get(BlockRegistry::class),
            // The text block's image button (0.43.1: off unless turned on).
            filter_var($config['textBlock']['images'] ?? false, FILTER_VALIDATE_BOOLEAN),
            // Its format / toolbar buttons (0.48), site default.
            \Station0\Support\MarkdownFormat::normalize($config['textBlock']['format'] ?? null),
            \Station0\Support\MarkdownFormat::normalizeTools($config['textBlock']['tools'] ?? null),
            // Typography in text blocks (0.55), site default.
            \Station0\Support\Typography::flag($config['textBlock']['typography'] ?? null) !== false,
            // A template field may not share a key with a plugin's page field.
            $plugins->pageFieldKeys(),
            $c->get(Logger::class),
        ));

        // Plugin page fields (Registrar::pageFields()), saved with the page.
        $container->set(PluginFields::class, fn ($c) => new PluginFields(
            $plugins,
            $c->get(PageFields::class),
            $c->get(MediaService::class),
            fn (string $role): bool => ($c->get('admin.can'))($role),
            fn (string $key): ?string => is_string($c->get('lang')[$key] ?? null) ? $c->get('lang')[$key] : null,
            $c->get(Logger::class),
        ));
        $container->set(FieldDefaults::class, fn ($c) => new FieldDefaults(
            $plugins,
            fn (): array => ($c->get('admin.user'))(),
            $c->get(Logger::class),
        ));
        $container->set(\Station0\Service\RequiredCheck::class, fn ($c) => new \Station0\Service\RequiredCheck(
            $c->get(PageFields::class),
            $c->get(TemplateBlocks::class),
            $c->get(BlockRegistry::class),
            $c->get(CollectionRepository::class),
            is_string($c->get('lang')['block_columns'] ?? null) ? $c->get('lang')['block_columns'] : 'Layout',
        ));
        $container->set(PageFields::class, fn ($c) => new PageFields(
            $c->get(TemplateBlocks::class),
            $c->get(MediaService::class),
            $c->get(PageRenderer::class),
        ));

        $container->set(PageRenderer::class, fn ($c) => new PageRenderer(
            $c->get(MarkdownConverter::class),
            $c->get(BlockRegistry::class),
            $c->get(FileCache::class),
            $c->get(MediaService::class),
            $c->get(ThumbService::class),
            (int) ($config['thumbs']['markdown'] ?? PageRenderer::MARKDOWN_THUMB_WIDTH),
            $c->get(VisibilityHorizon::class),
            fn (): string => $c->get(Visitor::class)->isAuthenticated() ? 'signed-in' : 'anonymous',
            \Station0\Support\Typography::fromConfig($config, $c->get(Languages::class)->codes()),
            fn (): string => $c->get(Languages::class)->current(),
            fn (string $template): array => $c->get(TemplateBlocks::class)->textBlock($template),
            fn (string $template): array => $c->get(TemplateBlocks::class)->columns($template),
            \Station0\Support\BlockSizes::fromConfig($config),
        ));

        // Its marker (time of the last scan) sits next to the cache entries but
        // survives flushes; scans report `visibility.changed` (see the class).
        $container->set(VisibilityHorizon::class, fn ($c) => new VisibilityHorizon(
            $c->get(FileCache::class),
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            $c->get(Languages::class),
            $config['paths']['cache'] . '/.visibility-scanned',
            fn (): Events => $c->get(Events::class),
        ));

        $container->set(UserRepository::class, fn ($c) => new UserRepository(
            $c->get(Auth::class),
            $c->get(PDO::class),
            $roles,
            $c->get(UserPrefs::class),
            $c->get(\Station0\Service\TrustedDevices::class),
            $c->get(PassStore::class),
            $c->get(LoginLinks::class),
            $c->get(RateLimiter::class),
            fn (array $payload) => $c->get(Events::class)->dispatch('user.deleted', $payload),
            $c->get(EmailChanges::class),
        ));
        $container->set(UserPrefs::class, fn ($c) => new UserPrefs($c->get(PDO::class)));
        // "Trust this device" after the 2FA code (`admin.trustDays`, 0 = off).
        $container->set(\Station0\Service\TrustedDevices::class, fn ($c) => new \Station0\Service\TrustedDevices(
            $c->get(PDO::class),
            self::trustDays($config),
            $config['adminPath'],
            (bool) ($config['session']['secure'] ?? false),
            $c->get(Logger::class),
        ));

        // `mail.transport: log` (development): no mail leaves the machine, every
        // message is appended to writable/logs/mail.log — links included.
        $container->set(MailerService::class, fn () => new MailerService(
            $config['mail'],
            ($config['mail']['transport'] ?? '') === 'log'
                ? static function (string $to, string $subject, string $body) use ($config): void {
                    file_put_contents(
                        $config['paths']['logs'] . '/mail.log',
                        sprintf("--- %s\nTo: %s\nSubject: %s\n\n%s\n\n", date('c'), $to, $subject, $body),
                        FILE_APPEND | LOCK_EX,
                    );
                }
                : null,
        ));

        // ── Members-only access ───────────────────────────────────────────────
        $container->set(AccessPolicy::class, fn ($c) => self::accessPolicy($config, $c->get(ContentRepository::class)));
        $container->set(PassStore::class, fn ($c) => new PassStore($c->get(PDO::class)));
        $container->set(RateLimiter::class, fn ($c) => new RateLimiter($c->get(PDO::class)));
        $container->set(EmailChanges::class, fn ($c) => new EmailChanges($c->get(PDO::class)));
        $container->set(LoginLinks::class, fn ($c) => new LoginLinks($c->get(PDO::class)));
        $container->set(Members::class, fn ($c) => new Members($c->get(PDO::class), fn () => $c->get(Auth::class), $roles));
        // Roles that enter the admin; a role that includes a listed one is in
        // too (['admin', 'editor'] lets chief editors in) — Support\Roles.
        // Contributors (0.52) are in by default; a site's own list names them.
        $adminRoles = \Station0\Support\Roles::expand(
            array_values(array_map('strval', (array) ($config['admin']['roles'] ?? ['admin', 'chief-editor', 'editor', 'contributor']))),
            $roles,
        );
        $container->set(Visitor::class, fn ($c) => new Visitor(
            $c->get(PassStore::class),
            $c->get(Members::class),
            [
                'secure'       => (bool) $config['session']['secure'],
                'sameSite'     => (string) ($config['session']['sameSite'] ?? 'Lax'),
                'rememberDays' => (int) ($config['access']['rememberDays'] ?? 365),
                'sessionHours' => (int) ($config['access']['sessionHours'] ?? 12),
            ],
            // An admin/editor signed into the admin counts as a member on the site.
            // Auth is only built when there is an admin session or remember cookie.
            function () use ($c, $roles, $adminRoles): ?array {
                $hasSession = !empty($_SESSION[\Delight\Auth\UserManager::SESSION_FIELD_LOGGED_IN]);
                $hasCookie  = isset($_COOKIE[Auth::createRememberCookieName()]);
                if (!$hasSession && !$hasCookie) {
                    return null;
                }
                $auth = $c->get(Auth::class);
                if (!$auth->isLoggedIn()) {
                    return null;
                }
                foreach ($adminRoles as $name) {
                    if ($auth->hasRole($roles[$name])) {
                        $email = (string) $auth->getEmail();
                        return [
                            'userId' => (int) $auth->getUserId(),
                            'email'  => $email,
                            'label'  => (string) ($auth->getUsername() ?: strstr($email, '@', true)),
                        ];
                    }
                }
                return null;
            },
            null,
            $c->get(ClientIp::class)->fromServer($_SERVER) ?: null,
            $_SERVER['HTTP_USER_AGENT'] ?? null,
            fn (mixed $by): bool => Impersonation::valid($c->get(PDO::class), $by),
        ));
        $container->set(VisitorMiddleware::class, fn ($c) => new VisitorMiddleware(
            $c->get(Visitor::class),
            $c->get(Twig::class),
        ));
        $container->set(Impersonation::class, fn ($c) => new Impersonation(
            $c->get(PDO::class),
            fn (): Auth => $c->get(Auth::class),
            fn (): Visitor => $c->get(Visitor::class),
            $adminRoles,
            $c->get(AccessPolicy::class)->loginPath() !== null,
            $c->get(Logger::class),
        ));
        $container->set(\Station0\Middleware\ImpersonationBarMiddleware::class, fn ($c) => new \Station0\Middleware\ImpersonationBarMiddleware(
            $c->get(Impersonation::class),
            fn () => new \Station0\Support\CsrfToken($c->get(Guard::class)),
            $config['adminPath'],
            $c->get('lang'),
        ));
        $container->set(MemberAuthController::class, fn ($c) => new MemberAuthController(
            $c->get(AccessPolicy::class),
            $c->get(Visitor::class),
            $c->get(Members::class),
            $c->get(LoginLinks::class),
            $c->get(RateLimiter::class),
            $c->get(MailerService::class),
            $c->get(Twig::class),
            $c->get(Logger::class),
            $c->get('lang'),
            $config['baseUrl'],
            $config['name'],
            $config['paths']['templates'],
            $_SESSION,
            $c->get(\Station0\Support\AfterResponse::class),
            fn (int $id): bool => $c->get(\Station0\Service\TwoFactor::class)->enabled($id),
            $adminRoles,
            fn (int $id): bool => $c->get(UserRepository::class)->delete($id, 'self'),
            $c->get(EmailChanges::class),
            fn (): UserRepository => $c->get(UserRepository::class),
        ));
        $container->set(ActionRegistry::class, fn ($c) => new ActionRegistry(
            $config['paths']['actions'] ?? dirname($config['paths']['templates']) . '/actions',
            array_values(array_filter([
                $config['adminPath'], '/media', '/thumb', $c->get(AccessPolicy::class)->loginPath(),
            ])),
        ));

        $container->set(\Station0\Support\AfterResponse::class, fn ($c) => new \Station0\Support\AfterResponse($c->get(Logger::class)));
        $container->set(\Station0\Service\PasswordReset::class, fn ($c) => new \Station0\Service\PasswordReset(
            fn (string $email, callable $callback) => $c->get(Auth::class)->forgotPassword($email, $callback),
            $c->get(MailerService::class),
            $c->get(Logger::class),
            $config['baseUrl'],
            $config['adminPath'],
            $c->get('lang'),
            fn (string $email): bool => $c->get(UserRepository::class)->findByEmail($email)['suspended'] ?? false,
        ));
        $container->set(\Station0\Service\AccountLinks::class, fn ($c) => new \Station0\Service\AccountLinks(
            $c->get(PDO::class),
            $c->get(LoginLinks::class),
            $c->get(MailerService::class),
            new \Station0\Service\MemberLinkMail(
                $c->get(MailerService::class),
                $c->get(Twig::class),
                $c->get('lang'),
                $config['name'],
                $config['paths']['templates'],
            ),
            $c->get(Logger::class),
            $adminRoles,
            $config['baseUrl'],
            $config['adminPath'],
            $c->get(AccessPolicy::class)->loginPath(),
            $c->get('lang'),
        ));
        $container->set(AuthController::class, fn ($c) => new AuthController(
            $c->get(Auth::class),
            $c->get(Twig::class),
            $c->get(Guard::class),
            $c->get(\Station0\Service\PasswordReset::class),
            $c->get(RateLimiter::class),
            $c->get(\Station0\Support\AfterResponse::class),
            $config['adminPath'],
            $c->get('lang'),
            array_map(fn (string $r) => $roles[$r], $adminRoles),
            $c->get(PassStore::class),
            $c->get(\Station0\Service\TwoFactor::class),
            fn (int $id): bool => $c->get(UserRepository::class)->isSuspended($id),
            $c->get(Impersonation::class),
        ));

        // Two-factor sign-in (TOTP on Delight's 2FA tables, seeds encrypted), `admin.require2fa` policy.
        $container->set(\Station0\Service\TwoFactorNotice::class, fn ($c) => new \Station0\Service\TwoFactorNotice(
            $c->get(PDO::class),
            $c->get(MailerService::class),
            $c->get(Logger::class),
            $c->get('lang'),
            (string) ($config['name'] ?? ''),
            rtrim((string) ($config['baseUrl'] ?? ''), '/') . $config['adminPath'] . '/profile',
        ));
        $container->set(\Station0\Service\TwoFactor::class, function ($c) use ($config, $roles) {
            $twoFactor = new \Station0\Service\TwoFactor(
                $c->get(PDO::class),
                fn () => $c->get(Auth::class),
                $c->get(Logger::class),
                self::require2fa($config),
                $roles,
                self::twoFactorBox($config, $c->get(Logger::class)),
                // The owner's e-mail: after the response on the web, at once in the console.
                function (int $id, string $event, string $by, string $how) use ($c): void {
                    $send = fn () => $c->get(\Station0\Service\TwoFactorNotice::class)->send($id, $event, $by, $how);
                    PHP_SAPI === 'cli'
                        ? $send()
                        : $c->get(\Station0\Support\AfterResponse::class)->defer($send);
                },
                $c->get(\Station0\Service\TrustedDevices::class),
            );
            try {
                $twoFactor->sealStored();   // seeds stored before 0.42 (plain text)
            } catch (\Throwable $e) {
                $c->get(Logger::class)->warning('Two-factor secrets not encrypted: ' . $e->getMessage());
            }
            return $twoFactor;
        });

        $container->set(AuthMiddleware::class, fn ($c) => new AuthMiddleware(
            $c->get(Auth::class),
            $c->get(UserRepository::class),
            $config['adminPath'],
            $c->get(Twig::class),
            $roles,
            $adminRoles,
            $c->get(\Station0\Service\TwoFactor::class),
            $c->get(Impersonation::class),
        ));

        $container->set(SetupController::class, fn ($c) => new SetupController(
            $c->get(Auth::class),
            $c->get(UserRepository::class),
            $c->get(Twig::class),
            $c->get(Guard::class),
            $config['adminPath'],
            $c->get('lang'),
            $c->get(Logger::class),
        ));
        $container->set('middleware.role', fn ($c) => fn (string $name) => new RoleMiddleware(fn () => $c->get(Auth::class), $roles, $name));
        // The signed-in admin user passes a role check (the role or one above
        // it, Support\Roles; admin always) — plugin nav, panels, badges,
        // menu groups, tasks.
        $container->set('admin.can', fn ($c) => function (string $role) use ($c, $roles): bool {
            $masks = \Station0\Support\Roles::grantingMasks($role, $roles);
            $auth  = $c->get(Auth::class);
            return $masks !== [] && $auth->isLoggedIn() && $auth->hasAnyRole(...$masks);
        });
        // Contributor rules (0.52): own drafts only, no publishing — every
        // content controller asks this one guard.
        $container->set(\Station0\Service\ContentRights::class, fn ($c) => new \Station0\Service\ContentRights(
            fn (): array => ($c->get('admin.user'))(),
            $roles,
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
        ));
        // The signed-in admin user, as plugin panel callbacks get it.
        $container->set('admin.user', fn ($c) => function () use ($c, $roles): array {
            $auth = $c->get(Auth::class);
            if (!$auth->isLoggedIn()) {
                return [];
            }
            $names = array_keys(array_filter($roles, fn (int $value) => $auth->hasRole($value)));
            return [
                'id'      => (int) $auth->getUserId(),
                'email'   => (string) $auth->getEmail(),
                'roles'   => $names,
                'role'    => \Station0\Support\Roles::top($names),
                'isAdmin' => in_array('admin', $names, true),
                // Admin or chief editor: editorial accounts, search log, all redirect rules.
                'isChief' => \Station0\Support\Roles::allows($names, \Station0\Support\Roles::CHIEF_EDITOR, $roles),
            ];
        });

        // Full-text search (SearchIndex: writable/cache/search.sqlite, ContentSearch: rules).
        $container->set(\Station0\Service\SearchIndex::class, fn ($c) => self::searchIndex($config, $c));
        $container->set(\Station0\Service\ContentSearch::class, fn ($c) => new \Station0\Service\ContentSearch(
            $c->get(\Station0\Service\SearchIndex::class),
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            $c->get(Languages::class),
            $c->get(AccessPolicy::class),
            $config['adminPath'],
            !empty($config['search']['log']) ? $c->get(\Station0\Service\SearchLog::class) : null,
            // Visitors only, by the rule analytics uses; no request = console.
            function () use ($c): bool {
                $request = $c->get(\Station0\Support\CurrentRequest::class)->get();
                return $request !== null
                    && !\Station0\Support\BotCheck::isAutomated($request)
                    && !$c->get(Visitor::class)->isOffice();
            },
        ));
        // Content query (pages(), collection(name, {...}), referrers()) and
        // reverse relations (RelationIndex: writable/cache/relations.sqlite).
        $container->set(\Station0\Service\RelationIndex::class, fn ($c) => self::relationIndex($config, $c));
        $container->set(\Station0\Service\ContentQuery::class, fn ($c) => new \Station0\Service\ContentQuery(
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            $c->get(AccessPolicy::class),
            $c->get(\Station0\Service\RelationIndex::class),
        ));
        // Search log (`search.log`): writable/search-log.sqlite (own file, so
        // its writes never hold the main database's lock); an older version's
        // table in the main database moves over when the file is created.
        $container->set(\Station0\Service\SearchLog::class, fn ($c) => new \Station0\Service\SearchLog(
            dirname((string) $config['paths']['cache']) . '/' . \Station0\Service\SearchLog::FILE,
            max(1, (int) ($config['search']['logDays'] ?? 365)),
            legacy: fn () => $c->get(PDO::class),
            logger: $c->get(Logger::class),
            sqlite: \Station0\Support\Sqlite::options($config),
            defer: fn (callable $job) => $c->get(\Station0\Support\AfterResponse::class)->defer($job),
        ));
        $container->set(\Station0\Controller\Admin\SearchLogController::class, fn ($c) => new \Station0\Controller\Admin\SearchLogController(
            $c->get(\Station0\Service\SearchLog::class),
            $c->get(Twig::class),
            $config['adminPath'],
        ));
        $container->set(\Station0\Controller\Admin\SearchController::class, fn ($c) => new \Station0\Controller\Admin\SearchController(
            $c->get(\Station0\Service\ContentSearch::class),
            fn (string $name): bool => $c->get(NavGroups::class)->canAccessCollection($name),
            fn (string $path): bool => $c->get(NavGroups::class)->canAccessPage($path),
            fn (object $entry): bool => $entry instanceof \Station0\Service\CollectionItem
                ? $c->get(\Station0\Service\ContentRights::class)->maySeeItem($entry)
                : $c->get(\Station0\Service\ContentRights::class)->maySeePage($entry),
        ));

        $container->set(\Station0\Controller\Admin\ProfileController::class, fn ($c) => new \Station0\Controller\Admin\ProfileController(
            $c->get(UserRepository::class),
            $c->get(Twig::class),
            $c->get(Guard::class),
            $c->get(RateLimiter::class),
            $c->get('admin.user'),
            $config['adminPath'],
            $c->get(UserPrefs::class),
            $c->get(\Station0\Service\TwoFactor::class),
            self::twoFactorIssuer($config),
            $c->get(\Station0\Service\Visitor::class),
        ));

        // Review workflow (0.52): the queue (dashboard, sidebar count) and its e-mails.
        $container->set(\Station0\Service\ReviewQueue::class, fn ($c) => new \Station0\Service\ReviewQueue(
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            $config['adminPath'],
            $c->get(Languages::class),
            fn (string $path): bool => $c->get(NavGroups::class)->canAccessPage($path),
            fn (string $name): bool => $c->get(NavGroups::class)->canAccessCollection($name),
        ));
        $container->set(\Station0\Service\ReviewNotice::class, fn ($c) => new \Station0\Service\ReviewNotice(
            $c->get(PDO::class),
            $c->get(MailerService::class),
            $roles,
            $adminRoles,
            // Another account's access (group / page / collection roles): NavGroups with its roles.
            fn (array $held): NavGroups => new NavGroups(
                $c->get(CollectionRepository::class),
                fn (string $role): bool => \Station0\Support\Roles::allows($held, $role, $roles),
                $c->get(ContentRepository::class),
                $config['paths']['content'] . '/' . NavGroups::FILE,
            ),
            $c->get(Logger::class),
            $c->get('lang'),
            (string) ($config['name'] ?? ''),
            rtrim((string) ($config['baseUrl'] ?? ''), '/') . $config['adminPath'],
        ));

        $container->set(DashboardController::class, fn ($c) => new DashboardController(
            $c->get(Twig::class),
            $c->get(ContentRepository::class),
            $c->get('admin.user'),
            $c->get(\Station0\Service\QuickActions::class),
            $c->get(\Station0\Service\DashboardBoxes::class),
            $c->get(\Station0\Service\UserDashboard::class),
        ));

        // Edit mode of the dashboard (0.65).
        $container->set(\Station0\Controller\Admin\DashboardEditController::class, fn ($c) => new \Station0\Controller\Admin\DashboardEditController(
            $c->get(Twig::class),
            $c->get(\Station0\Service\DashboardEditor::class),
            $c->get(\Station0\Service\DashboardLayout::class),
            $c->get(\Station0\Service\UserDashboard::class),
            $c->get('admin.user'),
            $config['adminPath'],
        ));

        $container->set(\Station0\Service\DashboardEditor::class, fn ($c) => new \Station0\Service\DashboardEditor(
            $c->get(\Station0\Service\DashboardLayout::class),
            $c->get(\Station0\Service\UserDashboard::class),
            $c->get(\Station0\Service\QuickActions::class),
            $c->get(\Station0\Service\DashboardBoxes::class),
            array_values(array_intersect(\Station0\Support\Roles::RANKED, $adminRoles)),
        ));

        $container->set(\Station0\Service\UserDashboard::class, fn ($c) => new \Station0\Service\UserDashboard(
            $c->get(\Station0\Service\DashboardLayout::class),
            $c->get(UserPrefs::class),
            $c->get('admin.user'),
            $c->get(Logger::class),
        ));

        $container->set(\Station0\Service\PageMoves::class, fn () => new \Station0\Service\PageMoves(dirname((string) $config['paths']['cache']) . '/' . \Station0\Service\PageMoves::FILE));

        $container->set(\Station0\Service\DashboardBoxes::class, fn ($c) => new \Station0\Service\DashboardBoxes(
            $c->get(\Station0\Service\UserDashboard::class),
            $c->get(\Station0\Service\ReviewQueue::class),
            $c->get(\Station0\Service\ContentRights::class),
            $c->get(\Station0\Service\RecentEntries::class),
            $c->get(\Station0\Service\Upcoming::class),
            $c->get(ContentRepository::class),
            $c->get(NavGroups::class),
        ));

        $container->set(\Station0\Service\RecentEntries::class, fn ($c) => new \Station0\Service\RecentEntries(
            $c->get(UserPrefs::class),
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            $c->get(NavGroups::class),
            $c->get(\Station0\Service\ContentRights::class),
            $config['adminPath'],
            fn (): ?int => ($c->get('admin.user'))()['id'] ?? null,
            $c->get(Logger::class),
        ));

        $container->set(\Station0\Service\Upcoming::class, fn ($c) => new \Station0\Service\Upcoming(
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            $c->get(NavGroups::class),
            $config['adminPath'],
            $c->get(Languages::class),
        ));

        $container->set(\Station0\Service\DashboardLayout::class, fn ($c) => new \Station0\Service\DashboardLayout(
            $config['paths']['content'] . '/' . \Station0\Service\DashboardLayout::FILE,
            fn (string $problem) => $c->get(Logger::class)->warning('Dashboard: ' . $problem),
        ));

        $container->set(\Station0\Service\QuickActions::class, fn ($c) => new \Station0\Service\QuickActions(
            $c->get(\Station0\Service\UserDashboard::class),
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            $c->get(NavGroups::class),
            $c->get(\Station0\Service\ContentRights::class),
            $config['adminPath'],
            (string) ($config['admin_locale'] ?? 'en'),
        ));

        // Public pages. Signed-in admins / editors may preview non-live pages;
        // Auth (and the DB) is only touched for those.
        $container->set(PageController::class, fn ($c) => new PageController(
            $c->get(ContentRepository::class),
            $c->get(PageRenderer::class),
            $c->get(Twig::class),
            $c->get(PageFields::class),
            // Only admin roles — not `member` accounts — and only for pages
            // their group / own roles let them open (NavGroups::canAccessPage()).
            function (?string $urlPath = null) use ($c, $roles, $adminRoles): bool {
                // No session (cookie) ⇒ nobody signed into the admin; Auth would start one.
                if ($adminRoles === [] || !$c->get(Session::class)->started()) {
                    return false;
                }
                $auth = $c->get(Auth::class);
                // Looking at the site as a member: what the member sees.
                return !$c->get(Visitor::class)->isImpersonated()
                    && $auth->isLoggedIn()
                    && $auth->hasAnyRole(...array_map(fn (string $r) => $roles[$r], $adminRoles))
                    && ($urlPath === null || ($c->get(NavGroups::class)->canAccessPage($urlPath)
                        // A contributor previews their own pages only.
                        && $c->get(\Station0\Service\ContentRights::class)->mayPreviewPath($urlPath)));
            },
            $config['adminPath'],
            $c->get('lang'),
            $plugins->isEmpty() ? null : $plugins,
            $c->get(Logger::class),
            $c->get(PageCache::class),
            $c->get(LocalFormat::class),
        ));

        $container->set(PageCache::class, fn ($c) => new PageCache(
            $c->get(Session::class),
            fn (): bool => $c->get(Visitor::class)->isAuthenticated(),
            $c->get(FileCache::class),
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            [$config['paths']['templates'], $config['paths']['lang'] ?? dirname($config['paths']['templates']) . '/lang'],
            (bool) ($config['httpCache'] ?? true),
        ));

        $container->set(AdminPageController::class, fn ($c) => new AdminPageController(
            $c->get(ContentRepository::class),
            $c->get(Twig::class),
            $c->get(Guard::class),
            $c->get(FileCache::class),
            $c->get(BlockRegistry::class),
            $c->get(PageRenderer::class),
            $c->get(TemplateBlocks::class),
            $c->get(PageFields::class),
            $config['adminPath'],
            $c->get(\Station0\Service\EntryDiff::class),
            $config['paths']['templates'],
            $c->get(FieldOptions::class),
            $c->get(Events::class),
            $c->get(NavGroups::class),
            $c->get(Languages::class),
            $plugins->all('pageFields') === [] ? null : $c->get(PluginFields::class),
            $c->get(MediaService::class),
            fn (string $kind, string $target, string $lang): array
                => $c->get(\Station0\Service\ContentQuery::class)->usedBy($kind, $target, $lang),
            moves: $c->get(\Station0\Service\PageMoves::class),
            rights: $c->get(\Station0\Service\ContentRights::class),
            lang: $c->get('lang'),
            recent: $c->get(\Station0\Service\RecentEntries::class),
            fieldDefaults: $plugins->all('fieldDefaults') === [] ? null : $c->get(FieldDefaults::class),
        ));

        $container->set(UserController::class, fn ($c) => new UserController(
            $c->get(UserRepository::class),
            $c->get(Twig::class),
            $c->get(Guard::class),
            $roles,
            $config['adminPath'],
            $c->get(Auth::class),
            $c->get('lang'),
            $c->get(\Station0\Service\AccountLinks::class),
            $c->get(RateLimiter::class),
            $c->get(\Station0\Service\TwoFactor::class),
            $c->get(Logger::class),
            $c->get(Impersonation::class),
        ));

        $container->set(CollectionRepository::class, fn ($c) => new CollectionRepository(
            $config['paths']['content'] . '/collections',
            $c->get(Languages::class),
            self::blockFields($c),
            $c->get(ContentIndex::class),
            $c->get(\Station0\Service\ContentHistory::class),
        ));

        $container->set(NavGroups::class, fn ($c) => new NavGroups(
            $c->get(CollectionRepository::class),
            fn (string $role): bool => ($c->get('admin.can'))($role),
            $c->get(ContentRepository::class),
            $config['paths']['content'] . '/' . NavGroups::FILE,
            fn (string $file) => \Station0\Support\Deprecation::warn(
                $c->get(Logger::class),
                $config['paths']['cache'],
                'collections-groups',
                $file . ' will not be read from the next minor release on: move its groups to '
                    . $config['paths']['content'] . '/' . NavGroups::FILE . '.',
            ),
            fn (string $file, string $error) => $c->get(Logger::class)->error(
                $file . ' not readable, only admins may open what belongs to a menu group: ' . $error,
            ),
        ));

        $container->set(FieldOptions::class, fn ($c) => new FieldOptions(
            $c->get(CollectionRepository::class),
            $c->get(ContentRepository::class),
            self::adminContentLanguage($config, $c->get(Languages::class)),
        ));

        $container->set(\Station0\Service\EntryDiff::class, fn ($c) => new \Station0\Service\EntryDiff(
            $c->get(BlockRegistry::class),
            $c->get(FieldOptions::class),
            $c->get('lang'),
        ));

        $container->set(\Station0\Service\UploadRules::class, fn ($c) => \Station0\Service\UploadRules::fromConfig(
            $config,
            $c->get(TemplateBlocks::class),
            $c->get(BlockRegistry::class),
            $c->get(CollectionRepository::class),
            $c->get(LocalFormat::class),
        ));

        $container->set(MediaService::class, fn ($c) => new MediaService(
            $c->get(ContentRepository::class),
            $config['paths']['content'] . '/pages',
            $config['paths']['content'] . '/collections',
            $c->get(\Station0\Service\UploadRules::class)->maxImage,
            $c->get(\Station0\Service\UploadRules::class)->maxFile,
            // Optional shrinking (`media.shrink`, 0.51): queued here, done after the response.
            fn (string $path, ?array $rule) => $c->get(\Station0\Service\ImageShrink::class)->queue($path, $rule),
        ));
        $container->set(\Station0\Service\ImageShrink::class, fn ($c) => self::imageShrink($config, $c->get(\Station0\Support\AfterResponse::class), $c->get(Logger::class)));

        // Per-file image defaults (`_media.yaml`, 0.49): admin image field
        // editor + prefill, Twig `image_meta()` / `|image_meta`.
        $container->set(\Station0\Service\MediaMeta::class, fn ($c) => new \Station0\Service\MediaMeta(
            $c->get(MediaService::class),
            $c->get(Languages::class),
            $c->get(Logger::class),
        ));
        $container->set(\Station0\Controller\Admin\MediaMetaController::class, fn ($c) => new \Station0\Controller\Admin\MediaMetaController(
            $c->get(\Station0\Service\MediaMeta::class),
            fn (string $path, bool $write = false): bool => $c->get(NavGroups::class)->canAccessPage($path)
                && (!$write || $c->get(\Station0\Service\ContentRights::class)->mayEditPagePath($path)),
            fn (string $name, string $slug = '', bool $write = false): bool => $c->get(NavGroups::class)->canAccessCollection($name)
                && (!$write || $c->get(\Station0\Service\ContentRights::class)->mayEditItemRef($name, $slug)),
        ));

        $container->set(UploadController::class, fn ($c) => new UploadController(
            $c->get(MediaService::class),
            $c->get(ThumbService::class),
            // Files belong to the page / item: group roles + (contributor) own drafts,
            // or own live entries being revised (the new files stay unlinked until published).
            fn (string $path): bool => $c->get(NavGroups::class)->canAccessPage($path)
                && $c->get(\Station0\Service\ContentRights::class)->mayUploadPagePath($path),
            $c->get(\Station0\Service\UploadRules::class),
            // Chunked uploads (admin/assets/upload.js), assembled here, then
            // moved next to the page — abandoned ones pruned after a day.
            new \Station0\Service\UploadChunks($config['paths']['chunks'] ?? $config['paths']['cache'] . '/upload-chunks'),
            $c->get(ContentRepository::class),
            fn (): string => (string) (($c->get('admin.user'))()['id'] ?? ''),
            fn (string $name, string $slug = ''): bool => $c->get(NavGroups::class)->canAccessCollection($name)
                && $c->get(\Station0\Service\ContentRights::class)->mayUploadItemRef($name, $slug),
            $c->get(LocalFormat::class),
        ));

        // Clean paste + import of a paste's remote images (`admin.pasteImport`,
        // default on; RemoteImageFetcher guards the requests).
        $container->set(\Station0\Controller\Admin\PasteController::class, fn ($c) => new \Station0\Controller\Admin\PasteController(
            $c->get(\League\CommonMark\MarkdownConverter::class),
            $c->get(MediaService::class),
            self::pasteImport($config)
                ? ($c->has('paste.fetcher') ? $c->get('paste.fetcher') : fn (int $max): \Station0\Service\RemoteImageFetcher => new \Station0\Service\RemoteImageFetcher($max))
                : null,
            $c->get(\Station0\Service\UploadRules::class),
            $c->get(ContentRepository::class),
            $c->get(ThumbService::class),
            fn (string $path): bool => $c->get(NavGroups::class)->canAccessPage($path)
                && $c->get(\Station0\Service\ContentRights::class)->mayUploadPagePath($path),
            fn (string $name, string $slug = ''): bool => $c->get(NavGroups::class)->canAccessCollection($name)
                && $c->get(\Station0\Service\ContentRights::class)->mayUploadItemRef($name, $slug),
        ));

        $container->set(CollectionController::class, fn ($c) => new CollectionController(
            $c->get(CollectionRepository::class),
            $c->get(Twig::class),
            $c->get(Guard::class),
            $c->get(FileCache::class),
            $config['adminPath'],
            $c->get(\Station0\Service\EntryDiff::class),
            $c->get(FieldOptions::class),
            $c->get(NavGroups::class),
            $c->get(Events::class),
            $c->get(Languages::class),
            fn (string $kind, string $target, string $lang): array
                => $c->get(\Station0\Service\ContentQuery::class)->usedBy($kind, $target, $lang),
            $c->get(\Station0\Service\ContentRights::class),
            $c->get(\Station0\Service\PageMoves::class),
            $c->get(\Station0\Service\RecentEntries::class),
        ));

        $container->set(ThumbService::class, fn ($c) => self::thumbService(
            $config,
            $c->get(MediaService::class),
            $c->get(AccessPolicy::class),
        ));

        $container->set(AssetController::class, fn ($c) => new AssetController(
            $c->get(MediaService::class),
            $c->get(ThumbService::class),
            $plugins->isEmpty() ? null : $plugins,
            $c->get(Logger::class),
        ));

        $container->set(TaskRegistry::class, fn ($c) => new TaskRegistry(
            $config['paths']['tasks'] ?? dirname($config['paths']['templates']) . '/tasks',
            $config['paths']['logs'] . '/tasks',
            $config,
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            $c->get(FileCache::class),
            $c->get(FieldOptions::class),
            fn (string $role): bool => ($c->get('admin.can'))($role),
            $c->get(Languages::class),
        ));

        $container->set(TaskLauncher::class, fn ($c) => new TaskLauncher(
            $c->get(TaskRegistry::class),
            $station0Root,
            $config['paths']['projectRoot'],
            (array) ($config['tasks'] ?? []),
        ));

        $container->set(TaskHooks::class, fn ($c) => new TaskHooks(
            $c->get(TaskRegistry::class),
            $c->get(TaskLauncher::class),
            function () use ($c): ?string {
                $auth = $c->get(Auth::class);
                return $auth->isLoggedIn() ? $auth->getEmail() : null;
            },
            $c->get(Logger::class),
        ));

        // Content events from the admin. Plugins listen first, then site
        // tasks subscribed with `on` (TaskHooks — one listener for all).
        $container->set(Events::class, function ($c) use ($plugins) {
            $events = new Events($c->get(Logger::class));
            $plugins->subscribe($events);
            $events->on('*', fn (array $payload, string $event) => $c->get(TaskHooks::class)->dispatch($event, $payload));
            // Review e-mails (0.52): reviewers on submit, the author on publish / return.
            $notice = function (array $payload, string $event) use ($c): void {
                $send = fn () => $c->get(\Station0\Service\ReviewNotice::class)->send($event, $payload);
                PHP_SAPI === 'cli'
                    ? $send()
                    : $c->get(\Station0\Support\AfterResponse::class)->defer($send);
            };
            foreach (['page', 'collection.item'] as $kind) {
                foreach (\Station0\Service\ReviewNotice::KINDS as $what) {
                    $events->on($kind . '.' . $what, $notice);
                }
            }
            // "Continue where you left off" on the dashboard (0.65).
            foreach (['page.saved', 'page.moved', 'page.deleted', 'page.translation.deleted',
                'collection.item.saved', 'collection.item.deleted', 'collection.item.translation.deleted'] as $what) {
                $events->on($what, fn (array $payload, string $event) => $c->get(\Station0\Service\RecentEntries::class)->onEvent($payload, $event));
            }
            // Dashboard cards of a renamed / moved page follow it (0.65).
            foreach (['page.saved', 'page.moved'] as $what) {
                $events->on($what, function (array $payload) use ($c): void {
                    if (isset($payload['previous_path'], $payload['path'])) {
                        $c->get(\Station0\Service\UserDashboard::class)->pageMoved((string) $payload['previous_path'], (string) $payload['path']);
                    }
                });
            }
            return $events;
        });

        $container->set(TaskController::class, fn ($c) => new TaskController(
            $c->get(TaskRegistry::class),
            $c->get(TaskLauncher::class),
            $c->get(Twig::class),
            $c->get(Guard::class),
            $c->get(Auth::class),
            $config['adminPath'],
            $config['paths']['cache'] . '/task-uploads',
            $c->get('lang'),
        ));

        $container->set(SettingsController::class, fn ($c) => new SettingsController(
            $c->get(Auth::class),
            $c->get(Twig::class),
            $roles,
            $config['paths']['templates'],
            $plugins,
            $c->get(PluginSettings::class),
            $c->get(MailerService::class),
            $c->get(RateLimiter::class),
            $c->get('lang'),
            self::sqliteCheck($config),
        ));

        // Stored blocks of a type the site no longer has: overview + removal (admins).
        $container->set(\Station0\Service\UnknownBlocks::class, fn ($c) => new \Station0\Service\UnknownBlocks(
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            $c->get(BlockRegistry::class),
            $c->get(FileCache::class),
        ));
        $container->set(\Station0\Controller\Admin\UnknownBlocksController::class, fn ($c) => new \Station0\Controller\Admin\UnknownBlocksController(
            $c->get(\Station0\Service\UnknownBlocks::class),
            $c->get(Twig::class),
            $c->get(Guard::class),
            $config['adminPath'],
        ));

        // Plugin options editable in the admin (Registrar::settings()).
        $container->set(PluginSettings::class, fn ($c) => new PluginSettings(
            $plugins,
            $c->get(FileCache::class),
            fn (string $role): bool => ($c->get('admin.can'))($role),
            fn (string $key): ?string => is_string($c->get('lang')[$key] ?? null) ? $c->get('lang')[$key] : null,
        ));
        $container->set(PluginSettingsController::class, fn ($c) => new PluginSettingsController(
            $c->get(PluginSettings::class),
            $c->get(Twig::class),
            $config['adminPath'],
            ($c->get('admin.can'))('admin'),
        ));

        // Plugin services — new ids only; core definitions are not replaceable.
        $core = array_flip($container->getKnownEntryNames());
        foreach ($plugins->all('services') as [$name, $factory, $id]) {
            if (isset($core[$id])) {
                $container->get(Logger::class)->error(sprintf("Plugin '%s': service '%s' is a core service, not replaced.", $name, $id));
                continue;
            }
            $container->set($id, $factory);
        }
        $plugins->bind($container);

        return $container;
    }

    /**
     * Global plugin middleware, inside the CSRF guard / visitor middleware
     * and around routing; the first declared runs first. A `when` closure
     * decides once here whether the middleware is added at all.
     */
    private static function addPluginMiddleware(App $app): void
    {
        $container = $app->getContainer();
        $plugins   = $container->get(Plugins::class);
        foreach (array_reverse($plugins->all('middleware')) as [$name, $item]) {
            try {
                if ($item['when'] !== null && !($item['when'])()) {
                    continue;
                }
                $app->add($item['middleware']);
            } catch (\Throwable $e) {
                $container->get(Logger::class)->error(sprintf("Plugin '%s' middleware skipped: %s", $name, $e->getMessage()));
            }
        }
    }

    private static function registerRoutes(App $app): void
    {
        $container = $app->getContainer();
        $roleMiddleware = fn (string $name) => $container->get('middleware.role')($name);
        $adminPath = $container->get('config')['adminPath'];
        $plugins   = $container->get(Plugins::class);
        $roles     = $container->get('roles');
        $logger    = $container->get(Logger::class);
        $searchLog = !empty($container->get('config')['search']['log']);

        $access     = $container->get(AccessPolicy::class);
        $visitor    = $container->get(Visitor::class);
        $pageAccess = new AccessMiddleware($access, $visitor, AccessMiddleware::PAGES);
        $mediaAccess = new AccessMiddleware($access, $visitor, AccessMiddleware::MEDIA);

        $app->get('/', [PageController::class, 'home'])->setName('home')->add($pageAccess);

        $app->group($adminPath, function ($group) use ($roleMiddleware, $plugins, $roles, $logger, $searchLog, $container) {
            $group->get('/setup', [SetupController::class, 'showSetup'])->setName('admin.setup');
            $group->post('/setup', [SetupController::class, 'setup']);
            $group->get('/login', [AuthController::class, 'showLogin'])->setName('admin.login');
            $group->post('/login', [AuthController::class, 'login']);
            $group->get('/login/2fa', [AuthController::class, 'showSecondFactor'])->setName('admin.login.2fa');
            $group->post('/login/2fa', [AuthController::class, 'secondFactor']);
            $group->post('/impersonation/stop', [UserController::class, 'stopImpersonation'])->setName('admin.impersonation.stop');
            $group->get('/forgot-password', [AuthController::class, 'showForgotPassword'])->setName('admin.forgot-password');
            $group->post('/forgot-password', [AuthController::class, 'forgotPassword']);
            $group->get('/reset-password', [AuthController::class, 'showResetPassword'])->setName('admin.reset-password');
            $group->post('/reset-password', [AuthController::class, 'resetPassword']);

            $group->group('', function ($authed) use ($roleMiddleware, $plugins, $roles, $logger, $searchLog) {
                $authed->post('/logout', [AuthController::class, 'logout'])->setName('admin.logout');
                // Asked by the edit forms before a save (unsaved.js); signed out, AuthMiddleware answers.
                $authed->get(AuthMiddleware::STATUS_PATH, [AuthController::class, 'status'])->setName('admin.login.status');
                $authed->get('', [DashboardController::class, 'index'])->setName('admin.dashboard');
                $authed->get('/', [DashboardController::class, 'index']);
                $authed->get('/dashboard/box/{plugin}/{id}', [DashboardController::class, 'box'])->setName('admin.dashboard.box');
                $authed->get('/dashboard/edit', [\Station0\Controller\Admin\DashboardEditController::class, 'form'])->setName('admin.dashboard.edit');
                $authed->post('/dashboard/edit', [\Station0\Controller\Admin\DashboardEditController::class, 'save'])->setName('admin.dashboard.save');
                $authed->post('/dashboard/reset', [\Station0\Controller\Admin\DashboardEditController::class, 'reset'])->setName('admin.dashboard.reset');
                $authed->post('/dashboard/keep', [\Station0\Controller\Admin\DashboardEditController::class, 'keep'])->setName('admin.dashboard.keep');

                $authed->get('/pages', [AdminPageController::class, 'index'])->setName('admin.pages.index');
                $authed->get('/pages/new', [AdminPageController::class, 'createForm'])->setName('admin.pages.new');
                $authed->get('/pages/templates', [AdminPageController::class, 'templatesForParent'])->setName('admin.pages.templates');
                $authed->post('/pages/create', [AdminPageController::class, 'store'])->setName('admin.pages.store');
                $authed->post('/pages/reorder', [AdminPageController::class, 'reorder'])->setName('admin.pages.reorder');
                $authed->get('/pages/{path:.+}/edit', [AdminPageController::class, 'editForm'])->setName('admin.pages.edit');
                $authed->post('/pages/{path:.+}/update', [AdminPageController::class, 'update'])->setName('admin.pages.update');
                $authed->post('/pages/{path:.+}/delete', [AdminPageController::class, 'delete'])->setName('admin.pages.delete');
                // Pending revisions (0.57): publish / return / discard (ContentRights in the controller).
                $authed->post('/pages/{path:.+}/revision', [AdminPageController::class, 'revision'])->setName('admin.pages.revision');
                // Previous versions (0.61, config `history`; 404 when it is off).
                $authed->get('/pages/{path:.+}/history', [AdminPageController::class, 'history'])->setName('admin.pages.history');
                $authed->post('/pages/{path:.+}/restore', [AdminPageController::class, 'restore'])->setName('admin.pages.restore');

                $authed->post('/upload', [UploadController::class, 'store'])->setName('admin.upload');
                $authed->post('/upload-collection', [UploadController::class, 'storeCollection'])->setName('admin.upload-collection');
                $authed->get('/media-meta', [\Station0\Controller\Admin\MediaMetaController::class, 'show'])->setName('admin.media-meta');
                $authed->post('/media-meta', [\Station0\Controller\Admin\MediaMetaController::class, 'save'])->setName('admin.media-meta.save');
                $authed->post('/paste', [\Station0\Controller\Admin\PasteController::class, 'convert'])->setName('admin.paste');
                $authed->post('/paste/import', [\Station0\Controller\Admin\PasteController::class, 'import'])->setName('admin.paste-import');

                $authed->get('/collections', [CollectionController::class, 'index'])->setName('admin.collections.index');
                $authed->get('/groups/{group}', [AdminPageController::class, 'group'])->setName('admin.groups.show');
                // Deprecated (use /groups/{group}); removed in the next minor release.
                $authed->get('/collection-groups/{group}', [CollectionController::class, 'group'])->setName('admin.collections.group');
                $authed->get('/collections/{name}', [CollectionController::class, 'items'])->setName('admin.collections.items');
                $authed->get('/collections/{name}/new', [CollectionController::class, 'createForm'])->setName('admin.collections.new');
                $authed->post('/collections/{name}/create', [CollectionController::class, 'store'])->setName('admin.collections.store');
                $authed->get('/collections/{name}/{slug}/edit', [CollectionController::class, 'editForm'])->setName('admin.collections.edit');
                $authed->post('/collections/{name}/{slug}/update', [CollectionController::class, 'update'])->setName('admin.collections.update');
                $authed->post('/collections/{name}/{slug}/delete', [CollectionController::class, 'delete'])->setName('admin.collections.delete');
                $authed->post('/collections/{name}/{slug}/revision', [CollectionController::class, 'revision'])->setName('admin.collections.revision');
                $authed->get('/collections/{name}/{slug}/history', [CollectionController::class, 'history'])->setName('admin.collections.history');
                $authed->post('/collections/{name}/{slug}/restore', [CollectionController::class, 'restore'])->setName('admin.collections.restore');

                $authed->get('/tasks', [TaskController::class, 'index'])->setName('admin.tasks.index');
                $authed->get('/tasks/{name}', [TaskController::class, 'show'])->setName('admin.tasks.show');
                $authed->post('/tasks/{name}/run', [TaskController::class, 'run'])->setName('admin.tasks.run');
                $authed->get('/tasks/{name}/runs/{id}', [TaskController::class, 'runStatus'])->setName('admin.tasks.run-status');

                $authed->get('/search', [\Station0\Controller\Admin\SearchController::class, 'search'])->setName('admin.search');
                if ($searchLog) {
                    $authed->get('/search-log', [\Station0\Controller\Admin\SearchLogController::class, 'index'])->setName('admin.search-log');
                    $authed->post('/search-log/clear', [\Station0\Controller\Admin\SearchLogController::class, 'clear'])
                        ->setName('admin.search-log.clear')->add($roleMiddleware('chief-editor'));
                }

                // The signed-in user's own account (any admin role).
                $authed->get('/profile', [\Station0\Controller\Admin\ProfileController::class, 'show'])->setName('admin.profile');
                $authed->post('/profile/password', [\Station0\Controller\Admin\ProfileController::class, 'updatePassword'])->setName('admin.profile.password');
                $authed->post('/profile/appearance', [\Station0\Controller\Admin\ProfileController::class, 'updateAppearance'])->setName('admin.profile.appearance');
                $authed->post('/profile/2fa/start', [\Station0\Controller\Admin\ProfileController::class, 'startTwoFactor'])->setName('admin.profile.2fa.start');
                $authed->post('/profile/2fa/confirm', [\Station0\Controller\Admin\ProfileController::class, 'confirmTwoFactor'])->setName('admin.profile.2fa.confirm');
                $authed->post('/profile/2fa/cancel', [\Station0\Controller\Admin\ProfileController::class, 'cancelTwoFactor'])->setName('admin.profile.2fa.cancel');
                $authed->post('/profile/2fa/disable', [\Station0\Controller\Admin\ProfileController::class, 'disableTwoFactor'])->setName('admin.profile.2fa.disable');
                $authed->post('/profile/2fa/recovery', [\Station0\Controller\Admin\ProfileController::class, 'renewRecoveryCodes'])->setName('admin.profile.2fa.recovery');
                $authed->post('/profile/2fa/trusted/forget', [\Station0\Controller\Admin\ProfileController::class, 'forgetTrusted'])->setName('admin.profile.2fa.trusted');

                $authed->group('/users', function ($admin) {
                    $admin->get('', [UserController::class, 'index'])->setName('admin.users.index');
                    $admin->get('/new', [UserController::class, 'createForm'])->setName('admin.users.new');
                    $admin->post('', [UserController::class, 'store'])->setName('admin.users.store');
                    $admin->get('/{id}/edit', [UserController::class, 'edit'])->setName('admin.users.edit');
                    $admin->post('/{id}/update', [UserController::class, 'update'])->setName('admin.users.update');
                    $admin->post('/{id}/suspend', [UserController::class, 'suspend'])->setName('admin.users.suspend');
                    $admin->post('/{id}/restore', [UserController::class, 'restore'])->setName('admin.users.restore');
                    $admin->post('/{id}/delete', [UserController::class, 'delete'])->setName('admin.users.delete');
                    $admin->post('/{id}/reset-link', [UserController::class, 'sendLink'])->setName('admin.users.reset-link');
                    $admin->post('/{id}/2fa-reset', [UserController::class, 'resetTwoFactor'])->setName('admin.users.2fa-reset');
                })->add($roleMiddleware('chief-editor'));
                $authed->post('/users/{id}/impersonate', [UserController::class, 'impersonate'])
                    ->setName('admin.users.impersonate')
                    ->add($roleMiddleware('admin'));

                $authed->get('/settings', [SettingsController::class, 'index'])
                    ->setName('admin.settings')
                    ->add($roleMiddleware('admin'));
                $authed->post('/settings/check-databases', [SettingsController::class, 'checkDatabases'])
                    ->setName('admin.settings.check-databases')
                    ->add($roleMiddleware('admin'));
                $authed->post('/settings/test-mail', [SettingsController::class, 'testMail'])
                    ->setName('admin.settings.test-mail')
                    ->add($roleMiddleware('admin'));
                $authed->get('/settings/unknown-blocks', [\Station0\Controller\Admin\UnknownBlocksController::class, 'index'])
                    ->setName('admin.settings.unknown-blocks')
                    ->add($roleMiddleware('admin'));
                $authed->post('/settings/unknown-blocks/remove', [\Station0\Controller\Admin\UnknownBlocksController::class, 'remove'])
                    ->setName('admin.settings.unknown-blocks.remove')
                    ->add($roleMiddleware('admin'));

                // Plugin settings pages: {adminPath}/{plugin}/settings (Registrar::settings()).
                foreach ($plugins->all('settings') as [$name, $item]) {
                    if (!isset($roles[$item['role']])) {
                        $logger->error(sprintf("Plugin '%s': settings page skipped, unknown role '%s'.", $name, $item['role']));
                        continue;
                    }
                    $authed->get('/' . $name . '/settings', fn ($request, $response) => $this
                        ->get(PluginSettingsController::class)->show($request, $response, $name))
                        ->setName('admin.plugin-settings.' . $name)
                        ->add($roleMiddleware($item['role']));
                    $authed->post('/' . $name . '/settings', fn ($request, $response) => $this
                        ->get(PluginSettingsController::class)->update($request, $response, $name))
                        ->add($roleMiddleware($item['role']));
                }

                // Plugin admin pages: {adminPath}/{plugin}/…, behind their role.
                foreach ($plugins->all('adminRoutes') as [$name, $item]) {
                    if (!isset($roles[$item['role']])) {
                        $logger->error(sprintf("Plugin '%s': admin routes skipped, unknown role '%s'.", $name, $item['role']));
                        continue;
                    }
                    $authed->group('/' . $name, $item['routes'])->add($roleMiddleware($item['role']));
                }
            })->add(function ($request, $handler) use ($container) {
                // Image shrink jobs a stopped process left behind (0.51):
                // finished after this signed-in admin response. One glob when idle.
                $response = $handler->handle($request);
                $container->get(\Station0\Service\ImageShrink::class)->resume();
                return $response;
            })->add(AuthMiddleware::class);
        });

        // Admin static assets (CSS, JS; third-party libraries in vendor/) served
        // from the library package — no auth required. Asked with the current
        // `?v=` cache-buster they never change: cached for a year.
        $app->get($adminPath . '/assets/{file:(?:vendor/)?[a-z0-9][a-z0-9._-]*}', function ($request, $response, $args) use ($container) {
            $root     = $container->get('station0Root');
            $filePath = $root . '/admin/assets/' . $args['file'];
            $ext      = pathinfo($filePath, PATHINFO_EXTENSION);
            if (!in_array($ext, ['css', 'js'], true) || !is_file($filePath)) {
                return $response->withStatus(404);
            }
            $mime = $ext === 'css' ? 'text/css' : 'application/javascript';
            $current = ($request->getQueryParams()['v'] ?? '') === self::assetVersion($root);
            $response->getBody()->write((string) file_get_contents($filePath));
            return $response
                ->withHeader('Content-Type', $mime . '; charset=utf-8')
                ->withHeader('Cache-Control', $current ? 'public, max-age=31536000, immutable' : 'public, max-age=86400');
        })->setName('admin.assets');

        // Page-local assets — must precede the page catch-all below.
        $app->get('/media/{path:.+}', [AssetController::class, 'show'])->setName('media.show')->add($mediaAccess);
        $app->get('/thumb/{spec}/{sig}/{path:.+}', [AssetController::class, 'thumb'])->setName('media.thumb')->add($mediaAccess);

        // Member sign-in on the public site — only when `access.loginPath` is set.
        $loginPath = $access->loginPath();
        if ($loginPath !== null) {
            $app->get($loginPath, [MemberAuthController::class, 'show'])->setName('member.login');
            $app->post($loginPath, [MemberAuthController::class, 'login']);
            $app->post($loginPath . '/link', [MemberAuthController::class, 'requestLink'])->setName('member.link');
            $app->get($loginPath . '/link', [MemberAuthController::class, 'followLink']);
            $app->post($loginPath . '/password', [MemberAuthController::class, 'setPassword'])->setName('member.password');
            $app->post($loginPath . '/delete', [MemberAuthController::class, 'deleteAccount'])->setName('member.delete');
            $app->post($loginPath . '/email', [MemberAuthController::class, 'requestEmail'])->setName('member.email');
            $app->get($loginPath . '/email/confirm', [MemberAuthController::class, 'showEmailLink']);
            $app->post($loginPath . '/email/confirm', [MemberAuthController::class, 'confirmEmail'])->setName('member.email.confirm');
            $app->post($loginPath . '/logout', [MemberAuthController::class, 'logout'])->setName('member.logout');
        }

        // Plugin public routes, before site actions and the catch-all.
        foreach ($plugins->all('publicRoutes') as [, $routes]) {
            $routes($app);
        }

        self::registerActions($app);

        // Catch-all for public pages — multi-segment paths like /about/team (registered last)
        $app->get('/{slug:.+}', [PageController::class, 'show'])->setName('page.show')->add($pageAccess);
    }

    /** Site actions (site/actions/*.php) — see ActionRegistry. */
    private static function registerActions(App $app): void
    {
        $container = $app->getContainer();
        $logger    = $container->get(Logger::class);

        foreach ($container->get(ActionRegistry::class)->all() as $action) {
            if ($action['error'] !== null) {
                $logger->error('Site action skipped: ' . $action['error']);
                continue;
            }
            $app->map($action['methods'], $action['path'], function ($request, $response) use ($action, $container) {
                // Actions keep state and flashes in the session.
                $container->get(Session::class)->start();
                $visitor = $container->get(Visitor::class);
                if ($action['access'] === AccessPolicy::MEMBERS && !$visitor->isAuthenticated()) {
                    $response->getBody()->write('Forbidden');
                    return $response->withStatus(403)->withHeader('Cache-Control', 'no-store');
                }
                $ctx = new ActionContext(
                    $action['name'],
                    $request,
                    $container->get(Twig::class),
                    $container->get('config'),
                    $visitor,
                    $container->get(Members::class),
                    $container->get(RateLimiter::class),
                    $container->get(ContentRepository::class),
                    $container->get(CollectionRepository::class),
                    $container->get(MailerService::class),
                    $container->get(Logger::class),
                    $_SESSION,
                );
                $result = ($action['handler'])($ctx);
                return $result instanceof \Psr\Http\Message\ResponseInterface ? $result : $ctx->back();
            })->setName('action.' . $action['name']);
        }
    }

    /**
     * Title collation of a single-language site (A–Z child order):
     * `locale` (e.g. `cs_CZ`), else `admin_locale`. Multilingual sites use
     * each language's `locale`.
     */
    private static function collated(array $config, ContentRepository $repo): ContentRepository
    {
        $repo->setCollation((string) ($config['locale'] ?? $config['admin_locale'] ?? ''));
        return $repo;
    }

    /**
     * The admin's interface language (`admin_locale`) when it is also a
     * content language of the site, else '' (the default content language).
     */
    /** Installed station0 version (`0.16.0`, `dev-main`), `dev` when unknown. */
    /**
     * Cache-buster of the admin assets (`?v=`): package version + the newest
     * mtime under admin/assets/ (vendored libraries included).
     */
    /**
     * Config `admin.require2fa`: false (default) | true (every admin account)
     * | role names (that role and the roles above it), also as a comma list.
     *
     * @return list<string>|bool
     */
    /**
     * Days a browser may skip the 2FA code after "Trust this device"
     * (config `admin.trustDays`, default 30; 0 = the option is not offered).
     */
    public static function trustDays(array $config): int
    {
        $days = $config['admin']['trustDays'] ?? \Station0\Service\TrustedDevices::DEFAULT_DAYS;
        return is_numeric($days) ? max(0, min(365, (int) $days)) : \Station0\Service\TrustedDevices::DEFAULT_DAYS;
    }

    /** Config `admin.pasteImport` (default true): remote images of a paste may be imported. */
    public static function pasteImport(array $config): bool
    {
        return ($config['admin']['pasteImport'] ?? true) !== false;
    }

    public static function require2fa(array $config): array|bool
    {
        $value = $config['admin']['require2fa'] ?? false;
        if (is_bool($value)) {
            return $value;
        }
        $list = is_array($value) ? $value : explode(',', (string) $value);
        return array_values(array_filter(array_map(fn ($r) => trim((string) $r), $list), fn ($r) => $r !== ''));
    }

    /**
     * Key of the encrypted TOTP seeds: config `admin.twoFactorKey`, else env
     * `TWO_FACTOR_KEY`, else `writable/2fa.key` (generated once, next to
     * `thumbs.key`). Null without libsodium (seeds then stay plain text).
     * A lost / changed key: accounts sign in with a recovery code and set
     * 2FA up again, or get a 2FA reset.
     */
    public static function twoFactorBox(array $config, ?Logger $logger = null): ?\Station0\Support\SecretBox
    {
        if (!\Station0\Support\SecretBox::available()) {
            return null;
        }
        try {
            $key = trim((string) ($config['admin']['twoFactorKey'] ?? ''));
            if ($key === '') {
                $env = getenv('TWO_FACTOR_KEY');
                $key = trim($env !== false && $env !== '' ? $env : (string) ($_ENV['TWO_FACTOR_KEY'] ?? ''));
            }
            if ($key === '') {
                $key = \Station0\Support\KeyFile::loadOrCreate(dirname($config['paths']['cache']) . '/2fa.key');
            }
            return new \Station0\Support\SecretBox($key);
        } catch (\Throwable $e) {
            $logger?->error('Two-factor key unusable: ' . $e->getMessage());
            return null;
        }
    }

    /** Issuer in the authenticator app: the site name, else the host of `baseUrl`. */
    public static function twoFactorIssuer(array $config): string
    {
        $name = trim((string) ($config['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        return (string) (parse_url((string) ($config['baseUrl'] ?? ''), PHP_URL_HOST) ?: 'station0');
    }

    public static function assetVersion(string $station0Root): string
    {
        static $memo = [];
        if (!isset($memo[$station0Root])) {
            $mtime = 0;
            foreach ([...(glob($station0Root . '/admin/assets/*') ?: []), ...(glob($station0Root . '/admin/assets/vendor/*') ?: [])] as $file) {
                $mtime = max($mtime, (int) @filemtime($file));
            }
            $memo[$station0Root] = substr(sha1(self::packageVersion() . '|' . $mtime), 0, 10);
        }
        return $memo[$station0Root];
    }

    public static function packageVersion(): string
    {
        if (class_exists(\Composer\InstalledVersions::class)
            && \Composer\InstalledVersions::isInstalled('lexislav/station0')) {
            return (string) (\Composer\InstalledVersions::getPrettyVersion('lexislav/station0') ?? 'dev');
        }
        return 'dev';
    }

    private static function adminContentLanguage(array $config, Languages $languages): string
    {
        $locale = strtolower((string) ($config['admin_locale'] ?? 'en'));
        return $languages->has($locale) && !$languages->isDefault($locale) ? $locale : '';
    }

    /**
     * Normalized schema fields of a block type, for block fields shared across
     * languages (BlockMerge). Resolved on use: BlockRegistry needs Twig.
     *
     * @return \Closure(string): list<array<string, mixed>>
     */
    private static function blockFields(\Psr\Container\ContainerInterface $c): \Closure
    {
        return static fn (string $type): array => \Station0\Support\FieldSchema::normalize(
            (array) ($c->get(BlockRegistry::class)->schema($type)['fields'] ?? []),
        );
    }

    /**
     * Thumbnail service from the optional `thumbs` config section:
     *   secret   — signing key (default: generated once into writable/thumbs.key,
     *              outside cache/ so clearing the cache keeps rendered URLs valid)
     *   static   — true: write thumbnails under public/thumb/ for the web server
     *   format   — 'webp': convert thumbnails to WebP by default
     *   markdown — max width of markdown images in text blocks (0 = off)
     * Static thumbnails bypass PHP, so with $access they are never written for
     * members-only media (those stay in the cache, behind the gate).
     * Shared with bin/console.
     */
    /**
     * The compiled content index of pages + collections, kept in
     * `paths.cache` (`content-index.php`). `index.check` in the site config:
     * `mtime` (default — hand edits are picked up) or `version` (trusted until
     * a write through the app or `console cache:clear`). Shared with bin/console.
     */
    public static function contentIndex(array $config, ?Languages $languages = null, ?LoggerInterface $logger = null): ContentIndex
    {
        return new ContentIndex(
            $config['paths']['content'] . '/pages',
            $config['paths']['content'] . '/collections',
            $languages ?? Languages::fromConfig($config),
            $config['paths']['templates'],
            $logger,
            $config['paths']['cache'],
            ContentIndex::checkMode($config['index']['check'] ?? null),
        );
    }

    /**
     * The full-text index (writable/cache/search.sqlite) over the container's
     * content index and repositories. Shared with bin/console (search:rebuild).
     */
    public static function searchIndex(array $config, \Psr\Container\ContainerInterface $c): \Station0\Service\SearchIndex
    {
        return self::documentIndex(\Station0\Service\SearchIndex::class, $config, $c);
    }

    /**
     * The reverse-relation store (writable/cache/relations.sqlite) over the
     * container's content index and repositories. Shared with bin/console
     * (relations:rebuild).
     */
    public static function relationIndex(array $config, \Psr\Container\ContainerInterface $c): \Station0\Service\RelationIndex
    {
        return self::documentIndex(\Station0\Service\RelationIndex::class, $config, $c);
    }

    /**
     * @template T of \Station0\Service\DocumentIndex
     * @param class-string<T> $class
     * @return T
     */
    private static function documentIndex(string $class, array $config, \Psr\Container\ContainerInterface $c): \Station0\Service\DocumentIndex
    {
        $blockFields = self::blockFields($c);
        // An unreadable schema is unknown to the indexes, not empty.
        $readable = static function (?string $error): void {
            if ($error !== null) {
                throw new \RuntimeException($error);
            }
        };
        return new $class(
            $c->get(ContentIndex::class),
            $c->get(ContentRepository::class),
            $c->get(CollectionRepository::class),
            $config['paths']['cache'] . '/' . $class::FILE,
            function (string $kind, string $name) use ($c, $blockFields, $readable): array {
                if ($kind === 'block') {
                    $readable($c->get(BlockRegistry::class)->unreadable($name));
                    return $blockFields($name);
                }
                $templates = $c->get(TemplateBlocks::class);
                if ($kind === 'columns') {
                    // Types a Layout column renders on pages of the template (0.60).
                    return $templates->columns($name)['allowed'];
                }
                $readable($templates->unreadable($name));
                return $templates->fields($name);
            },
            $config['paths']['templates'],
            $c->get(Languages::class),
            $c->get(Logger::class),
            \Station0\Support\Sqlite::options($config),
            $class === \Station0\Service\SearchIndex::class ? $c->get(\Station0\Plugin\Plugins::class)->searchFields() : [],
        );
    }

    /** The check of the site's SQLite files: `console sqlite:check` and Settings → Databases. */
    public static function sqliteCheck(array $config): \Station0\Support\SqliteCheck
    {
        $analytics = $config['plugins']['analytics'] ?? null;
        return new \Station0\Support\SqliteCheck(
            $config['paths']['cache'],
            \Station0\Support\Sqlite::options($config),
            $config['paths']['logs'] . '/app.log',
            !empty($config['tasks']['php']) ? (string) $config['tasks']['php'] : \Station0\Support\SqliteCheck::DETECT_PHP,
            accounts: $config['paths']['db'] ?? null,
            others: is_array($analytics) && is_string($analytics['db'] ?? null) && trim($analytics['db']) !== '' ? [trim($analytics['db'])] : [],
        );
    }

    /**
     * The generated signing key of `|thumb` URLs. Built for every public page,
     * so an unreadable or uncreatable file must not end in a 500: a fixed
     * stand-in (the same in every request, else no thumbnail URL would match)
     * signs until the file works.
     */
    private static function thumbKey(array $config): string
    {
        $file = dirname($config['paths']['cache']) . '/thumbs.key';
        try {
            return \Station0\Support\KeyFile::loadOrCreate($file);
        } catch (\RuntimeException $e) {
            error_log('station0: thumbnail key: ' . $e->getMessage());
            return hash('sha256', 'station0-thumbs|' . $file);
        }
    }

    public static function thumbService(array $config, MediaService $media, ?AccessPolicy $access = null): ThumbService
    {
        $thumbs = $config['thumbs'] ?? [];
        $public = self::publicDir($config);
        return new ThumbService(
            $media,
            $config['paths']['cache'],
            (string) ($thumbs['secret'] ?? self::thumbKey($config)),
            !empty($thumbs['static']) ? $public : null,
            isset($thumbs['format']) ? (string) $thumbs['format'] : null,
            $access !== null ? fn (string $rel): bool => !$access->mediaRequiresMember($rel) : null,
        );
    }

    /** The `access` config as a policy (see AccessPolicy). Shared with bin/console. */
    public static function accessPolicy(array $config, ContentRepository $pages): AccessPolicy
    {
        return new AccessPolicy(
            (array) ($config['access'] ?? []),
            // `Access:` is structure (shared by all languages): read in the default one.
            fn (string $urlPath) => $pages->in('')->find($urlPath),
            $pages->index(),
        );
    }

    /**
     * Site timezone from the optional `timezone` config key (e.g. 'Europe/Prague').
     * Naive front-matter datetimes (PublishedAt, PublishAt, ExpireAt) are read
     * in this zone. Missing or invalid = PHP's default. Shared with bin/console.
     */
    public static function applyTimezone(array $config): void
    {
        $tz = trim((string) ($config['timezone'] ?? ''));
        if ($tz === '') {
            return;
        }
        try {
            new \DateTimeZone($tz);
        } catch (\Exception) {
            return;
        }
        date_default_timezone_set($tz);
    }

    /** Folder names tried, in order, when neither `paths.public` nor `PUBLIC_DIR` says. */
    public const PUBLIC_DIRS = ['public', 'www'];

    /**
     * The web root (document root with the front controller `index.php`):
     * static thumbnails, `thumbs:clear`, SEO image sizes. `paths.public` in
     * the site config, else env `PUBLIC_DIR` (absolute, or relative to the
     * project root, e.g. `www`), else the first of `PUBLIC_DIRS` holding an
     * `index.php`, else `public`.
     */
    public static function publicDir(array $config): string
    {
        $root = rtrim((string) ($config['paths']['projectRoot'] ?? dirname((string) $config['paths']['cache'], 2)), '/');
        $set  = trim((string) ($config['paths']['public'] ?? ''));
        if ($set === '') {
            $set = trim((string) ($_ENV['PUBLIC_DIR'] ?? getenv('PUBLIC_DIR') ?: ''));
        }
        if ($set !== '') {
            return rtrim(str_starts_with($set, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $set) === 1
                ? $set
                : $root . '/' . $set, '/\\');
        }
        foreach (self::PUBLIC_DIRS as $name) {
            if (is_file($root . '/' . $name . '/index.php')) {
                return $root . '/' . $name;
            }
        }
        return $root . '/public';
    }

    /**
     * Image shrinking (`media.shrink`, 0.51) — shared by the container and
     * `console assets:shrink` (no AfterResponse there: jobs run at once).
     * `paths.shrinkQueue` is internal (not a documented config key).
     */
    public static function imageShrink(array $config, ?\Station0\Support\AfterResponse $after, ?\Psr\Log\LoggerInterface $logger): \Station0\Service\ImageShrink
    {
        $media = is_array($config['media'] ?? null) ? $config['media'] : [];
        return new \Station0\Service\ImageShrink(
            \Station0\Service\ImageShrink::settings($media['shrink'] ?? null),
            $config['paths']['shrinkQueue'] ?? $config['paths']['cache'] . '/media-shrink',
            $config['paths']['content'],
            $after,
            $logger,
        );
    }

    /**
     * Fills `paths.public` (see publicDir()) once after the config is
     * loaded, so every consumer sees the same web root. Creates the runtime
     * dirs.
     */
    public static function preparePaths(array $config): array
    {
        $config['paths']['public'] = self::publicDir($config);
        foreach ([$config['paths']['cache'], $config['paths']['sessions'], $config['paths']['logs']] as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
        return $config;
    }

    private static function findProjectRoot(string $packageRoot): string
    {
        // Real vendor install: path ends with vendor/<vendor>/<package>
        if (basename(dirname(dirname($packageRoot))) === 'vendor') {
            return dirname($packageRoot, 3);
        }
        // Symlinked dev install or direct clone: walk up from CWD.
        // PHP's built-in server sets CWD to the served file's directory (e.g. public/),
        // so we may need to climb one or two levels to find the project root.
        $dir = (string) getcwd();
        while ($dir !== '' && $dir !== dirname($dir)) {
            if (is_dir($dir . '/vendor') && is_file($dir . '/composer.json')) {
                return $dir;
            }
            $dir = dirname($dir);
        }
        // Last resort: package root itself (e.g. running tests inside the library)
        return $packageRoot;
    }
}
