<?php

declare(strict_types=1);

namespace Station0\Plugin;

use Psr\Container\ContainerInterface;
use Psr\Http\Server\MiddlewareInterface;

/**
 * What a plugin's register() declares. Every method only records; Bootstrap
 * and bin/console apply the declarations (see Plugins).
 *
 * Runtime callbacks (listeners, resolvers, Twig functions, panel data,
 * commands, `when`) reach services through get(), which works once the
 * container is built:
 *
 *   $r->on('page.saved', fn (array $e) => $r->get(MyStore::class)->touch($e['path']));
 *
 * Invalid declarations throw \InvalidArgumentException; the plugin is then
 * logged and skipped as a whole.
 */
final class Registrar
{
    public const TARGET_PATTERN = '/^(page|collectionItem)(?::([^@]+))?(?:@([A-Za-z0-9_-]+))?$/';

    /** Setting field types (scalar options; uploads and lists are not supported yet). */
    public const SETTING_TYPES = ['text', 'textarea', 'number', 'boolean', 'color', 'select'];

    /** Those a dashboard widget's box can have (0.65). */
    public const WIDGET_SETTING_TYPES = ['text', 'number', 'boolean', 'select'];

    /** Where the page form shows a pageFields() section (0.68.4): SEO tab, right column, first content tab. */
    public const FIELD_PLACEMENTS = ['seo', 'meta', 'content'];

    /** An option key or a dot path to a nested one. */
    public const SETTING_PATTERN = '/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)*$/';

    private ?ContainerInterface $container = null;

    /** @var array<string, callable> */
    private array $services = [];
    /** @var list<callable> */
    private array $publicRoutes = [];
    /** @var list<array{routes: callable, role: string}> */
    private array $adminRoutes = [];
    /** @var list<array{middleware: string|MiddlewareInterface|\Closure, when: ?\Closure}> */
    private array $middleware = [];
    /** @var list<array{string, callable}> */
    private array $listeners = [];
    /** @var list<callable> */
    private array $notFound = [];
    /** @var list<array{name: string, callable: callable, options: array}> */
    private array $twigFunctions = [];
    /** @var list<array{name: string, callable: callable, options: array}> */
    private array $twigFilters = [];
    /** @var array<string, mixed> */
    private array $twigGlobals = [];
    /** @var array<string, string> namespace ⇒ dir */
    private array $templates = [];
    /** @var list<array{id: string, label: string, url: string, role: string, icon: ?string}> */
    private array $nav = [];
    /** @var list<array> */
    private array $panels = [];
    /** @var list<array> */
    private array $badges = [];
    /** @var list<array{id: string, label: string, template: string, data: callable, role: ?string, size: string, lazy: bool, settings: list<array<string, mixed>>, optional: bool}> */
    private array $widgets = [];
    /** @var array<string, array{handler: callable, help: string}> */
    private array $commands = [];
    /** @var array<string, string> id ⇒ SQL */
    private array $migrations = [];
    /** @var array<string, array<string, string>> locale ⇒ key ⇒ text */
    private array $translations = [];
    /** @var list<callable> */
    private array $head = [];
    /** @var list<array{target: string, id: string, label: string, fields: list<array<string, mixed>>, role: ?string, placement: string}> */
    private array $pageFields = [];
    /** @var list<array{target: string, field: string, value: callable}> */
    private array $fieldDefaults = [];
    /** @var list<string|\Closure> */
    private array $reservedPaths = [];
    /** @var array{fields: list<array<string, mixed>>, role: string, label: ?string}|null */
    private ?array $settings = null;

    public function __construct(
        private readonly Plugin $plugin,
        private readonly string $adminPath = '/admin',
    ) {}

    public function name(): string
    {
        return $this->plugin->name();
    }

    public function plugin(): Plugin
    {
        return $this->plugin;
    }

    /** URL of the plugin's admin routes: {adminPath}/{name}{path}. */
    public function adminUrl(string $path = ''): string
    {
        return $this->adminPath . '/' . $this->name() . $path;
    }

    // ── Declarations ─────────────────────────────────────────────────────

