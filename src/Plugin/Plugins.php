<?php

declare(strict_types=1);

namespace Station0\Plugin;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Station0\Service\AccessPolicy;
use Station0\Service\ActionRegistry;
use Station0\Service\CollectionItem;
use Station0\Service\Page;
use Station0\Support\Events;
use Station0\Support\Roles;
use Station0\Support\VersionConstraint;

/**
 * The enabled plugins of a site and everything they declared.
 *
 * Built once per request (Bootstrap::plugins(), also bin/console) from the
 * `plugins` config. Only listed plugins are loaded; an unknown name, a
 * missing class, a version mismatch or a failing constructor / register()
 * is logged and that plugin is skipped — the site keeps running.
 */
final class Plugins
{
    public const BUNDLED_NAMESPACE = 'Station0\\Plugin\\';

    /** Core admin path segments — a plugin's admin routes live at {adminPath}/{name}. */
    public const RESERVED_NAMES = [
        'assets', 'collection-groups', 'collections', 'dashboard', 'forgot-password', 'groups', 'impersonation', 'login', 'logout', 'media-meta',
        'pages', 'paste', 'profile', 'reset-password', 'search', 'search-log', 'settings', 'setup', 'tasks', 'upload', 'upload-collection', 'users',
    ];

    /**
     * @param array<string, Registrar> $registrars keyed by plugin name, in config order
     * @param array<string, array{class: class-string<Plugin>, options: array, base: Plugin, stored: array<string, mixed>}> $meta
     */
    private function __construct(
        private readonly array $registrars,
        private readonly ?LoggerInterface $logger = null,
        private readonly array $meta = [],
        private readonly ?SettingsStore $settings = null,
    ) {}

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Admin-saved settings (Registrar::settings(), $settingsDir) are merged
     * into a plugin's options and the plugin is built again with them; a
     * plugin that refuses them keeps its config-only build (logged).
     *
     * @param array<int|string, mixed> $config the `plugins` config: name / FQCN ⇒ options
     *        (a bare list entry = no options, false = off)
     */
    public static function load(
        array $config,
        string $adminPath = '/admin',
        ?LoggerInterface $logger = null,
        string $bundledNamespace = self::BUNDLED_NAMESPACE,
        ?string $settingsDir = null,
    ): self {
        $store      = $settingsDir !== null ? new SettingsStore($settingsDir) : null;
        $registrars = [];
        $meta       = [];
        foreach ($config as $key => $options) {
            if (is_int($key)) {
                [$key, $options] = [$options, []];
            }
            if ($options === false || $options === null) {
                continue;
            }
            $options = $options === true ? [] : $options;
            try {
                if (!is_string($key) || trim($key) === '') {
                    throw new \InvalidArgumentException('a plugin needs a name or class');
                }
                if (!is_array($options)) {
                    throw new \InvalidArgumentException('options must be an array');
                }
                $class = self::resolveClass($key, $bundledNamespace);
                if (!class_exists($class)) {
                    throw new \RuntimeException("class {$class} not found");
                }
                if (!is_subclass_of($class, Plugin::class)) {
                    throw new \RuntimeException("{$class} does not implement " . Plugin::class);
                }
                self::checkRequires($class, $bundledNamespace);

                $plugin = new $class($options);
                $name   = $plugin->name();
                if (!preg_match('/^[a-z][a-z0-9-]*$/', $name) || in_array($name, self::RESERVED_NAMES, true)) {
                    throw new \RuntimeException("invalid or reserved plugin name '{$name}'");
                }
                if (isset($registrars[$name])) {
                    throw new \RuntimeException("a plugin named '{$name}' is already enabled");
                }
                // A plugin whose register() fails leaves nothing behind.
                $registrar = new Registrar($plugin, $adminPath);
                $plugin->register($registrar);
                self::checkFieldKeys($registrar, $registrars);
                $meta[$name] = ['class' => $class, 'options' => $options, 'base' => $plugin, 'stored' => []];

                $declared = $registrar->declarations()['settings'][0] ?? null;
                if ($declared !== null && $store !== null) {
                    try {
                        $stored = PluginSettings::applicable($declared['fields'], $options, $store->read($name));
                        if ($stored !== []) {
                            $configured = new $class(PluginSettings::merge($options, $stored));
                            if ($configured->name() !== $name) {
                                throw new \RuntimeException('the plugin changed its name');
                            }
                            $withSettings = new Registrar($configured, $adminPath);
                            $configured->register($withSettings);
                            self::checkFieldKeys($withSettings, $registrars);
                            $registrar = $withSettings;
                            $meta[$name]['stored'] = $stored;
                        }
                    } catch (\Throwable $e) {
                        $logger?->error(sprintf("Plugin '%s': saved settings ignored: %s", $name, $e->getMessage()));
                    }
                }
                $registrars[$name] = $registrar;
            } catch (\Throwable $e) {
                $logger?->error(sprintf("Plugin '%s' skipped: %s", is_string($key) ? $key : '?', $e->getMessage()));
            }
        }
        return new self($registrars, $logger, $meta, $store);
    }

