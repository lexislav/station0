<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\Events;
use Station0\Support\Visibility;

/**
 * Keeps the rendered-HTML cache honest about time.
 *
 * Whether a page is live is decided per request, but rendered bodies are
 * cached — and a block template may call child_pages() / collection(), so
 * another page's PublishAt / ExpireAt can be baked into cached HTML. Saves
 * flush the cache; time passing does not. This stores the next scheduled
 * transition (min future PublishAt / ExpireAt / legacy PublishedAt of all
 * pages and collection items) as a cache entry and flushes the cache once
 * it is reached.
 *
 * Cost: one cache read per request; a full content scan only after a flush
 * (every admin save flushes) or a transition.
 *
 * Each scan also reports what changed state on its own since the previous
 * scan — event `visibility.changed` with `pages` / `items` lists — so
 * listeners (the `seo` plugin's IndexNow) learn about scheduled publishing.
 * The time of the previous scan lives in a marker file outside the cache
 * entries ($marker), so a flush in between loses nothing; the first scan
 * (no marker yet) only sets it.
 */
final class VisibilityHorizon
{
    public const KEY = 'visibility:horizon';

    private const NONE = 'none';

    private bool $checked = false;

    public function __construct(
        private readonly FileCache $cache,
        private readonly ContentRepository $pages,
        private readonly ?CollectionRepository $collections = null,
        private readonly ?Languages $languages = null,
        private readonly ?string $marker = null,
        /** @var ?\Closure(): Events */
        private readonly ?\Closure $events = null,
    ) {}

    /**
     * Flushes the cache when a scheduled transition has passed since it was
     * filled (or when the horizon is unknown). Runs once per instance (= per
     * request) unless $now is given. Returns true when it flushed.
     */
    public function check(?int $now = null): bool
    {
        if ($this->checked && $now === null) {
            return false;
        }
        $this->checked = true;
        $now ??= time();

        $stored = $this->cache->get(self::KEY);
        if ($stored === self::NONE || ($stored !== null && (int) $stored > $now)) {
            return false;
        }

        // Transition passed — or no horizon yet (fresh cache, first run after
        // an upgrade): nothing cached can be trusted to be time-correct.
        $this->cache->flush();
        $since = $this->lastScan();
        $this->markScan($now);
        $scan = $this->scan($now, $since);
        $this->cache->set(self::KEY, $scan['next'] === null ? self::NONE : (string) $scan['next']);
        if (($scan['pages'] !== [] || $scan['items'] !== []) && $this->events !== null) {
            try {
                ($this->events)()->dispatch('visibility.changed', ['pages' => $scan['pages'], 'items' => $scan['items']]);
            } catch (\Throwable) {
                // Listeners never break the page render.
            }
        }
        return true;
    }

    /** Next moment any page or collection item changes state on its own; null = none pending. */
    public function next(int $now): ?int
    {
        return $this->scan($now)['next'];
    }

    /**
     * Pages and collection items whose PublishAt / ExpireAt (legacy
     * PublishedAt) lies in ($since, $now] — what changed state on its own.
     * Only `published` entries schedule (a draft ignores its dates).
     *
     * @return array{pages: list<array{path: string, lang: string, transition: string, at: int}>,
     *   items: list<array{collection: string, slug: string, lang: string, transition: string, at: int}>}
     */
    public function passed(int $since, int $now): array
    {
        $scan = $this->scan($now, $since);
        return ['pages' => $scan['pages'], 'items' => $scan['items']];
    }

    /**
     * @return array{next: ?int, pages: list<array<string, mixed>>, items: list<array<string, mixed>>}
     */
    private function scan(int $now, ?int $since = null): array
    {
        $next   = null;
        $passed = ['pages' => [], 'items' => []];
        $note   = function (string $kind, array $id, string $status, ?int $publish, ?int $expire) use (&$passed, $since, $now): void {
            if ($since === null || $status !== Visibility::PUBLISHED) {
                return;
            }
            foreach (['publish' => $publish, 'expire' => $expire] as $transition => $at) {
                if ($at !== null && $at > $since && $at <= $now) {
                    $passed[$kind][] = $id + ['transition' => $transition, 'at' => $at];
                }
            }
        };
        // One cache for every language: each translation schedules on its own.
        $views = [$this->pages->in('')];
        foreach ($this->languages?->codes() ?? [] as $code) {
            if (!$this->languages->isDefault($code)) {
                $views[] = $this->pages->in($code);
            }
        }
        foreach ($views as $pages) {
            foreach ($pages->all() as $page) {
                $next = self::min($next, Visibility::nextTransition(
                    $page->status, $page->publishAt, $page->expireAt, $page->publishedAt, $now,
                ));
                $note('pages', ['path' => $page->urlPath, 'lang' => $page->lang], $page->status,
                    $page->publishTime(), $page->expireTime());
            }
        }
        if ($this->collections !== null) {
            $views = [$this->collections->in('')];
            foreach ($this->languages?->codes() ?? [] as $code) {
                if (!$this->languages->isDefault($code)) {
                    $views[] = $this->collections->in($code);
                }
            }
            foreach ($views as $collections) {
                foreach ($collections->names() as $name) {
                    foreach ($collections->items($name, true) as $item) {
                        $next = self::min($next, Visibility::nextTransition(
                            $item->status, $item->publishAt, $item->expireAt, null, $now,
                        ));
                        $note('items', ['collection' => $name, 'slug' => $item->slug, 'lang' => $item->lang], $item->status,
                            Visibility::timestamp($item->publishAt), Visibility::timestamp($item->expireAt));
                    }
                }
            }
        }
        return ['next' => $next] + $passed;
    }

    private function lastScan(): ?int
    {
        if ($this->marker === null || !is_file($this->marker)) {
            return null;
        }
        $ts = (int) trim((string) @file_get_contents($this->marker));
        return $ts > 0 ? $ts : null;
    }

    private function markScan(int $now): void
    {
        if ($this->marker !== null) {
            @file_put_contents($this->marker, (string) $now, LOCK_EX);
        }
    }

    private static function min(?int $a, ?int $b): ?int
    {
        return $a === null ? $b : ($b === null ? $a : min($a, $b));
    }
}