    /** A container entry; $factory gets the container, like core definitions. */
    public function service(string $id, callable $factory): self
    {
        $this->services[$id] = $factory;
        return $this;
    }

    /**
     * Public routes, registered before the page catch-all:
     * fn (\Slim\Interfaces\RouteCollectorProxyInterface $app) => $app->get('/feed.xml', …)
     */
    public function publicRoutes(callable $routes): self
    {
        $this->publicRoutes[] = $routes;
        return $this;
    }

    /**
     * Admin routes under {adminPath}/{name}, behind the admin sign-in and
     * the role ('admin' always passes): fn ($group) => $group->get('', …)
     */
    public function adminRoutes(callable $routes, string $role = 'admin'): self
    {
        $this->adminRoutes[] = ['routes' => $routes, 'role' => $role];
        return $this;
    }

    /**
     * Global middleware: a container id / class name, an instance, or a Slim
     * closure fn ($request, $handler). It wraps routing (outside it, inside
     * the CSRF guard and visitor middleware); the first declared runs first.
     * $when is called once at boot — false leaves the middleware out entirely.
     */
    public function middleware(string|MiddlewareInterface|\Closure $middleware, ?\Closure $when = null): self
    {
        $this->middleware[] = ['middleware' => $middleware, 'when' => $when];
        return $this;
    }

    /**
     * Content event listener, pattern as for site task hooks (`page.*`,
     * `page.saved:/blog`, `collection.item.saved:products`), see Events.
     *
     * @param callable(array $payload, string $event): mixed $listener
     */
    public function on(string $pattern, callable $listener): self
    {
        $this->listeners[] = [$pattern, $listener];
        return $this;
    }

    /**
     * Consulted before a page (or /media file) 404 / 410 is rendered; the
     * first resolver returning a Response wins.
     *
     * @param callable(\Psr\Http\Message\ServerRequestInterface, \Psr\Http\Message\ResponseInterface, string $path, int $status): ?\Psr\Http\Message\ResponseInterface $resolver
     */
    public function notFound(callable $resolver): self
    {
        $this->notFound[] = $resolver;
        return $this;
    }

    public function twigFunction(string $name, callable $callable, array $options = []): self
    {
        $this->twigFunctions[] = ['name' => $name, 'callable' => $callable, 'options' => $options];
        return $this;
    }

    public function twigFilter(string $name, callable $callable, array $options = []): self
    {
        $this->twigFilters[] = ['name' => $name, 'callable' => $callable, 'options' => $options];
        return $this;
    }

    public function twigGlobal(string $name, mixed $value): self
    {
        $this->twigGlobals[$name] = $value;
        return $this;
    }