    /** Short name ⇒ bundled class (`redirects` ⇒ Station0\Plugin\Redirects\Plugin); anything else is a FQCN. */
    public static function resolveClass(string $name, string $bundledNamespace = self::BUNDLED_NAMESPACE): string
    {
        $name = trim($name);
        if (preg_match('/^[a-z][a-z0-9_-]*$/', $name)) {
            $studly = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $name)));
            return rtrim($bundledNamespace, '\\') . '\\' . $studly . '\\Plugin';
        }
        return ltrim($name, '\\');
    }

    /**
     * A plugin from a Composer package (`type: station0-plugin`) may state
     * the station0 versions it works with in `extra.station0.requires`
     * ("^0.10"). Skipped when station0's version is unknown (dev installs).
     */
    private static function checkRequires(string $class, string $bundledNamespace): void
    {
        if (str_starts_with($class, ltrim($bundledNamespace, '\\'))) {
            return;
        }
        $package = self::packageOf($class);
        if ($package === null) {
            return;
        }
        $constraint = $package['manifest']['extra']['station0']['requires'] ?? null;
        $version    = \Composer\InstalledVersions::isInstalled('lexislav/station0')
            ? (string) \Composer\InstalledVersions::getPrettyVersion('lexislav/station0')
            : '';
        if (is_string($constraint) && VersionConstraint::isRelease($version)
            && !VersionConstraint::satisfies($version, $constraint)) {
            throw new \RuntimeException("{$package['name']} requires station0 {$constraint}, installed {$version}");
        }
    }

    /**
     * Two plugins may not store page fields under one front-matter key:
     * `my-plugin` + field `x` and `my` + field `plugin_x` are both
     * `my_plugin_x`. The one listed later is skipped.
     *
     * @param array<string, Registrar> $loaded
     */
    private static function checkFieldKeys(Registrar $registrar, array $loaded): void
    {
        $taken = self::fieldKeysOf($loaded);
        foreach (self::fieldKeysOf([$registrar->name() => $registrar]) as $key => $_) {
            if (isset($taken[$key])) {
                throw new \RuntimeException("page field key '{$key}' is already used by the plugin '{$taken[$key]}'");
            }
        }
    }

    /**
     * @param array<string, Registrar> $registrars
     * @return array<string, string>
     */
    private static function fieldKeysOf(array $registrars): array
    {
        $out = [];
        foreach ($registrars as $name => $registrar) {
            foreach ($registrar->declarations()['pageFields'] ?? [] as $section) {
                foreach ($section['fields'] as $field) {
                    $out[strtolower(PluginFields::prefix($name) . $field['name'])] = $name;
                }
            }
        }
        return $out;
    }

    /**
     * The installed `station0-plugin` package whose directory holds $class.
     *
     * @return array{name: string, manifest: array}|null
     */
    private static function packageOf(string $class): ?array
    {
        if (!class_exists(\Composer\InstalledVersions::class) || !class_exists($class)) {
            return null;
        }
        $file = (new \ReflectionClass($class))->getFileName();
        if ($file === false) {
            return null;
        }
        $file = (string) realpath($file);
        foreach (\Composer\InstalledVersions::getInstalledPackagesByType('station0-plugin') as $package) {
            $dir = \Composer\InstalledVersions::getInstallPath($package);
            $dir = $dir !== null ? realpath($dir) : false;
            if ($dir === false || !str_starts_with($file, $dir . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $manifest = json_decode((string) @file_get_contents($dir . '/composer.json'), true);
            return ['name' => $package, 'manifest' => is_array($manifest) ? $manifest : []];
        }
        return null;
    }

    // ── Enabled plugins ──────────────────────────────────────────────────

    public function isEmpty(): bool
    {
        return $this->registrars === [];
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->registrars);
    }

    public function has(string $name): bool
    {
        return isset($this->registrars[$name]);
    }

    public function get(string $name): ?Plugin
    {
        return ($this->registrars[$name] ?? null)?->plugin();
    }

    /** @return array<string, Registrar> */
    public function registrars(): array
    {
        return $this->registrars;
    }

    /** @return class-string<Plugin>|null */
    public function className(string $name): ?string
    {
        return $this->meta[$name]['class'] ?? null;
    }

    /** The plugin's options from site/config.php (before defaults and saved settings). */
    public function options(string $name): array
    {
        return $this->meta[$name]['options'] ?? [];
    }

    /** The plugin as built from site/config.php alone (no saved settings). */
    public function base(string $name): ?Plugin
    {
        return $this->meta[$name]['base'] ?? null;
    }

    /** Saved settings in effect: dot path ⇒ value (declared, not set in config). */
    public function storedSettings(string $name): array
    {
        return $this->meta[$name]['stored'] ?? [];
    }

    /** Where settings are saved; null = settings are not available (no content dir). */
    public function settingsStore(): ?SettingsStore
    {
        return $this->settings;
    }

    /**
     * The settings declaration of a plugin (Registrar::settings()).
     *
     * @return array{fields: list<array<string, mixed>>, role: string, label: ?string}|null
     */
    public function settingsOf(string $name): ?array
    {
        return ($this->registrars[$name] ?? null)?->declarations()['settings'][0] ?? null;
    }

    /**
     * Enabled plugins for the admin overview: name, class, bundled, Composer
     * package and version, settings role (null = no settings).
     *
     * @return list<array{name: string, class: string, bundled: bool, package: ?string, version: ?string, settings: ?string}>
     */
    public function info(string $bundledNamespace = self::BUNDLED_NAMESPACE): array
    {
        $out = [];
        foreach ($this->registrars as $name => $registrar) {
            $class   = get_class($registrar->plugin());
            $bundled = str_starts_with($class, ltrim($bundledNamespace, '\\'));
            $package = $bundled ? 'lexislav/station0' : self::packageOf($class)['name'] ?? null;
            $version = null;
            if ($package !== null && class_exists(\Composer\InstalledVersions::class)
                && \Composer\InstalledVersions::isInstalled($package)) {
                $version = \Composer\InstalledVersions::getPrettyVersion($package);
            }
            $out[] = [
                'name'     => $name,
                'class'    => $class,
                'bundled'  => $bundled,
                'package'  => $package,
                'version'  => $version,
                'settings' => $this->settingsOf($name)['role'] ?? null,
            ];
        }
        return $out;
    }

    /** Give runtime callbacks access to the container (Registrar::get()). */
    public function bind(ContainerInterface $container): void
    {
        foreach ($this->registrars as $registrar) {
            $registrar->bind($container);
        }
    }

    /**
     * One kind of declaration from every plugin, in config order:
     * [plugin name, item, key within the plugin].
     *
     * @return list<array{string, mixed, int|string}>
     */
    public function all(string $kind): array
    {
        $out = [];
        foreach ($this->registrars as $name => $registrar) {
            foreach ($registrar->declarations()[$kind] ?? [] as $key => $item) {
                $out[] = [$name, $item, $key];
            }
        }
        return $out;
    }

    /**
     * Front-matter keys (lower-cased) of the page fields plugins declare ⇒
     * plugin name. A template's own page field can't use one (TemplateBlocks).
     *
     * @return array<string, string>
     */
    public function pageFieldKeys(): array
    {
        return self::fieldKeysOf($this->registrars);
    }

    /**
     * Plugin page fields for the search index: stored key (lower-cased), type,
     * `search`, list items. The index is public, so a field of a section an
     * ordinary editor doesn't see is left out unless it says `search: true`.
     *
     * @return list<array<string, mixed>>
     */
    public function searchFields(): array
    {
        $out = [];
        foreach ($this->registrars as $name => $registrar) {
            foreach ($registrar->declarations()['pageFields'] ?? [] as $section) {
                $role   = $section['role'];
                $hidden = $role !== null && !in_array($role, [Roles::EDITOR, Roles::CONTRIBUTOR], true);
                foreach ($section['fields'] as $field) {
                    $out[] = self::searchField($field, strtolower(PluginFields::prefix($name) . $field['name']), !$hidden);
                }
            }
        }
        return $out;
    }

    /** @return array<string, mixed> plain data: no labels, no option closures */
    private static function searchField(array $field, string $key, bool $default): array
    {
        $out = ['name' => $key, 'type' => $field['type'] ?? 'text', 'search' => (bool) ($field['search'] ?? $default)];
        if (isset($field['item_fields'])) {
            $out['item_fields'] = array_map(
                static fn (array $f): array => self::searchField($f, (string) $f['name'], true),
                $field['item_fields'],
            );
        }
        return $out;
    }

    // ── Runtime helpers ──────────────────────────────────────────────────

    /** Register every plugin's event listeners. */
    public function subscribe(Events $events): void
    {
        foreach ($this->all('listeners') as [, [$pattern, $listener]]) {
            $events->on($pattern, $listener);
        }
    }

    /** First notFound() resolver that returns a response, else null. */
    public function resolveNotFound(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $path,
        int $status,
        ?LoggerInterface $logger = null,
    ): ?ResponseInterface {
        foreach ($this->all('notFound') as [$name, $resolver]) {
            try {
                $result = $resolver($request, $response, $path, $status);
            } catch (\Throwable $e) {
                $logger?->error(sprintf("Plugin '%s' notFound resolver failed: %s", $name, $e->getMessage()));
                continue;
            }
            if ($result instanceof ResponseInterface) {
                return $result;
            }
        }
        return null;
    }

    /** @return array{handler: callable, help: string, plugin: string}|null */
    public function command(string $name): ?array
    {
        foreach ($this->registrars as $plugin => $registrar) {
            $command = $registrar->declarations()['commands'][$name] ?? null;
            if ($command !== null) {
                return $command + ['plugin' => $plugin];
            }
        }
        return null;
    }

    /** @return array<string, string> "{plugin}.{id}" ⇒ SQL */
    public function migrations(): array
    {
        $out = [];
        foreach ($this->all('migrations') as [$name, $sql, $id]) {
            $out[$name . '.' . $id] = $sql;
        }
        return $out;
    }

    /** @return array<string, string> plugin strings for $locale ('en' first, then the locale) */
    public function translations(string $locale): array
    {
        $out = [];
        foreach ($this->registrars as $registrar) {
            $strings = $registrar->declarations()['translations'];
            $out = array_merge($out, $strings['en'] ?? [], $locale !== 'en' ? ($strings[$locale] ?? []) : []);
        }
        return $out;
    }

    /** Public paths the plugins declared with Registrar::reservePaths(). @return list<string> */
    public function reservedPaths(): array
    {
        $out = [];
        foreach ($this->all('reservedPaths') as [$name, $path]) {
            if (!$path instanceof \Closure) {
                $out[] = $path;
                continue;
            }
            try {
                foreach ((array) $path() as $p) {
                    if (is_string($p) && Registrar::validReservedPath($p)) {
                        $out[] = $p;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger?->error("Plugin '{$name}': reserved paths failed: " . $e->getMessage());
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Paths of the running site that are no content pages: the admin,
     * `/thumb`, the member sign-in, site actions and what plugins serve
     * (reservedPaths()) — for isReserved(). Built on each call (it loads the
     * site actions): keep the result. A part that fails is left out, the
     * others stay. `/media` is not in it (a redirect rule may answer there).
     *
     * @return list<string>
     */
    public static function systemPaths(ContainerInterface $c): array
    {
        $out = [(string) ($c->get('config')['adminPath'] ?? '/admin'), '/thumb'];
        foreach ([
            fn (): array => $c->get(self::class)->reservedPaths(),
            fn (): array => [$c->get(AccessPolicy::class)->loginPath()],
            fn (): array => array_column($c->get(ActionRegistry::class)->all(), 'path'),
        ] as $part) {
            try {
                array_push($out, ...$part());
            } catch (\Throwable) {
                // A service that is missing or fails (e.g. in a bare console).
            }
        }
        return array_values(array_unique(array_filter($out, fn ($p) => is_string($p) && $p !== '' && $p !== '/')));
    }

    /**
     * Is $path covered by a reserved entry: a path prefix (`/robots.txt`,
     * also everything below it) or a suffix (`*.md`)?
     */
    public static function isReserved(string $path, string $reserved): bool
    {
        if (str_starts_with($reserved, '*.')) {
            return strlen($path) > strlen($reserved) - 1 && str_ends_with(strtolower($path), strtolower(substr($reserved, 1)));
        }
        $prefix = rtrim($reserved, '/');
        return $prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix . '/'));
    }

    /** Does a content target (`page:/blog`, `page@article`, `collectionItem:x`) cover the entity? */
    public static function targets(string $target, string $kind, Page|CollectionItem|null $entity): bool
    {
        if (!preg_match(Registrar::TARGET_PATTERN, $target, $m) || $m[1] !== $kind) {
            return false;
        }
        $filter   = trim($m[2] ?? '');
        $template = $m[3] ?? '';
        if ($filter === '' && $template === '') {
            return true;
        }
        // Narrowed targets need a stored entity to compare with.
        if ($entity instanceof Page) {
            if ($template !== '' && $entity->template !== $template) {
                return false;
            }
            if (str_starts_with($filter, '=')) {
                // `page:=/about`: that page only, not its subtree.
                return $entity->urlPath === ('/' . trim(substr($filter, 1), '/'));
            }
            $prefix = '/' . trim($filter, '/');
            return $filter === '' || $prefix === '/' || $entity->urlPath === $prefix
                || str_starts_with($entity->urlPath, $prefix . '/');
        }
        if ($entity instanceof CollectionItem) {
            return $filter === '' || fnmatch($filter, $entity->collection);
        }
        return false;
    }
}
