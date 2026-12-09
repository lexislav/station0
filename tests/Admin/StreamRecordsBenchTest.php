<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * A magazine: one stream of BENCH_RECORDS (1,500) `article` pages with a
 * category select (`options_from: collection:`), timed as full app
 * requests in both `index.check` modes:
 *   - public: a page calling nav_pages() + pages({parent, template, where,
 *     sort, limit, page: 2}),
 *   - admin Structure tree (`/admin/pages`),
 *   - admin stream records view (page 1, and a filtered page).
 * Not part of normal runs:
 *   vendor/bin/phpunit --group bench --filter StreamRecordsBench
 *   BENCH_RECORDS=3000 php -d opcache.enable_cli=1 vendor/bin/phpunit --group bench --filter StreamRecordsBench
 */
#[Group('bench')]
final class StreamRecordsBenchTest extends TestCase
{
    use BootsApp;

    public function testMagazineScaleStream(): void
    {
        $n = (int) (getenv('BENCH_RECORDS') ?: 1500);
        $public = '{% for p in nav_pages("/") %}{{ p.title }}{% endfor %}|'
            . '{% set r = pages({parent: "/magazine", template: "article", where: {category: "film"}, sort: "-publishedat", limit: 10, page: 2}) %}'
            . '{{ r.total }}:{% for p in r %}[{{ p.slug }}]{% endfor %}';
        $this->boot([], pageTemplate: $public, prepare: function (TestSite $site) use ($n): void {
            self::generate($site, $n);
        });

        $cases = [
            'public listing'       => '/magazine',
            'admin structure'      => '/admin/pages',
            'admin stream records' => '/admin/pages?view=streams&stream=%2Fmagazine',
            'admin stream filtered' => '/admin/pages?view=streams&stream=%2Fmagazine&state=draft&f%5Bcategory%5D=film&q=issue&page=2',
            'admin profile (base)' => '/admin/profile',
        ];
        $out = sprintf("\n  %d records, opcache %s\n  %-22s %8s %8s %10s\n", $n, ini_get('opcache.enable_cli') ? 'on' : 'off', '', 'mtime', 'version', 'HTML');
        $rows = [];
        foreach (['mtime', 'version'] as $check) {
            $this->site->configure(['index' => ['check' => $check]]);
            foreach ($cases as $label => $path) {
                $this->get($this->reboot(), $path); // warm: index built, templates compiled
                $runs = [];
                $size = 0;
                for ($i = 0; $i < 5; $i++) {
                    clearstatcache();
                    $app = $this->reboot();
                    $t   = hrtime(true);
                    $res = $this->get($app, $path);
                    $runs[] = (hrtime(true) - $t) / 1e6;
                    self::assertSame(200, $res->getStatusCode(), $label);
                    $size = strlen((string) $res->getBody());
                }
                sort($runs);
                $rows[$label][$check] = $runs[2];
                $rows[$label]['size'] = $size;
            }
        }
        foreach ($rows as $label => $r) {
            $out .= sprintf("  %-22s %6.1f ms %6.1f ms %7.0f kB\n", $label, $r['mtime'], $r['version'], $r['size'] / 1024);
        }
        fwrite(STDERR, $out);
        self::assertGreaterThan(0, $rows['admin stream records']['size']);
    }

    private static function generate(TestSite $site, int $n): void
    {
        $site->write('site/templates/article.twig', '{{ page.title }}');
        $site->write('site/templates/article.blocks.yaml', "fields:\n  perex:\n    type: textarea\n    label: Perex\n"
            . "  category:\n    type: select\n    label: Category\n    options_from: collection:categories\n");
        $site->write('site/content/collections/categories/_collection.yaml', "label: Categories\n");
        $cats = ['film', 'music', 'books', 'theatre', 'art', 'design'];
        foreach ($cats as $c) {
            @mkdir($site->dir . "/site/content/collections/categories/{$c}", 0775, true);
            $site->write("site/content/collections/categories/{$c}/item.txt", "Title: " . ucfirst($c) . "\nStatus: published\n---\n");
        }
        $site->write('site/content/pages/magazine/page.txt', "Title: Magazine\nStatus: published\nAllowedChildTemplates: article\n---\nMagazine\n");
        $states = ['published', 'published', 'published', 'published', 'published', 'published', 'draft', 'archived'];
        $body = str_repeat("Lorem ipsum dolor sit amet, consectetur adipiscing elit. ", 60);
        for ($i = 1; $i <= $n; $i++) {
            $slug = sprintf('issue-%04d', $i);
            $date = date('Y-m-d', 1_500_000_000 + $i * 86_400);
            @mkdir($site->dir . "/site/content/pages/magazine/{$slug}", 0775, true);
            $site->write("site/content/pages/magazine/{$slug}/article.txt",
                "Title: Issue {$i}: a long article title\nStatus: {$states[$i % 8]}\nPublishedAt: {$date}\n"
                . "Author: Writer " . ($i % 17) . "\nCategory: {$cats[$i % 6]}\nPerex: Short perex of article {$i}.\n---\n{$body}\n");
        }
        // Older than the index's parse second, or `mtime` mode re-parses them (racy rule).
        $old = time() - 3600;
        $it  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($site->dir . '/site', \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $file) {
            touch($file->getPathname(), $old);
        }
    }
}
