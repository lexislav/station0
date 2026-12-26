<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Plugin\Registrar;
use Station0\Support\AtomicFile;
use Station0\Support\Roles;
use Symfony\Component\Yaml\Yaml;

/**
 * The site's dashboard layout, `site/content/_dashboard.yaml` (0.65):
 *
 *   actions:                # these cards, in this order; the rest is hidden
 *     - page: /articles     # "New …" under that page
 *     - collection: banners # new item
 *     - new-page            # built-in: new-page | page-count | users
 *     - link: https://example.com/manual
 *       label: { cs: Příručka, en: Manual }
 *
 *   boxes:                  # these boxes, in this order; the rest is hidden (0.66)
 *     - core:recent
 *     - box: analytics:traffic
 *       size: full          # third | half | full; none = the box's own
 *     - box: analytics:most-read
 *       settings: { stream: /articles }   # what differs from the box's defaults (0.68)
 *   hidden: [redirects:404-trend]  # left out on purpose (written by the admin):
 *                                  # a box in neither list is marked new there
 *   roles:                  # for people with this highest role; a part that
 *     editor:               # is not set comes from the layout for everyone
 *       boxes: [core:recent]
 *   may_adjust: [editor]    # who may keep an own copy (UserDashboard, 0.67)
 *
 * No file, or no `actions:` / `boxes:` ⇒ actions() / boxes() is null = the
 * default ones.
 * A file that can't be read counts as no file and is logged: the layout
 * restricts nothing, so the dashboard must not suffer from it.
 *
 * QuickActions turns the entries into cards (rights, labels, addresses).
 */
final class DashboardLayout
{
    public const FILE     = '_dashboard.yaml';
    public const BUILT_IN = ['new-page', 'page-count', 'users'];

    /** @var array<mixed>|null parsed file (memo) */
    private ?array $data = null;
    /** @var array<string, array<mixed>|null> role + key ⇒ list (memo, so a mistake is logged once) */
    private array $lists = [];

    public function __construct(
        private readonly string $file,
        /** @var (\Closure(string $problem): void)|null */
        private readonly ?\Closure $onProblem = null,
    ) {}

    /**
     * Cards for people whose highest role is $role: that role's own, else those
     * for everyone. null = not set, [] = no card at all. See readActions().
     *
     * @return list<array<string, mixed>>|null
     */
    public function actions(?string $role = null): ?array
    {
        return $this->own($role, 'actions') ?? ($role === null ? null : $this->own(null, 'actions'));
    }

    /**
     * Boxes in order (DashboardBoxes), as actions(). See readBoxes().
     *
     * @return list<array{box: string, size: ?string, settings?: array<string, scalar>}>|null
     */
    public function boxes(?string $role = null): ?array
    {
        return $this->own($role, 'boxes') ?? ($role === null ? null : $this->own(null, 'boxes'));
    }

    /**
     * Boxes left out on purpose, of the layout boxes() comes from; null = not
     * known (a file written by hand).
     *
     * @return list<string>|null
     */
    public function hidden(?string $role = null): ?array
    {
        if ($role !== null && $this->own($role, 'boxes') === null) {
            $role = null;
        }
        return self::readHidden($this->part($role)['hidden'] ?? null);
    }

    /** Has $role (null = everyone) a layout of its own? */
    public function isSet(?string $role): bool
    {
        return $this->own($role, 'actions') !== null || $this->own($role, 'boxes') !== null;
    }

    /** @return list<string> roles that may keep an own copy; exactly these, not the ones above */
    public function mayAdjust(): array
    {
        $raw = $this->data()['may_adjust'] ?? [];
        return array_values(array_intersect(Roles::RANKED, is_array($raw) ? $raw : [$raw]));
    }

    /** Changes whenever the layout of $role (null = everyone, with `may_adjust`) does. */
    public function version(?string $role): string
    {
        return self::versionOf($this->data(), $role);
    }

