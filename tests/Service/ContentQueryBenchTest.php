<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Station0\Service\AccessPolicy;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentIndex;
use Station0\Service\ContentQuery;
use Station0\Service\ContentRepository;

/**
 * A filter listing on a large stream (a magazine's /clanky): 20 pages()
 * calls per request — the listing plus one count per filter value, as a
 * template that prints "Reviews (382)" makes them — and the same counts
 * from one facet query after the listing (the first call of a request
 * builds the stream's pages, reported apart). Public site, no members-only page. Each "request"
 * is a new index + repositories on the stored index (mtime check, as the
 * default). Not part of normal runs:
 *   vendor/bin/phpunit --group bench
 *   BENCH_CHILDREN=5000 vendor/bin/phpunit --group bench
 */
#[Group('bench')]
final class ContentQueryBenchTest extends TestCase
{
    private const RUBRIKY = ['recenze', 'rozhovory', 'zpravy', 'eseje', 'reportaze', 'komentare'];
    private const ZANRY   = ['rock', 'jazz', 'pop', 'folk', 'metal', 'elektronika', 'hiphop', 'klasika', 'punk', 'blues', 'soul', 'world'];

    private string $root;

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testFilterListingOnALargeStream(): void
    {
        $n          = (int) (getenv('BENCH_CHILDREN') ?: 1200);
        $this->root = sys_get_temp_dir() . '/s0-query-bench-' . bin2hex(random_bytes(4));
        $pagesDir   = $this->root . '/pages';
        $cacheDir   = $this->root . '/cache';
        self::generate($pagesDir, $n);
        (new ContentIndex($pagesDir, null, null, null, null, $cacheDir))->rebuild();

        $request = function (string $mode) use ($pagesDir, $cacheDir): array {
            clearstatcache();
            $index = new ContentIndex($pagesDir, null, null, null, null, $cacheDir);
            $pages = new ContentRepository($pagesDir, null, null, null, null, null, $index);
            $items = new CollectionRepository($this->root . '/collections', null, null, $index);
            $query = new ContentQuery($pages, $items, new AccessPolicy(['mode' => 'public'], fn (string $p) => $pages->in('')->find($p), $index));
            $index->pageCount(); // load the stored index outside the measurement
            $base = ['parent' => '/clanky', 'template' => 'article'];

            $counts = [];
            if ($mode === 'calls') {
                $t = hrtime(true);
                $query->pages($base + ['limit' => 20, 'page' => 1]);
                foreach (self::RUBRIKY as $r) {
                    $counts['rubrika'][$r] = $query->pages($base + ['where' => ['rubrika' => '/rubriky/' . $r], 'limit' => 1])->total;
                }
                foreach (self::ZANRY as $z) {
                    $counts['zanry'][$z] = $query->pages($base + ['where' => ['zanry' => $z], 'limit' => 1])->total;
                }
                $query->pages($base + ['where' => ['rubrika' => '/rubriky/recenze'], 'count' => true]);
            } else {
                $t = hrtime(true);
                $query->pages($base + ['limit' => 20, 'page' => 1]); // the listing first, as on the page
                if ($mode === 'facets') {
                    $t = hrtime(true);
                    $res = $query->pages($base + ['facets' => ['rubrika', 'zanry'], 'count' => true]);
                    foreach (self::RUBRIKY as $r) {
                        $counts['rubrika'][$r] = $res->facet('rubrika', '/rubriky/' . $r);
                    }
                    foreach (self::ZANRY as $z) {
                        $counts['zanry'][$z] = $res->facet('zanry', $z);
                    }
                }
            }
            return [(hrtime(true) - $t) / 1e6, $counts];
        };

        $results = [];
        $answers = [];
        $labels = ['first' => 'first call (build)', 'calls' => '20 pages() calls', 'facets' => 'facet query'];
        foreach ($labels as $mode => $label) {
            $request($mode); // warm-up (compile / opcache)
            $runs = [];
            for ($i = 0; $i < 7; $i++) {
                [$ms, $answers[$mode]] = $request($mode);
                $runs[] = $ms;
            }
            sort($runs);
            $results[$label] = $runs[3];
        }

        $out = sprintf("\n  stream of %d children, opcache %s\n", $n, ini_get('opcache.enable_cli') ? 'on' : 'off');
        foreach ($results as $label => $ms) {
            $out .= sprintf("  %-18s %8.1f ms\n", $label, $ms);
        }
        fwrite(STDERR, $out);

        self::assertSame($answers['calls'], $answers['facets']);
        self::assertSame($n, array_sum($answers['facets']['rubrika']));
        if ($n <= 1200) {
            self::assertLessThan(30, $results['20 pages() calls']);
            self::assertLessThan(5, $results['facet query']);
        }
    }

    private static function generate(string $pagesDir, int $n): void
    {
        @mkdir($pagesDir . '/clanky', 0775, true);
        @mkdir($pagesDir . '/rubriky', 0775, true);
        file_put_contents($pagesDir . '/home.txt', "Title: Home\n---\n");
        file_put_contents($pagesDir . '/clanky/page.txt', "Title: Články\nAllowedChildTemplates: article\n---\n");
        file_put_contents($pagesDir . '/rubriky/page.txt', "Title: Rubriky\n---\n");
        foreach (self::RUBRIKY as $r) {
            @mkdir("{$pagesDir}/rubriky/{$r}");
            file_put_contents("{$pagesDir}/rubriky/{$r}/page.txt", "Title: " . ucfirst($r) . "\n---\n");
        }
        for ($i = 1; $i <= $n; $i++) {
            $dir = sprintf('%s/clanky/clanek-%05d', $pagesDir, $i);
            @mkdir($dir);
            $zanry = '';
            foreach (array_unique([$i % 12, ($i * 5) % 12]) as $z) {
                $zanry .= '  - ' . self::ZANRY[$z] . "\n";
            }
            file_put_contents($dir . '/article.txt', sprintf(
                "Title: Článek %d\nPublishedAt: %s\nRubrika: /rubriky/%s\nZanry:\n%s---\nBody %d\n",
                $i,
                date('Y-m-d', 1_600_000_000 + $i * 86_400),
                self::RUBRIKY[$i % 6],
                $zanry,
                $i,
            ));
        }
    }
}
