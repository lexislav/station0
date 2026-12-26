<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Plugin\Registrar;
use Station0\Support\AtomicFile;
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

    public function __construct(
        private readonly string $file,
        /** @var (\Closure(string $problem): void)|null */
        private readonly ?\Closure $onProblem = null,
    ) {}

    /**
     * Entries in order, each `{type: page|collection|link|<built-in>, …}` with
     * `path` / `name` / `url` + `label`. Unknown entries are reported and left
     * out, a repeated one counts once. null = not set, [] = no card at all.
     *
     * @return list<array<string, mixed>>|null
     */
    public function actions(): ?array
    {
        $raw = $this->data()['actions'] ?? null;
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            $this->report('`actions` must be a list');
            return null;
        }
        $out = [];
        foreach ($raw as $i => $entry) {
            $action = self::action($entry);
            if ($action === null) {
                $this->report('entry ' . ($i + 1) . ' of `actions` is not known');
                continue;
            }
            $out[$action['type'] . ' ' . ($action['path'] ?? $action['name'] ?? $action['url'] ?? '')] ??= $action;
        }
        return array_values($out);
    }

    /**
     * Boxes in order (DashboardBoxes): `box` = `core:<name>` or
     * `<plugin>:<widget>`, `size` null = the box's own. null = not set, [] = no
     * box at all. A box of a plugin that is off stays in the list, unknown here.
     *
     * @return list<array{box: string, size: ?string}>|null
     */
    public function boxes(): ?array
    {
        $raw = $this->data()['boxes'] ?? null;
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            $this->report('`boxes` must be a list');
            return null;
        }
        $out = [];
        foreach ($raw as $i => $entry) {
            $id   = trim((string) (is_array($entry) && is_scalar($entry['box'] ?? null) ? $entry['box'] : (is_string($entry) ? $entry : '')));
            $size = is_array($entry) ? ($entry['size'] ?? null) : null;
            if (!preg_match('/^[a-z][a-z0-9-]*:[a-z0-9][a-z0-9_-]*$/', $id)
                || (str_starts_with($id, 'core:') && !isset(DashboardBoxes::CORE[$id]))) {
                $this->report('entry ' . ($i + 1) . ' of `boxes` is not known');
                continue;
            }
            if ($size !== null && !in_array($size, Registrar::WIDGET_SIZES, true)) {
                $this->report('entry ' . ($i + 1) . ' of `boxes`: size is one of ' . implode(', ', Registrar::WIDGET_SIZES));
                $size = null;
            }
            $out[$id] ??= ['box' => $id, 'size' => $size];
        }
        return array_values($out);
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
     * follow. Only the paths change in the file, comments and spelling stay
     * (a spelling the pattern can't find: the file is written anew).
     *
     * @return bool whether the file changed
     * @throws \RuntimeException the file can't be written (unchanged)
     */
    public function pageMoved(string $from, string $to): bool
    {
        if ($from === $to || $from === '/' || !is_file($this->file)) {
            return false;
        }
        // The lock lives outside the content dir, so no stray file ends up in git.
        $lock = sys_get_temp_dir() . '/station0-dashboard-' . sha1($this->file) . '.lock';
        return (bool) AtomicFile::locked($lock, function () use ($from, $to): bool {
            $raw  = (string) file_get_contents($this->file);
            $data = self::parse($raw);
            if (!is_array($data['actions'] ?? null)) {
                return false;
            }
            $moved = $data;
            foreach ($moved['actions'] as $i => $entry) {
                $path = is_array($entry) && is_string($entry['page'] ?? null) ? NavGroups::pagePath($entry['page']) : null;
                if ($path !== null && ($path === $from || str_starts_with($path, $from . '/'))) {
                    $moved['actions'][$i]['page'] = $to . substr($path, strlen($from));
                }
            }
            if ($moved === $data) {
                return false;
            }
            $text = (string) preg_replace_callback(
                '~(\bpage:[ \t]*["\']?)' . preg_quote($from, '~') . '(?=[/"\'\s,}]|$)~m',
                static fn (array $m): string => $m[1] . $to,
                $raw,
            );
            try {
                $same = self::parse($text) === $moved;
            } catch (\Throwable) {
                $same = false;
            }
            AtomicFile::write($this->file, $same ? $text : Yaml::dump($moved, 4, 2));
            $this->data = null;
            return true;
        });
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