    /** Why the file can't be read; null = it can (or there is none). Such a file is never overwritten. */
    public function problem(): ?string
    {
        try {
            is_file($this->file) && self::parse((string) file_get_contents($this->file));
            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    /**
     * Store the layout of $role (null = everyone). A part that is null is not
     * set; comments outside the changed parts stay.
     *
     * @param array{actions: ?list<array<string, mixed>>, boxes: ?list<array{box: string, size: ?string, settings?: array<string, scalar>}>, hidden: ?list<string>} $layout
     * @param list<string>|null $mayAdjust null = unchanged
     * @param string|null $version version() the change began from; null = whatever is there now
     * @return bool false = somebody else changed it meanwhile, nothing written
     * @throws \RuntimeException the file can't be read or written (unchanged)
     */
    public function save(?string $role, array $layout, ?array $mayAdjust = null, ?string $version = null): bool
    {
        return (bool) $this->change(function (array $data) use ($role, $layout, $mayAdjust, $version): ?array {
            if ($version !== null && self::versionOf($data, $role) !== $version) {
                return null;
            }
            $part = array_filter(self::raw($layout), static fn (mixed $v): bool => $v !== null);
            if ($role === null) {
                foreach (['actions', 'boxes', 'hidden'] as $key) {
                    unset($data[$key]);
                }
                $data += $part;
                if ($mayAdjust !== null) {
                    unset($data['may_adjust']);
                    $names = array_values(array_intersect(Roles::RANKED, $mayAdjust));
                    $data += $names === [] ? [] : ['may_adjust' => $names];
                }
                return $data;
            }
            $roles = is_array($data['roles'] ?? null) ? $data['roles'] : [];
            unset($roles[$role], $data['roles']);
            $roles += $part === [] ? [] : [$role => $part];
            return $data + ($roles === [] ? [] : ['roles' => $roles]);
        });
    }

    /**
     * Entries in order, each `{type: page|collection|link|<built-in>, …}` with
     * `path` / `name` / `url` + `label`. Unknown entries are left out, a
     * repeated one counts once.
     *
     * @param (\Closure(string $problem): void)|null $report
     * @return list<array<string, mixed>>|null
     */
    public static function readActions(mixed $raw, ?\Closure $report = null): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            $report && $report('`actions` must be a list');
            return null;
        }
        $out = [];
        foreach ($raw as $i => $entry) {
            $action = self::action($entry);
            if ($action === null) {
                $report && $report('entry ' . ($i + 1) . ' of `actions` is not known');
                continue;
            }
            $out[self::key($action)] ??= $action;
        }
        return array_values($out);
    }

    /** What makes an action the same one: its type and address. */
    public static function key(array $action): string
    {
        return $action['type'] . ' ' . ($action['path'] ?? $action['name'] ?? $action['url'] ?? '');
    }

