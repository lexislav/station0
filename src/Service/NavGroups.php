<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\Slug;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Admin menu groups: own sidebar tabs for collections and page subtrees.
 *
 * Collections join inline — in a collection's _collection.yaml:
 *   label: Products
 *   group: Shop            ← group id = Slug::sanitize('Shop') = 'shop', label 'Shop'
 *
 * Pages join with front matter on the root of a subtree:
 *   Title: Downloads
 *   Group: Downloads       ← the page and every page below it
 * A page belongs to its nearest grouped ancestor-or-self. Grouped pages stay
 * in the Structure tree; the tab is a shortcut into their subtree.
 *
 * Central (optional, for extra settings) — site/content/_groups.yaml
 * (site/content/collections/_groups.yaml is deprecated: still read, removed
 * in the next minor release):
 *   shop:
 *     label: E-shop        ← overrides the inline label
 *     icon: 🛒             ← text/emoji, or inline <svg …> markup
 *     roles: [editor]      ← who may open the group's members (admins always may;
 *                            the role ladder applies: editor admits chief editors);
 *                            omit = everyone. Enforced for collections and pages alike.
 *
 * Own roles (≥ 0.26), checked on top of the group's:
 *   _collection.yaml:  roles: [chief-editor]
 *   page front matter: Roles: chief-editor     ← comma list; the page and its
 *                       subtree (nearest ancestor-or-self that sets it wins;
 *                       like Access, the homepage's own value is not inherited)
 * canAccessCollection() / canAccessPage() are the single checks every admin
 * action uses: group roles and own roles must both pass. A group tab lists
 * only the members the user may open; a group without any gets no tab.
 *
 * A member joins a group when its `group` slugifies to the group id, so
 * `group: shop` and `group: Shop` both reference the central `shop` entry.
 * Tabs follow the _groups.yaml order, then inline-only groups by label.
 * Groups without members produce no tab. Grouped collections are removed from
 * the generic "Collections" tab, grouped streams from the "Streams" tab.
 */
final class NavGroups
{
    public const FILE = '_groups.yaml';

    /** @var list<array>|null */
    private ?array $groups = null;

    /** @var array<string, string> page URL path → group id (only pages that declare `Group`) */
    private array $pageGroupIds = [];

    /** @var array<string, list<string>> page URL path → own `Roles:` (only pages that declare it) */
    private array $pageRoles = [];

    /** Roles of what an unreadable file may restrict: only admins pass. */
    private const UNKNOWN_ROLES = ['admin'];

    /** A groups file cannot be read: the roles of groups it may define are unknown. */
    private bool $centralBroken = false;

    /** @var array<string, bool> memoized canAccessPage() */
    private array $pageAccess = [];

    /**
     * @param \Closure(string): bool|null $hasRole role-name check for the current user;
     *                                           null = no access control (CLI, tests)
     * @param string|null $groupsFile site-wide _groups.yaml; the deprecated file in
     *                                the collections directory is read after it
     * @param \Closure(string): mixed|null $onLegacyFile called with the path of the
     *                                deprecated file when it exists
     * @param \Closure(string, string): mixed|null $onUnreadable called with the path and
     *                                error of a groups file that cannot be read
     */
    public function __construct(
        private readonly CollectionRepository $collections,
        private readonly ?\Closure $hasRole = null,
        private readonly ?ContentRepository $pages = null,
        private readonly ?string $groupsFile = null,
        private readonly ?\Closure $onLegacyFile = null,
        private readonly ?\Closure $onUnreadable = null,
    ) {}

    /**
     * All non-empty groups, in menu order.
     *
     * @return list<array{id: string, label: string, icon: string, roles: list<string>,
     *                    collections: list<array{name: string, label: string}>,
     *                    pages: list<array{path: string, title: string}>}>
     */
    public function all(): array
    {
        return $this->groups ??= $this->build();
    }

    /**
     * Groups the current user may see, each reduced to the members they may
     * open (own roles of a collection / page subtree); none left ⇒ no tab.
     */
    public function visible(): array
    {
        $out = [];
        foreach ($this->all() as $group) {
            $group = $this->accessibleMembers($group);
            if ($group !== null) {
                $out[] = $group;
            }
        }
        return $out;
    }

    /**
     * $group with only the members the current user may open, or null when
     * the group's roles deny them or no member is left.
     */
    public function accessibleMembers(array $group): ?array
    {
        if (!$this->canAccess($group)) {
            return null;
        }
        $group['collections'] = array_values(array_filter(
            $group['collections'],
            fn (array $col): bool => $this->rolesAllow($this->collectionRoles($col['name'])),
        ));
        $group['pages'] = array_values(array_filter(
            $group['pages'],
            fn (array $page): bool => $this->canAccessPage($page['path']),
        ));
        return $group['collections'] === [] && $group['pages'] === [] ? null : $group;
    }

    public function find(string $id): ?array
    {
        foreach ($this->all() as $group) {
            if ($group['id'] === $id) {
                return $group;
            }
        }
        return null;
    }

    /** The group a collection belongs to, or null when ungrouped. */
    public function groupOfCollection(string $collection): ?array
    {
        // The repository reads every name through Slug::sanitize(), so
        // `PRODUCTS` or `products-` open `products`: compare the same way.
        $collection = Slug::sanitize($collection);
        foreach ($this->all() as $group) {
            foreach ($group['collections'] as $col) {
                if ($col['name'] === $collection) {
                    return $group;
                }
            }
        }
        return null;
    }

    /** The group of a page: its nearest ancestor-or-self that declares one. */
    public function groupOfPage(string $urlPath): ?array
    {
        $this->all();
        $path = self::pagePath($urlPath) ?? '/';
        while (true) {
            if (isset($this->pageGroupIds[$path])) {
                return $this->find($this->pageGroupIds[$path]);
            }
            if ($path === '/') {
                return null;
            }
            $path = rtrim(dirname($path), '/') ?: '/';
        }
    }

    /**
     * Admin path (relative to adminPath) the group's tab links to. A group made
     * of a single collection goes straight to its items.
     */
    public function path(array $group): string
    {
        return count($group['collections']) === 1 && $group['pages'] === []
            ? '/collections/' . $group['collections'][0]['name']
            : '/groups/' . $group['id'];
    }

    /** Collection rows (as CollectionRepository::collections()) of a group. */
    public function memberCollections(array $group): array
    {
        $names = array_column($group['collections'], 'name');
        return array_values(array_filter(
            $this->collections->collections(),
            fn (array $col) => in_array($col['name'], $names, true),
        ));
    }

    /** The group's own `roles` (not its members'). */
    public function canAccess(array $group): bool
    {
        return $this->rolesAllow($group['roles']);
    }

    /**
     * May the current user open this collection and its items in the admin?
     * Its group's roles and its own `roles` (_collection.yaml) must both
     * pass; neither set ⇒ every signed-in admin user, as before.
     */
    public function canAccessCollection(string $collection): bool
    {
        if ($this->hasRole === null) {
            return true;
        }
        $group = $this->groupOfCollection($collection);
        return ($group === null || $this->canAccess($group))
            && $this->rolesAllow($this->collectionRoles($collection));
    }

    /**
     * May the current user open this page in the admin (form, save, delete,
     * move, children, media, preview)? The roles of its group (nearest
     * ancestor-or-self with `Group:`) and its own roles (nearest
     * ancestor-or-self with `Roles:`) must both pass.
     */
    public function canAccessPage(string $urlPath): bool
    {
        if ($this->hasRole === null) {
            return true;
        }
        $path = self::pagePath($urlPath);
        if ($path === null) {
            return false;
        }
        if (isset($this->pageAccess[$path])) {
            return $this->pageAccess[$path];
        }
        $group = $this->groupOfPage($path);
        return $this->pageAccess[$path] = ($group === null || $this->canAccess($group))
            && $this->rolesAllow($this->rolesOfPage($path));
    }

    /** May the current user add a page (or move one) under $parentUrl? = may open a new child there. */
    public function canCreateUnder(string $parentUrl): bool
    {
        // '*' never is a page slug, so only the parent chain decides.
        return $this->canAccessPage(rtrim('/' . trim($parentUrl, '/'), '/') . '/*');
    }

    /**
     * Own roles that apply to a page: the `Roles:` of its nearest
     * ancestor-or-self that declares it (the homepage's own value only for
     * the homepage). [] = no restriction of its own.
     *
     * @return list<string>
     */
    public function rolesOfPage(string $urlPath): array
    {
        $this->all();
        $path = self::pagePath($urlPath) ?? '/';
        if ($path === '/') {
            return $this->pageRoles['/'] ?? [];
        }
        while ($path !== '/') {
            if (isset($this->pageRoles[$path])) {
                return $this->pageRoles[$path];
            }
            $path = rtrim(dirname($path), '/') ?: '/';
        }
        return [];
    }

    /**
     * A page path spelled the way ContentRepository::find() reads it: trimmed,
     * empty segments dropped (`/a//b`, ` /a`), `~` = the homepage (as in
     * /media). null = a path find() refuses (`.`, `..`, `\`, control bytes),
     * which no check may pass.
     */
    public static function pagePath(string $urlPath): ?string
    {
        $segments = array_values(array_filter(explode('/', trim($urlPath)), fn (string $s): bool => $s !== ''));
        if ($segments === ['~']) {
            return '/';
        }
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..' || str_contains($segment, '\\')
                || preg_match('/[\x00-\x1F]/', $segment)) {
                return null;
            }
        }
        return '/' . implode('/', $segments);
    }

    /**
     * Own `roles` of a collection (_collection.yaml). A file that cannot be
     * read may restrict it, so it is for admins until repaired.
     *
     * @return list<string>
     */
    public function collectionRoles(string $collection): array
    {
        if ($this->collections->schemaUnreadable($collection)) {
            return self::UNKNOWN_ROLES;
        }
        return self::roleList($this->collections->schema($collection)['roles'] ?? null);
    }

    /** @param list<string> $roles [] = no restriction; admins always pass */
    private function rolesAllow(array $roles): bool
    {
        if ($roles === [] || $this->hasRole === null) {
            return true;
        }
        if (($this->hasRole)('admin')) {
            return true;
        }
        foreach ($roles as $role) {
            if (($this->hasRole)($role)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Role names from a list or a comma-separated string.
     *
     * @return list<string>
     */
    public static function roleList(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $role) {
            $role = is_scalar($role) ? trim((string) $role) : '';
            if ($role !== '' && !in_array($role, $out, true)) {
                $out[] = $role;
            }
        }
        return $out;
    }

    // ─── Build ───

    private function build(): array
    {
        $central = $this->central();

        // Seed with central definitions to keep their declared order.
        $groups = [];
        foreach ($central as $id => $def) {
            $groups[$id] = $this->makeGroup($id, $def['label'] ?? null, $def, true);
        }

        $inline = [];
        $join = function (string $raw) use (&$groups, &$inline): string {
            $raw = trim($raw);
            $id  = $raw === '' ? '' : Slug::sanitize($raw);
            if ($id === '') {
                return '';
            }
            // For inline groups the label is the first spelled-out value
            // (`group: E-shop`); a bare id (`group: shop`) is humanized.
            $label = $raw === $id ? null : $raw;
            if (!isset($groups[$id])) {
                $groups[$id] = $this->makeGroup($id, $label, []);
                $groups[$id]['labelSet'] = $label !== null;
                $inline[$id] = true;
            } elseif (isset($inline[$id]) && !$groups[$id]['labelSet'] && $label !== null) {
                $groups[$id]['label']    = $label;
                $groups[$id]['labelSet'] = true;
            }
            return $id;
        };

        foreach ($this->collections->names() as $name) {
            $schema = $this->collections->schema($name);
            $id     = $join((string) ($schema['group'] ?? ''));
            if ($id === '') {
                continue;
            }
            $groups[$id]['collections'][] = [
                'name'  => $name,
                'label' => (string) ($schema['label'] ?? Slug::label($name)),
            ];
        }

        // Pages come in tree order (parents first), so a member whose ancestor
        // already roots the same group is covered by that subtree.
        $this->pageGroupIds = [];
        $this->pageRoles    = [];
        $this->pageAccess   = [];
        foreach ($this->pages?->all() ?? [] as $page) {
            $roles = self::roleList($page->extra['roles'] ?? null);
            if ($roles !== []) {
                $this->pageRoles[$page->urlPath] = $roles;
            }
            $id = $join((string) $page->group);
            if ($id === '') {
                continue;
            }
            $covered = $this->groupOfPathIn($page->urlPath, $this->pageGroupIds) === $id;
            $this->pageGroupIds[$page->urlPath] = $id;
            if (!$covered) {
                $groups[$id]['pages'][] = ['path' => $page->urlPath, 'title' => $page->title];
            }
        }

        $groups = array_map(function (array $g) {
            unset($g['labelSet']);
            return $g;
        }, array_filter($groups, fn (array $g) => $g['collections'] !== [] || $g['pages'] !== []));

        $centralPart = array_filter($groups, fn (array $g) => !isset($inline[$g['id']]));
        $inlinePart  = array_filter($groups, fn (array $g) => isset($inline[$g['id']]));
        usort($inlinePart, fn (array $a, array $b) => strnatcasecmp($a['label'], $b['label']));

        return array_values([...array_values($centralPart), ...$inlinePart]);
    }

    /** Group id of the nearest strict ancestor of $urlPath in $map, or null. */
    private function groupOfPathIn(string $urlPath, array $map): ?string
    {
        $path = $urlPath;
        while ($path !== '/') {
            $path = rtrim(dirname($path), '/') ?: '/';
            if (isset($map[$path])) {
                return $map[$path];
            }
        }
        return null;
    }

    private function makeGroup(string $id, ?string $label, array $def, bool $central = false): array
    {
        return [
            'id'          => $id,
            'label'       => $label !== null && $label !== '' ? $label : Slug::label($id),
            'icon'        => trim((string) ($def['icon'] ?? '')),
            // Not in a file read before the broken one: it may be restricted there.
            'roles'       => $this->centralBroken && !$central ? self::UNKNOWN_ROLES : self::roleList($def['roles'] ?? []),
            'collections' => [],
            'pages'       => [],
        ];
    }

    /** @return array<string, array> keyed by slugified group id; the site-wide file wins */
    private function central(): array
    {
        $out = [];
        $legacy = rtrim($this->collections->directory(), '/') . '/' . self::FILE;
        if ($this->onLegacyFile !== null && is_file($legacy)) {
            ($this->onLegacyFile)($legacy);
        }
        $files = [$this->groupsFile, $legacy];
        $this->centralBroken = false;
        foreach (array_filter($files) as $file) {
            $defs = $this->parseFile($file);
            if ($defs === null) {
                $this->centralBroken = true;   // a later file may differ from what this one says
                break;
            }
            foreach ($defs as $key => $def) {
                $id = Slug::sanitize((string) $key);
                if ($id !== '' && !isset($out[$id])) {
                    $out[$id] = is_array($def) ? $def : [];
                }
            }
        }
        return $out;
    }

    /** @return array<mixed>|null null = not readable */
    private function parseFile(string $file): ?array
    {
        if (!is_file($file)) {
            return [];
        }
        try {
            $parsed = Yaml::parseFile($file) ?? [];
            $error  = is_array($parsed) ? null : 'not a map';
        } catch (ParseException $e) {
            $error = $e->getMessage();
        }
        if ($error !== null) {
            if ($this->onUnreadable !== null) {
                ($this->onUnreadable)($file, $error);
            }
            return null;
        }
        return $parsed;
    }
}