    /** Twig namespace for the plugin's templates: templates('redirects', __DIR__ . '/templates') ⇒ @redirects/list.twig */
    public function templates(string $namespace, string $dir): self
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $namespace) || in_array($namespace, ['admin', '__main__'], true)) {
            throw new \InvalidArgumentException("Invalid template namespace '{$namespace}'.");
        }
        $this->templates[$namespace] = $dir;
        return $this;
    }

    /**
     * Admin menu tab. $url is relative to the admin path (null = the plugin's
     * admin base, /{name}); $label may be a translation key. The tab's
     * `data-nav` id is "plugin-{name}" (then -2, -3 … for more tabs) —
     * pass it as `activeNav` from the plugin's pages.
     */
    public function adminNav(string $label, ?string $url = null, string $role = 'admin', ?string $icon = null): self
    {
        $n = count($this->nav);
        $this->nav[] = [
            'id'    => 'plugin-' . $this->name() . ($n > 0 ? '-' . ($n + 1) : ''),
            'label' => $label,
            'url'   => $url ?? '/' . $this->name(),
            'role'  => $role,
            'icon'  => $icon,
        ];
        return $this;
    }

    /**
     * A panel on the page / collection-item edit form. $target: `page`,
     * `page:/blog` (subtree), `page@article` (template), `collectionItem`,
     * `collectionItem:products` (wildcards). $data(?entity, array $user):
     * ?array is called when the form renders (null entity = new, unsaved
     * page / item; null result hides the panel) and must be cheap.
     * $template gets entity, data, csrf, panel and pluginUrl.
     */
    public function contentPanel(string $target, string $id, string $label, string $template, callable $data, ?string $role = null): self
    {
        $this->assertTarget($target);
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $id)) {
            throw new \InvalidArgumentException("Invalid panel id '{$id}'.");
        }
        $this->panels[] = [
            'target'   => $target,
            'id'       => $id,
            'label'    => $label,
            'template' => $template,
            'data'     => $data,
            'role'     => $role,
        ];
        return $this;
    }

    /**
     * Small info on a row in the Structure tree, a group view or a
     * collection's item list. $provider(entity): ?array{label, title?, tone?}
     * runs per row — keep it O(1). tone: info (default) | warn | danger.
     */
    public function contentBadge(string $target, callable $provider, ?string $role = null): self
    {
        $this->assertTarget($target);
        $this->badges[] = ['target' => $target, 'provider' => $provider, 'role' => $role];
        return $this;
    }

    /** Widget widths on the dashboard grid (`full` = the whole row). */
    public const WIDGET_SIZES = ['third', 'half', 'full'];

    /**
     * A widget on the admin dashboard. $data(array $user): ?array runs when
     * the dashboard renders (null result hides the widget; an exception is
     * logged and the widget left out) — keep it cheap. $template gets data,
     * widget {plugin, id, label, size} and pluginUrl. $label is a lang key
     * or plain text; $role null = everyone who may enter the admin.
     * $size: third | half (default) | full; below 761 px every widget is full.
     * $lazy: the box loads in a request of its own after the page — for data
     * that takes time; its template can't run scripts.
     * $settings (0.65): dict-form fields (WIDGET_SETTING_TYPES; a select may have
     * `options_from: streams`, its value is the page path) set per box in the
     * dashboard's edit mode. $data then gets the typed values as its second
     * argument, the template widget.settings, and the box can be placed more
     * than once.
     * $optional: only where somebody adds it, not on a dashboard nobody arranged.
     */
    public function dashboardWidget(string $id, string $label, string $template, callable $data, ?string $role = null, string $size = 'half', bool $lazy = false, array $settings = [], bool $optional = false): self
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $id)) {
            throw new \InvalidArgumentException("Invalid widget id '{$id}'.");
        }
        if (!in_array($size, self::WIDGET_SIZES, true)) {
            throw new \InvalidArgumentException("Invalid widget size '{$size}' (" . implode(', ', self::WIDGET_SIZES) . ').');
        }
        foreach ($this->widgets as $w) {
            if ($w['id'] === $id) {
                throw new \InvalidArgumentException("Duplicate widget id '{$id}'.");
            }
        }
        $this->widgets[] = [
            'id'       => $id,
            'label'    => $label,
            'template' => $template,
            'data'     => $data,
            'role'     => $role,
            'size'     => $size,
            'lazy'     => $lazy,
            'settings' => self::settingFields($settings, true),
            'optional' => $optional,
        ];
        return $this;
    }

    /**
     * `php vendor/bin/console <name> …`; $handler(list<string> $args): ?int
     * gets the arguments after the name and returns the exit code (null = 0).
     */
    public function command(string $name, callable $handler, string $help = ''): self
    {
        if (!preg_match('/^[a-z0-9][a-z0-9:_-]*$/', $name)) {
            throw new \InvalidArgumentException("Invalid command name '{$name}'.");
        }
        $this->commands[$name] = ['handler' => $handler, 'help' => $help];
        return $this;
    }

    /**
     * SQLite schema change, applied once when the database is first opened
     * in a request (tracked in `station0_migrations` as "{name}.{id}").
     * Never edit a shipped migration — add a new id.
     */
    public function migration(string $id, string $sql): self
    {
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $id) || isset($this->migrations[$id])) {
            throw new \InvalidArgumentException("Invalid or duplicate migration id '{$id}'.");
        }
        $this->migrations[$id] = $sql;
        return $this;
    }

    /** Admin translations, merged under the core ones: ['en' => [...], 'cs' => [...]]. */
    public function translations(array $byLocale): self
    {
        foreach ($byLocale as $locale => $strings) {
            $this->translations[(string) $locale] = array_merge($this->translations[(string) $locale] ?? [], (array) $strings);
        }
        return $this;
    }

    /**
     * Markup for the public page `<head>`: the core Twig function
     * `head_tags()` (always defined, '' without contributors) joins every
     * contributor's output in plugin order. $fn(array $context): ?string gets
     * `page` (?Page), `fields`, `status` (200, or 404 / 410 on error pages),
     * `preview`, `path` (request path), `lang`, `request` (?ServerRequest) and
     * `vars` (the calling template's whole context). Return HTML — escape
     * every value; a throwing contributor is logged and left out.
     */
    public function head(callable $fn): self
    {
        $this->head[] = $fn;
        return $this;
    }

    /**
     * A section of fields inside the page edit form, saved with the page.
     * $schema is dict-form like a template's `fields:` (same types, `translate:
     * false` = shared by all languages). Values live in front matter under the
     * plugin's prefix: field `description` of plugin `seo` ⇒ `Seo_description`
     * (PluginFields::prefix()); read them with PluginFields::values().
     * A select's `options` may be a closure returning them (LazyOptions): run
     * only for users who see the field, when a form or comparison needs them.
     * $target: `page`, `page:/path` (subtree), `page@template`; a new page
     * only matches `page` and `page@template`. $role: who sees and saves
     * the section (null = every admin user). $placement (FIELD_PLACEMENTS):
     * `seo` = the "SEO & sharing" tab, `meta` = a card in the right column,
     * `content` = the first content tab, under the template's own fields.
     */
    public function pageFields(string $target, string $id, string $label, array $schema, ?string $role = null, string $placement = 'seo'): self
    {
        $this->assertTarget($target);
        if (!str_starts_with($target, 'page')) {
            throw new \InvalidArgumentException("Plugin fields target pages only (got '{$target}').");
        }
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $id)) {
            throw new \InvalidArgumentException("Invalid field section id '{$id}'.");
        }
        if (!in_array($placement, self::FIELD_PLACEMENTS, true)) {
            throw new \InvalidArgumentException("Unknown placement '{$placement}' of field section '{$id}' (use " . implode(', ', self::FIELD_PLACEMENTS) . ').');
        }
        $fields = \Station0\Support\FieldSchema::normalize($schema);
        $taken  = [];
        foreach ($this->pageFields as $section) {
            if ($section['id'] === $id) {
                throw new \InvalidArgumentException("Duplicate field section id '{$id}'.");
            }
            foreach ($section['fields'] as $f) {
                $taken[strtolower((string) $f['name'])] = true;
            }
        }
        foreach ($fields as $field) {
            $name = (string) $field['name'];
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $name)) {
                throw new \InvalidArgumentException("Invalid field name '{$name}' in section '{$id}'.");
            }
            if (isset($taken[strtolower($name)])) {
                throw new \InvalidArgumentException("Duplicate field name '{$name}' (field names are case-insensitive).");
            }
            $taken[strtolower($name)] = true;
            self::assertOptions($field, $name);
        }
        if ($fields === []) {
            throw new \InvalidArgumentException("Field section '{$id}' has no fields.");
        }
        $this->pageFields[] = ['target' => $target, 'id' => $id, 'label' => $label, 'fields' => $fields, 'role' => $role, 'placement' => $placement];
        return $this;
    }

    /** A function supplying options belongs to a select without another source (sub-fields of a list too). */
    private static function assertOptions(array $field, string $name): void
    {
        if (($field['options'] ?? null) instanceof \Closure && (($field['type'] ?? 'text') !== 'select' || isset($field['options_from']))) {
            throw new \InvalidArgumentException("Field '{$name}': an options function needs the type 'select' and no options_from.");
        }
        foreach (is_array($field['item_fields'] ?? null) ? $field['item_fields'] : [] as $sub) {
            self::assertOptions($sub, $name . '.' . $sub['name']);
        }
    }

    /**
     * What a template's own page field (`fields:` of its manifest) starts with
     * on the new-page form, when that depends on who is signed in.
     * $target: `page` or `page@template` (a new page has no path yet).
     * $value(array $user) gets the signed-in user (`id`, `email`, `roles` …);
     * null = no opinion: the next plugin, then the field's `default`. A value
     * the field can't hold (an option it doesn't offer) and an exception are
     * logged and count as null. It runs whenever the form opens — keep it cheap.
     *
     * @param callable(array<string, mixed> $user): mixed $value
     */
    public function fieldDefault(string $target, string $field, callable $value): self
    {
        if (!preg_match('/^page(?:@[A-Za-z0-9_-]+)?$/D', $target)) {
            throw new \InvalidArgumentException("A field default targets 'page' or 'page@template' (got '{$target}').");
        }
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $field)) {
            throw new \InvalidArgumentException("Invalid field name '{$field}'.");
        }
        $this->fieldDefaults[] = ['target' => $target, 'field' => $field, 'value' => $value];
        return $this;
    }

    /**
     * Public paths the plugin answers (`/robots.txt`, `/sitemap.xml`): other
     * plugins must not take them over — the redirects plugin refuses rules
     * from them. A path also reserves everything below it; `*.md` reserves
     * every path with that file suffix (Plugins::isReserved()).
     *
     * A Closure stands for paths known only at runtime (a key file, an env
     * value): it is called when Plugins::reservedPaths() is asked and returns
     * a path, a list of paths or null. Invalid paths it returns are skipped.
     */
    public function reservePaths(string|\Closure ...$paths): self
    {
        foreach ($paths as $path) {
            if (!$path instanceof \Closure && !self::validReservedPath($path)) {
                throw new \InvalidArgumentException("Invalid reserved path '{$path}'.");
            }
            $this->reservedPaths[] = $path;
        }
        return $this;
    }

    /**
     * Options an admin may change in the admin, on the page
     * {adminPath}/{name}/settings (linked from Site Settings → Plugins).
     * $schema is dict-form like page fields; each key is the dot path of the
     * option it sets (`ai.training` ⇒ $options['ai']['training']).
     * Types: text, textarea, number, boolean, color, select (static
     * `options`); `help` adds a line under the input. Labels and help may be
     * translation keys.
     *
     * Stored values (site/content/_plugins/{name}.yaml) are merged into the
     * options before the plugin is constructed, so config() and register()
     * see them. A key set in site/config.php wins and is shown read-only.
     * Declare once per plugin; the path `/settings` under the plugin's admin
     * base is then taken.
     */
    public function settings(array $schema, string $role = 'admin', ?string $label = null): self
    {
        if ($this->settings !== null) {
            throw new \InvalidArgumentException('settings() may be declared only once.');
        }
        $fields = self::settingFields($schema);
        if ($fields === []) {
            throw new \InvalidArgumentException('settings() has no fields.');
        }
        $this->settings = ['fields' => $fields, 'role' => $role, 'label' => $label];
        return $this;
    }

    /**
     * A settings schema as a list of checked fields.
     *
     * @param bool $widget of a dashboard widget: flat names, selects also from the site's streams
     * @return list<array<string, mixed>>
     */
    private static function settingFields(array $schema, bool $widget = false): array
    {
        $fields = \Station0\Support\FieldSchema::normalize($schema);
        $seen   = [];
        foreach ($fields as $i => $field) {
            $name = (string) $field['name'];
            if (!preg_match(self::SETTING_PATTERN, $name) || ($widget && str_contains($name, '.'))) {
                throw new \InvalidArgumentException("Invalid setting name '{$name}' (" . ($widget ? 'letters, digits, _' : 'an option key or a dot path: ai.training') . ').');
            }
            foreach ($seen as $other => $_) {
                if ($other === $name || str_starts_with($other, $name . '.') || str_starts_with($name, $other . '.')) {
                    throw new \InvalidArgumentException("Setting '{$name}' overlaps '{$other}'.");
                }
            }
            $seen[$name] = true;
            $type  = (string) ($field['type'] ?? 'text');
            $types = $widget ? self::WIDGET_SETTING_TYPES : self::SETTING_TYPES;
            if (!in_array($type, $types, true)) {
                throw new \InvalidArgumentException("Setting '{$name}': type '{$type}' is not supported (" . implode(', ', $types) . ').');
            }
            if ($type === 'select') {
                if (!isset($field['options_from'])) {
                    $fields[$i]['options'] = self::selectOptions($field['options'] ?? null, $name);
                } elseif (!$widget) {
                    throw new \InvalidArgumentException("Setting '{$name}': options_from is not supported, list the options.");
                } elseif ($field['options_from'] !== 'streams') {
                    throw new \InvalidArgumentException("Setting '{$name}': options_from can only be 'streams'.");
                } else {
                    $fields[$i]['options'] = [];   // the user's streams, DashboardBoxes
                }
            }
            $fields[$i]['type']  = $type;
            $fields[$i]['label'] = (string) ($field['label'] ?? $name);
        }
        return $fields;
    }

    /**
     * Static select options as [{value, label}]: `[a, b]`, `{a: A}` or
     * `[{value, label}]`.
     *
     * @return list<array{value: string, label: string}>
     */
    private static function selectOptions(mixed $options, string $name): array
    {
        if (!is_array($options) || $options === []) {
            throw new \InvalidArgumentException("Setting '{$name}': a select needs options.");
        }
        $out = [];
        foreach ($options as $key => $option) {
            if (is_array($option)) {
                $value = (string) ($option['value'] ?? '');
                $out[] = ['value' => $value, 'label' => (string) ($option['label'] ?? $value)];
            } elseif (is_int($key)) {
                $out[] = ['value' => (string) $option, 'label' => (string) $option];
            } else {
                $out[] = ['value' => (string) $key, 'label' => (string) $option];
            }
        }
        return $out;
    }

    /** A `/path` (not `/` or `//…`) or a `*.ext` suffix. */
    public static function validReservedPath(string $path): bool
    {
        if (preg_match('/^\*\.[A-Za-z0-9]{1,10}$/', $path)) {
            return true;
        }
        return str_starts_with($path, '/') && !str_starts_with($path, '//') && $path !== '/';
    }

    // ── Runtime ──────────────────────────────────────────────────────────

    /** A container entry — only from runtime callbacks, not from register(). */
    public function get(string $id): mixed
    {
        return $this->container()->get($id);
    }

    public function container(): ContainerInterface
    {
        if ($this->container === null) {
            throw new \LogicException('The container is not built yet — call get() from runtime callbacks only.');
        }
        return $this->container;
    }

    /** @internal Bootstrap / bin/console */
    public function bind(ContainerInterface $container): void
    {
        $this->container = $container;
    }

    /** @internal everything declared, keyed by kind (see Plugins) */
    public function declarations(): array
    {
        return [
            'services'      => $this->services,
            'publicRoutes'  => $this->publicRoutes,
            'adminRoutes'   => $this->adminRoutes,
            'middleware'    => $this->middleware,
            'listeners'     => $this->listeners,
            'notFound'      => $this->notFound,
            'twigFunctions' => $this->twigFunctions,
            'twigFilters'   => $this->twigFilters,
            'twigGlobals'   => $this->twigGlobals,
            'templates'     => $this->templates,
            'nav'           => $this->nav,
            'panels'        => $this->panels,
            'badges'        => $this->badges,
            'widgets'       => $this->widgets,
            'commands'      => $this->commands,
            'migrations'    => $this->migrations,
            'translations'  => $this->translations,
            'head'          => $this->head,
            'pageFields'    => $this->pageFields,
            'fieldDefaults' => $this->fieldDefaults,
            'reservedPaths' => $this->reservedPaths,
            'settings'      => $this->settings === null ? [] : [$this->settings],
        ];
    }

    private function assertTarget(string $target): void
    {
        if (!preg_match(self::TARGET_PATTERN, $target)) {
            throw new \InvalidArgumentException("Invalid content target '{$target}' (page, page:/path, page@template, collectionItem, collectionItem:name).");
        }
    }
}
