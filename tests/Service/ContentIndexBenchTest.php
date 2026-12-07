<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentIndex;
use Station0\Service\ContentRepository;

/**
 * A listing "request" on a large generated site: main menu (navChildren),
 * one section listing (children) and a collection (items) — without an
 * index (every file parsed, as before the index) and with the stored index
 * in both check modes. Not part of normal runs:
 *   vendor/bin/phpunit --group bench
 *   BENCH_PAGES=5000 BENCH_ITEMS=10000 vendor/bin/phpunit --group bench
 * Run with `php -d opcache.enable_cli=1` for numbers close to PHP-FPM.
 */
#[Group('bench')]
final class ContentIndexBenchTest extends TestCase
{
    private string $root;

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testListingRequestOnALargeSite(): void
    {
        $pagesN = (int) (getenv('BENCH_PAGES') ?: 5000);
        $itemsN = (int) (getenv('BENCH_ITEMS') ?: 10000);
        $this->root = sys_get_temp_dir() . '/s0-index-bench-' . bin2hex(random_bytes(4));
        $pagesDir   = $this->root . '/pages';
        $collDir    = $this->root . '/collections';
        $cacheDir   = $this->root . '/cache';
        self::generate($pagesDir, $collDir, $pagesN, $itemsN);

        $request = function (?string $check) use ($pagesDir, $collDir, $cacheDir): array {
            clearstatcache();
            $index = $check === null ? null : new ContentIndex($pagesDir, $collDir, null, null, null, $cacheDir, $check);
            $t     = hrtime(true);
            $pages = new ContentRepository($pagesDir, null, null, null, null, null, $index ?? new ContentIndex($pagesDir, null));
            $items = new CollectionRepository($collDir, null, null, $index ?? new ContentIndex(null, $collDir));
            $nav      = count($pages->navChildren('/'));
            $listing  = count($pages->children('/sec3'));
            $products = count($items->items('products', true));
            return [(hrtime(true) - $t) / 1e6, $nav + $listing + $products];
        };

        $t = hrtime(true);
        [$coldMs, $n] = $request(null);
        $results = ['no index (scan)' => $coldMs];

        $rebuild = (new ContentIndex($pagesDir, $collDir, null, null, null, $cacheDir))->rebuild();
        $results['index:rebuild'] = (hrtime(true) - $t) / 1e6 - $coldMs;
        foreach ([ContentIndex::CHECK_MTIME, ContentIndex::CHECK_VERSION] as $mode) {
            $request($mode); // first include (compile / opcache)
            $runs = [];
            for ($i = 0; $i < 5; $i++) {
                [$ms, $m] = $request($mode);
                self::assertSame($n, $m);
                $runs[] = $ms;
            }
            sort($runs);
            $results["index, {$mode}"] = $runs[2];
        }

        $size = filesize($cacheDir . '/' . ContentIndex::INDEX_FILE);
        $out  = sprintf("\n  %d pages, %d items, index %.1f MB, opcache %s\n", $rebuild['pages'], $rebuild['items'], $size / 1048576, ini_get('opcache.enable_cli') ? 'on' : 'off');
        foreach ($results as $label => $ms) {
            $out .= sprintf("  %-18s %8.1f ms\n", $label, $ms);
        }
        fwrite(STDERR, $out);
        self::assertLessThan($coldMs, $results['index, version']);
    }

    /** 50 sections of pages (10 % drafts) and one collection. */
    private static function generate(string $pagesDir, string $collDir, int $pagesN, int $itemsN): void
    {
        $sections = 50;
        $per      = max(1, intdiv($pagesN, $sections));
        $body     = str_repeat('Lorem ipsum dolor sit amet, consectetur adipiscing elit. ', 40);
        @mkdir($pagesDir, 0775, true);
        file_put_contents("{$pagesDir}/page.txt", "Title: Home\n---\nHome\n");
        for ($s = 0; $s < $sections; $s++) {
            @mkdir("{$pagesDir}/sec{$s}", 0775, true);
            file_put_contents("{$pagesDir}/sec{$s}/page.txt", "Title: Section {$s}\nSort: {$s}\nAllowedChildTemplates: article\n---\n{$body}");
            for ($i = 0; $i < $per; $i++) {
                @mkdir("{$pagesDir}/sec{$s}/post-{$i}", 0775, true);
                $status = $i % 10 === 0 ? 'draft' : 'published';
                file_put_contents(
                    "{$pagesDir}/sec{$s}/post-{$i}/article.txt",
                    "Title: Post {$s}-{$i}\nStatus: {$status}\nPublishedAt: 2026-01-" . sprintf('%02d', 1 + $i % 28)
                    . "\nSummary: |\n  A summary of post {$i},\n  on two lines.\nCategory: cat" . ($i % 5) . "\n---\n{$body}",
                );
            }
        }
        @mkdir("{$collDir}/products", 0775, true);
        file_put_contents("{$collDir}/products/_collection.yaml", "label: Products\nfields:\n  price: {type: number}\n");
        for ($i = 0; $i < $itemsN; $i++) {
            @mkdir("{$collDir}/products/p{$i}", 0775, true);
            file_put_contents("{$collDir}/products/p{$i}/item.txt", "Title: Product {$i}\nPrice: {$i}\n---\nBody of product {$i}\n");
        }
        // Older than the index, as on a real site (no racy re-reads).
        exec('find ' . escapeshellarg(dirname($pagesDir)) . ' -exec touch -t 202601010000 {} +');
    }
}
