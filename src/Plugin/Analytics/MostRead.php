<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

use Station0\Service\ContentRepository;
use Station0\Service\NavGroups;
use Station0\Service\PageMoves;

/**
 * The most read pages of the site or of one stream — the dashboard box
 * `analytics:most-read` (0.68).
 *
 * Views are counted per page path, which is the same in every language. Those
 * from before a rename or move count for the page at its new address, as long as
 * PageMoves remembers the move. Pages that are gone, or closed to the
 * signed-in user, are left out.
 */
final class MostRead
{
    public const PERIODS = ['7d', '30d', '90d', '12m'];

    public function __construct(
        private readonly Report $report,
        private readonly ContentRepository $pages,
        private readonly NavGroups $groups,
        private readonly PageMoves $moves,
        private readonly string $adminPath,
    ) {}

    /**
     * @param string $stream path of a page: only what is below it; '' = the whole site
     * @return list<array{title: string, path: string, url: string, visitors: int, pageviews: int}> most visitors first
     */
    public function pages(string $stream, string $period, int $count, string $scope = ''): array
    {
        $range = $this->report->range(in_array($period, self::PERIODS, true) ? $period : '30d');
        $pages = $this->pages->in('');
        // Old addresses whose pages may be in this stream now.
        $moved = array_values(array_filter($this->moves->sources(), function (string $from) use ($stream): bool {
            $to = $this->moves->resolve($from);
            return $stream === '' || ($to !== null && (self::isAt($to, $stream) || self::isAt($stream, $to)));
        }));
        $rows = $this->report->scoped($scope)->pages($range['from'], $range['to'], $stream === '' ? [] : [$stream], $stream === '' ? [] : $moved);

        $sums = [];
        foreach ($rows as $path => $n) {
            $path = (string) $path;
            if (array_any($moved, static fn (string $from): bool => self::isAt($path, $from)) && $pages->find($path) === null) {
                $path = $this->moves->resolve($path) ?? $path;
            }
            if ($stream !== '' && ($path === $stream || !self::isAt($path, $stream))) {
                continue;
            }
            $sums[$path] = [($sums[$path][0] ?? 0) + $n['visitors'], ($sums[$path][1] ?? 0) + $n['pageviews']];
        }
        uksort($sums, static fn (int|string $a, int|string $b): int => [...$sums[$b], (string) $a] <=> [...$sums[$a], (string) $b]);

        $out = [];
        foreach ($sums as $path => [$visitors, $views]) {
            $page = $pages->find((string) $path);
            if ($page === null || !$this->groups->canAccessPage($page->urlPath)) {
                continue;
            }
            $out[] = [
                'title'     => $page->title,
                'path'      => $page->urlPath,
                'url'       => $this->adminPath . '/pages/' . ($page->urlPath === '/' ? '~' : ltrim($page->urlPath, '/')) . '/edit',
                'visitors'  => $visitors,
                'pageviews' => $views,
            ];
            if (count($out) >= $count) {
                break;
            }
        }
        return $out;
    }

    /** Is $path $top or below it? */
    private static function isAt(string $path, string $top): bool
    {
        return $path === $top || str_starts_with($path, rtrim($top, '/') . '/');
    }
}