    /**
     * `box` = `core:<name>` or `<plugin>:<widget>`, `size` null = the box's own.
     * A box of a plugin that is off stays in the list, unknown here.
     * `settings` only when there are some; the plugin's fields decide later what
     * they mean (WidgetSettings). The same box with the same settings counts once.
     *
     * @param (\Closure(string $problem): void)|null $report
     * @return list<array{box: string, size: ?string, settings?: array<string, scalar>}>|null
     */
    public static function readBoxes(mixed $raw, ?\Closure $report = null): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            $report && $report('`boxes` must be a list');
            return null;
        }
        $out = [];
        foreach ($raw as $i => $entry) {
            $id   = trim((string) (is_array($entry) && is_scalar($entry['box'] ?? null) ? $entry['box'] : (is_string($entry) ? $entry : '')));
            $size = is_array($entry) ? ($entry['size'] ?? null) : null;
            if (!preg_match('/^[a-z][a-z0-9-]*:[a-z0-9][a-z0-9_-]*$/', $id)
                || (str_starts_with($id, 'core:') && !isset(DashboardBoxes::CORE[$id]))) {
                $report && $report('entry ' . ($i + 1) . ' of `boxes` is not known');
                continue;
            }
            if ($size !== null && !in_array($size, Registrar::WIDGET_SIZES, true)) {
                $report && $report('entry ' . ($i + 1) . ' of `boxes`: size is one of ' . implode(', ', Registrar::WIDGET_SIZES));
                $size = null;
            }
            $settings = self::readSettings(is_array($entry) ? $entry['settings'] ?? [] : []);
            if ($settings === null) {
                $report && $report('entry ' . ($i + 1) . ' of `boxes`: settings are names with a single value each');
                $settings = [];
            }
            $out[$id . ' ' . json_encode($settings)] ??= ['box' => $id, 'size' => $size] + ($settings === [] ? [] : ['settings' => $settings]);
        }
        return array_values($out);
    }

    /** @return array<string, scalar>|null sorted by name; null = not settings */
    public static function readSettings(mixed $raw): ?array
    {
        if (!is_array($raw) || count($raw) > 20) {
            return null;
        }
        foreach ($raw as $name => $value) {
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', (string) $name) || !is_scalar($value) || (is_string($value) && strlen($value) > 500)) {
                return null;
            }
        }
        ksort($raw);
        return $raw;
    }

    /** @return list<string>|null */
    public static function readHidden(mixed $raw): ?array
    {
        return is_array($raw) ? array_values(array_filter($raw, is_string(...))) : null;
    }

    /**
     * A layout as it is written, in the file and in an own copy; what the
     * read…() methods take.
     *
     * @return array{actions: ?list<mixed>, boxes: ?list<mixed>, hidden: ?list<string>}
     */
    public static function raw(array $layout): array
    {
        $action = static fn (array $a): mixed => match ($a['type']) {
            'page'       => ['page' => $a['path']],
            'collection' => ['collection' => $a['name']],
            'link'       => ['link' => $a['url']] + (($a['label'] ?? null) === null ? [] : ['label' => $a['label']]),
            default      => $a['type'],
        };
        $box = static fn (array $b): mixed => $b['size'] === null && empty($b['settings'])
            ? $b['box']
            : array_filter($b, static fn (mixed $v): bool => $v !== null && $v !== []);
        return [
            'actions' => isset($layout['actions']) ? array_map($action, $layout['actions']) : null,
            'boxes'   => isset($layout['boxes']) ? array_map($box, $layout['boxes']) : null,
            'hidden'  => isset($layout['boxes']) ? ($layout['hidden'] ?? null) : null,
        ];
    }

    /** $actions with the pages at and below $from moved to $to. */
    public static function movedActions(array $raw, string $from, string $to): array
    {
        foreach ($raw as $i => $entry) {
            $path = is_array($entry) && is_string($entry['page'] ?? null) ? NavGroups::pagePath($entry['page']) : null;
            if ($path !== null && ($path === $from || str_starts_with($path, $from . '/'))) {
                $raw[$i]['page'] = $to . substr($path, strlen($from));
            }
        }
        return $raw;
    }

    /** Boxes set to a page (a stream) at or below $from: the same one, now at $to. */
    public static function movedBoxes(array $raw, string $from, string $to): array
    {
        foreach ($raw as $i => $entry) {
            foreach (is_array($entry) && is_array($entry['settings'] ?? null) ? $entry['settings'] : [] as $name => $value) {
                $path = is_string($value) && str_starts_with($value, '/') ? NavGroups::pagePath($value) : null;
                if ($path !== null && ($path === $from || str_starts_with($path, $from . '/'))) {
                    $raw[$i]['settings'][$name] = $to . substr($path, strlen($from));
                }
            }
        }
        return $raw;
    }

    /** Both lists of a stored layout after a move. */
    public static function moved(array $part, string $from, string $to): array
    {
        if (is_array($part['actions'] ?? null)) {
            $part['actions'] = self::movedActions($part['actions'], $from, $to);
        }
        if (is_array($part['boxes'] ?? null)) {
            $part['boxes'] = self::movedBoxes($part['boxes'], $from, $to);
        }
        return $part;
    }

    /** @return array<string, mixed>|null */
    private static function action(mixed $entry): ?array
    {
        if (is_string($entry)) {
            return in_array(trim($entry), self::BUILT_IN, true) ? ['type' => trim($entry)] : null;
        }
        if (!is_array($entry)) {
            return null;
        }
        if (is_string($entry['page'] ?? null) && trim($entry['page']) !== '') {
            $path = NavGroups::pagePath($entry['page']);
            return $path === null ? null : ['type' => 'page', 'path' => $path];
        }
        if (is_scalar($entry['collection'] ?? null) && trim((string) $entry['collection']) !== '') {
            return ['type' => 'collection', 'name' => trim((string) $entry['collection'])];
        }
        if (is_string($entry['link'] ?? null) && self::isLink(trim($entry['link']))) {
            return ['type' => 'link', 'url' => trim($entry['link']), 'label' => $entry['label'] ?? null];
        }
        return null;
    }

    /** http(s) address or a path on this site; nothing a browser would run. */
    private static function isLink(string $url): bool
    {
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
            return false;
        }
        return (bool) preg_match('#^(https?://[^/]|/(?!/))#i', $url);
    }

    /**
     * A page moved or was renamed: entries of it and of the pages below it
     * follow, boxes set to one of them too. Only the paths change in the file, comments and spelling stay
     * (a spelling the pattern can't find: the part is written anew).
     *
     * @return bool whether the file changed
     * @throws \RuntimeException the file can't be read or written (unchanged)
     */
    public function pageMoved(string $from, string $to): bool
    {
        if ($from === $to || $from === '/' || !is_file($this->file)) {
            return false;
        }
        $paths = static fn (string $raw): string => (string) preg_replace_callback(
            '~(\b(?!link:)[A-Za-z]\w*:[ \t]*["\']?)' . preg_quote($from, '~') . '(?=[/"\'\s,}]|$)~m',
            static fn (array $m): string => $m[1] . $to,
            $raw,
        );
        return $this->change(static function (array $data) use ($from, $to): ?array {
            $moved = self::moved($data, $from, $to);
            foreach (is_array($data['roles'] ?? null) ? $data['roles'] : [] as $role => $part) {
                if (is_array($part)) {
                    $moved['roles'][$role] = self::moved($part, $from, $to);
                }
            }
            return $moved === $data ? null : $moved;
        }, $paths);
    }

    /**
     * Read, change and write the file under a lock.
     *
     * @param \Closure(array<mixed>): ?array<mixed> $change null = leave it
     * @param (\Closure(string): string)|null $edit the same change on the text; used when it gives the same data
     */
    private function change(\Closure $change, ?\Closure $edit = null): bool
    {
        // The lock lives outside the content dir, so no stray file ends up in git.
        $lock = sys_get_temp_dir() . '/station0-dashboard-' . sha1($this->file) . '.lock';
        return (bool) AtomicFile::locked($lock, function () use ($change, $edit): bool {
            $text = is_file($this->file) ? (string) file_get_contents($this->file) : '';
            $data = self::parse($text);
            $new  = $change($data);
            if ($new === null) {
                return false;
            }
            if ($new != $data) {
                $written = $edit !== null ? $edit($text) : '';
                if ($edit === null || !self::holds($written, $new)) {
                    $written = $text;
                    foreach (array_unique([...array_keys($data), ...array_keys($new)]) as $key) {
                        if (($data[$key] ?? null) !== ($new[$key] ?? null)) {
                            $written = self::withKey($written, (string) $key, $new[$key] ?? null);
                        }
                    }
                }
                if (!self::holds($written, $new)) {
                    $written = self::dump($new);
                }
                if (trim($written) === '') {
                    if (is_file($this->file) && !unlink($this->file)) {
                        throw new \RuntimeException('Cannot delete ' . self::FILE);
                    }
                } else {
                    AtomicFile::write($this->file, $written);
                }
            }
            $this->data  = null;
            $this->lists = [];
            return true;
        });
    }

    /** $text with the top-level $key set to $value (null = without it); everything else as it is. */
    private static function withKey(string $text, string $key, mixed $value): string
    {
        $block = $value === null ? '' : self::dump([$key => $value]);
        $text  = $text === '' || str_ends_with($text, "\n") ? $text : $text . "\n";
        $lines = preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $start = array_find_key($lines, static fn (string $l): bool => (bool) preg_match('~^(["\']?)' . preg_quote($key, '~') . '\1[ \t]*:~', $l));
        if ($start === null) {
            return $text . $block;
        }
        $end = $start + 1;
        while (isset($lines[$end]) && preg_match('~^([ \t#]|-[ \t\r\n]|\r?\n)~', $lines[$end])) {
            $end++;
        }
        // Comments and empty lines right before the next key belong to that key.
        while ($end > $start + 1 && preg_match('~^(#|\s*$)~', $lines[$end - 1])) {
            $end--;
        }
        array_splice($lines, $start, $end - $start, [$block]);
        return implode('', $lines);
    }

    private static function holds(string $text, array $data): bool
    {
        try {
            return self::parse($text) == $data;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function dump(array $data): string
    {
        return $data === [] ? '' : Yaml::dump($data, 4, 2, Yaml::DUMP_COMPACT_NESTED_MAPPING | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
    }

    private static function versionOf(array $data, ?string $role): string
    {
        $part = $role === null
            ? array_map(static fn (string $key): mixed => $data[$key] ?? null, ['actions', 'boxes', 'hidden', 'may_adjust'])
            : (is_array($data['roles'] ?? null) ? $data['roles'][$role] ?? null : null);
        return substr(sha1(serialize($part)), 0, 16);
    }

    /** The list of $role itself (null = the one for everyone), without falling back. */
    private function own(?string $role, string $key): ?array
    {
        $id = ($role ?? '') . ' ' . $key;
        if (!array_key_exists($id, $this->lists)) {
            $raw    = $this->part($role)[$key] ?? null;
            $report = fn (string $problem) => $this->report($problem . ($role !== null ? " (role {$role})" : ''));
            $this->lists[$id] = $key === 'boxes' ? self::readBoxes($raw, $report) : self::readActions($raw, $report);
        }
        return $this->lists[$id];
    }

    /** @return array<mixed> */
    private function part(?string $role): array
    {
        $data = $this->data();
        if ($role === null) {
            return $data;
        }
        $part = is_array($data['roles'] ?? null) ? $data['roles'][$role] ?? null : null;
        return is_array($part) ? $part : [];
    }

    /** @return array<mixed> */
    private function data(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }
        if (!is_file($this->file)) {
            return $this->data = [];
        }
        try {
            return $this->data = self::parse((string) file_get_contents($this->file));
        } catch (\Throwable $e) {
            $this->report('not readable: ' . $e->getMessage());
            return $this->data = [];
        }
    }

    /** @return array<mixed> */
    private static function parse(string $raw): array
    {
        $data = Yaml::parse($raw) ?? [];
        return is_array($data) ? $data : throw new \RuntimeException('not a map');
    }

    private function report(string $problem): void
    {
        if ($this->onProblem !== null) {
            ($this->onProblem)($this->file . ': ' . $problem);
        }
    }
}
