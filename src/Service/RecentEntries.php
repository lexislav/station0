<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Log\LoggerInterface;

/**
 * "Continue where you left off" (0.66): the pages and items each account
 * saved last, newest first, in UserPrefs (`recent`, JSON). Only the address,
 * the language and the time are stored; titles and rights are looked up when
 * the list is shown. Fed by the content events (record / moved / deleted) and
 * by a contributor's revision saves, which fire no `*.saved` event.
 *
 * Writing never throws: a busy database must not turn a save into an error.
 */
final class RecentEntries
{
    public const KEY  = 'recent';
    /** Stored: some of them may be gone or closed to the user by the time they are shown. */
    public const KEEP = 20;
    public const SHOW = 10;

    public function __construct(
        private readonly UserPrefs $prefs,
        private readonly ContentRepository $pages,
        private readonly CollectionRepository $collections,
        private readonly NavGroups $groups,
        private readonly ContentRights $rights,
        private readonly string $adminPath,
        /** @var \Closure(): ?int the signed-in admin user */
        private readonly \Closure $userId,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public static function page(string $path): string
    {
        return 'page:' . $path;
    }

    public static function item(string $collection, string $slug): string
    {
        return 'item:' . $collection . '/' . $slug;
    }

    /** The signed-in user saved $entry (page() / item()) in $lang ('' = default). */
    public function record(string $entry, string $lang = ''): void
    {
        $this->safely(function () use ($entry, $lang): void {
            $user = ($this->userId)();
            if ($user === null) {
                return;
            }
            $list = array_filter($this->stored($user), static fn (array $r): bool => $r['e'] !== $entry || $r['l'] !== $lang);
            array_unshift($list, ['e' => $entry, 'l' => $lang, 't' => time()]);
            $this->store($user, array_slice($list, 0, self::KEEP));
        });
    }

    /** Renamed / moved: the entry, and what lies below it, in every account's list. */
    public function moved(string $from, string $to): void
    {
        $this->rewrite(static fn (array $r): array => self::covers($from, $r['e'])
            ? ['e' => $to . substr($r['e'], strlen($from))] + $r : $r);
    }

    /** Deleted with everything below it; with $lang only that translation. */
    public function deleted(string $entry, ?string $lang = null): void
    {
        $this->rewrite(static fn (array $r): ?array => $lang === null
            ? (self::covers($entry, $r['e']) ? null : $r)
            : ($r['e'] === $entry && $r['l'] === $lang ? null : $r));
    }

    /** Content event ⇒ the lists (Bootstrap subscribes `page.*` and `collection.item.*`). */
    public function onEvent(array $payload, string $event): void
    {
        $lang = (string) ($payload['lang'] ?? '');
        if (str_starts_with($event, 'page.')) {
            $entry    = self::page((string) ($payload['path'] ?? ''));
            $previous = isset($payload['previous_path']) ? self::page((string) $payload['previous_path']) : null;
        } else {
            $name     = (string) ($payload['collection'] ?? '');
            $entry    = self::item($name, (string) ($payload['slug'] ?? ''));
            $previous = isset($payload['previous_slug']) ? self::item($name, (string) $payload['previous_slug']) : null;
        }
        if ($previous !== null && $previous !== $entry) {
            $this->moved($previous, $entry);
        }
        match (true) {
            str_ends_with($event, '.translation.deleted') => $this->deleted($entry, $lang),
            str_ends_with($event, '.deleted')             => $this->deleted($entry),
            str_ends_with($event, '.saved')               => $this->record($entry, $lang),
            default                                       => null,
        };
    }

    /**
     * The signed-in user's last entries that still exist and are open to them.
     *
     * @return list<array{title: string, url: string, lang: string, context: string, at: int}>
     */
    public function mine(): array
    {
        $user = ($this->userId)();
        $out  = [];
        foreach ($user !== null ? $this->stored($user) : [] as $r) {
            $row = str_starts_with($r['e'], 'page:')
                ? $this->pageRow(substr($r['e'], 5), $r['l'])
                : $this->itemRow(substr($r['e'], 5), $r['l']);
            if ($row !== null) {
                $out[] = $row + ['lang' => $r['l'], 'at' => $r['t']];
            }
            if (count($out) === self::SHOW) {
                break;
            }
        }
        return $out;
    }

    /** @return array<string, string>|null */
    private function pageRow(string $path, string $lang): ?array
    {
        $page = $this->pages->in($lang, true)->find($path);
        if ($page === null || ($lang !== '' && !$page->translated && $this->pages->in($lang, true)->revision($page) === null)
            || !$this->groups->canAccessPage($page->urlPath) || !$this->rights->maySeePage($page)) {
            return null;
        }
        return [
            'title'   => $page->title,
            'url'     => $this->adminPath . '/pages/' . ($page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/')) . '/edit' . self::langArg($lang),
            'context' => $page->urlPath,
        ];
    }

    /** @return array<string, string>|null */
    private function itemRow(string $ref, string $lang): ?array
    {
        [$name, $slug] = array_pad(explode('/', $ref, 2), 2, '');
        if (!in_array($name, $this->collections->names(), true) || !$this->groups->canAccessCollection($name)) {
            return null;
        }
        $repo = $this->collections->in($lang, true);
        $item = $repo->find($name, $slug);
        if ($item === null || ($lang !== '' && !$item->translated && $repo->revision($item) === null)
            || !$this->rights->maySeeItem($item)) {
            return null;
        }
        $label = $this->collections->schema($name)['label'] ?? null;
        return [
            'title'   => $item->title,
            'url'     => $this->adminPath . '/collections/' . rawurlencode($name) . '/' . rawurlencode($item->slug) . '/edit' . self::langArg($lang),
            'context' => is_string($label) && $label !== '' ? $label : $name,
        ];
    }

    private static function langArg(string $lang): string
    {
        return $lang !== '' ? '?lang=' . rawurlencode($lang) : '';
    }

    /** Is $stored $entry, or a page below it? Nothing is below the homepage: deleting it removes its own file only. */
    private static function covers(string $entry, string $stored): bool
    {
        return $stored === $entry || ($entry !== self::page('/') && str_starts_with($stored, $entry . '/'));
    }

    /** @param \Closure(array{e: string, l: string, t: int}): ?array $change null = drop the row */
    private function rewrite(\Closure $change): void
    {
        $this->safely(function () use ($change): void {
            foreach (array_keys($this->prefs->all(self::KEY)) as $user) {
                $before = $this->stored($user);
                $after  = array_values(array_filter(array_map($change, $before)));
                if ($after !== $before) {
                    $this->store($user, $after);
                }
            }
        });
    }

    /** @return list<array{e: string, l: string, t: int}> */
    private function stored(int $user): array
    {
        $rows = json_decode((string) $this->prefs->get($user, self::KEY), true);
        $out  = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            if (is_array($r) && is_string($r['e'] ?? null) && is_string($r['l'] ?? null) && is_int($r['t'] ?? null)) {
                $out[] = ['e' => $r['e'], 'l' => $r['l'], 't' => $r['t']];
            }
        }
        return $out;
    }

    /** @param array<array{e: string, l: string, t: int}> $rows */
    private function store(int $user, array $rows): void
    {
        $this->prefs->set($user, self::KEY, $rows === [] ? null
            : json_encode(array_values($rows), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    private function safely(\Closure $write): void
    {
        try {
            $write();
        } catch (\Throwable $e) {
            $this->logger?->warning('Recent entries not updated: ' . $e->getMessage());
        }
    }
}
