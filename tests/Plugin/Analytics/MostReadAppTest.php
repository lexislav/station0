<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\Analytics\MostRead;
use Station0\Plugin\Analytics\Store;
use Station0\Service\PageMoves;
use Station0\Tests\Plugin\TestSite;

/** The dashboard box "Most read" and the daily rows it is counted from. */
final class MostReadAppTest extends TestCase
{
    use BootsAnalytics;

    private function site(): App
    {
        $this->now = strtotime('2026-06-10 12:00:00');
        return $this->boot([], null, function (TestSite $site): void {
            foreach (['news' => "Title: News\nAllowedChildTemplates: page", 'news/a' => 'Title: Alpha', 'news/b' => 'Title: Beta', 'news/closed' => "Title: Closed\nRoles: admin",
                'newsletter' => 'Title: Newsletter'] as $path => $head) {
                @mkdir($site->dir . '/site/content/pages/' . $path, 0775, true);
                $site->write("site/content/pages/{$path}/page.txt", $head . "\nStatus: published\n---\n");
            }
            $site->write('site/content/_dashboard.yaml', "boxes: [{box: analytics:most-read, settings: {stream: /news}}]\n");
        });
    }

    /** $n visitors of $path on $day, rolled up. */
    private function views(string $day, array $paths): void
    {
        $pdo = $this->container->get(Store::class)->pdo();
        foreach (['', '_b'] as $s) {
            $pdo->prepare("INSERT OR IGNORE INTO daily{$s} (day, visitors, visits, pageviews, bounces) VALUES (?, 1, 1, 1, 0)")->execute([$day]);
            foreach ($paths as $path => $n) {
                $pdo->prepare("INSERT INTO daily_dim{$s} (day, dim, value, visitors, visits, pageviews, bounces) VALUES (?, 'page', ?, ?, ?, ?, 0)")->execute([$day, $path, $n, $n, $n * 2]);
            }
        }
    }

    private function top(string $stream, string $period = '30d', int $count = 10): array
    {
        return array_column($this->container->get(MostRead::class)->pages($stream, $period, $count, 'b'), 'visitors', 'path');
    }

    public function testRanksThePagesBelowAStreamWithTodayAndThePeriod(): void
    {
        $app = $this->site();
        $this->visit($app, '/news/b');
        $this->visit($app, '/news');
        $this->flush();
        $this->views('2026-06-09', ['/news' => 50, '/news/a' => 5, '/news/b' => 4, '/news/gone' => 30, '/news/closed' => 9, '/newsletter' => 40, '/about' => 20]);
        $this->views('2026-05-20', ['/news/b' => 3]);
        $this->views('2026-04-01', ['/news/a' => 100]);
        $this->reboot(Role::EDITOR);

        self::assertSame(['/news/b' => 8, '/news/a' => 5], $this->top('/news'), 'not the stream, gone and closed pages, nor /newsletter');
        self::assertSame(['/news/a' => 5, '/news/b' => 5], $this->top('/news', '7d'));
        self::assertSame(['/news/a' => 105], $this->top('/news', '90d', 1));
        self::assertSame(['/news', '/newsletter', '/about'], array_slice(array_keys($this->top('')), 0, 3));
        $this->reboot(Role::ADMIN);
        self::assertSame(['/news/closed' => 9, '/news/b' => 8], $this->top('/news', '30d', 2));
    }

    public function testViewsFromBeforeAMoveCountAtTheNewAddress(): void
    {
        $this->site();
        $this->views('2026-06-08', ['/old/a' => 7, '/b' => 6, '/news/b' => 1, '/about/was-here' => 9, '/news/left' => 3]);
        $this->reboot(Role::EDITOR);
        $moves = $this->container->get(PageMoves::class);
        $moves->record('/old', '/news');              // the stream was renamed
        $moves->record('/b', '/news/b');              // a page moved into it
        $moves->record('/news/left', '/about');       // and one out of it
        self::assertSame(['/news/a' => 7, '/news/b' => 7], $this->top('/news'));
        self::assertSame(3, $this->top('')['/about']);
    }

    public function testTheBox(): void
    {
        $this->site();
        $this->views('2026-06-09', ['/news/a' => 1234]);
        $app  = $this->reboot(Role::EDITOR);
        $html = (string) $this->visit($app, '/admin')->getBody();
        self::assertStringContainsString('Most read: News</h2>', $html);
        preg_match('~data-box-src="([^"]+most-read[^"]+)"~', $html, $m);
        $box = (string) $this->visit($this->reboot(Role::EDITOR), html_entity_decode($m[1]))->getBody();
        self::assertStringContainsString('<a href="/admin/pages/news/a/edit" title="/news/a">Alpha</a>', $box);
        self::assertMatchesRegularExpression('~1.{1,6}234~u', $box);
        self::assertStringContainsString('Visitors, 30 days', $box);
        $this->container->get(Store::class)->purge();
        self::assertStringContainsString('No visits counted in this period.',
            (string) $this->visit($this->reboot(Role::EDITOR), '/admin/dashboard/box/analytics/most-read')->getBody());
        // Nobody arranged the dashboard: it is on offer, not there.
        $this->site->write('site/content/_dashboard.yaml', '');
        self::assertStringNotContainsString('most-read', (string) $this->visit($this->reboot(Role::EDITOR), '/admin')->getBody());
    }

    public function testADayKeepsTheFirstPagesOfEveryFolder(): void
    {
        $rows = [];
        for ($i = 0; $i < 600; $i++) {
            $rows[] = ['value' => "/big/{$i}"];
        }
        for ($i = 0; $i < 60; $i++) {
            $rows[] = ['value' => "/small/{$i}"];
        }
        $kept = array_column(Store::keptPages($rows), 'value');
        self::assertCount(Store::ROLLUP_LIMIT + Store::PAGES_PER_FOLDER, $kept);
        self::assertSame('/big/499', $kept[499]);
        self::assertSame(['/small/0', '/small/49'], [$kept[500], end($kept)]);

        // Hundreds of folders: the first page of each before any second one.
        for ($i = 0; $i < 1000; $i++) {
            $rows[] = ['value' => "/many/{$i}/x"];
        }
        $kept = array_column(Store::keptPages($rows), 'value');
        self::assertCount(Store::ROLLUP_LIMIT + Store::PAGES_EXTRA, $kept);
        self::assertContains('/small/0', $kept);
        self::assertNotContains('/small/1', $kept);
        self::assertSame([['value' => '/']], Store::keptPages([['value' => '/']]));
    }

    public function testTheRollupWritesThem(): void
    {
        $this->now = strtotime('2026-06-10 12:00:00');
        $this->boot();
        $store = $this->container->get(Store::class);
        $pdo   = $store->pdo();
        $hit   = $pdo->prepare("INSERT INTO hits (ts, day, path, visitor, vstart) VALUES (?, '2026-06-09', ?, ?, 1)");
        $visit = $pdo->prepare("INSERT INTO visits (visitor, vstart, day, n, last) VALUES (?, 1, '2026-06-09', 1, 0)");
        $pdo->beginTransaction();
        for ($i = 0; $i < 510; $i++) {
            $visit->execute(["v{$i}"]);
            foreach ([0, 1] as $_) {
                $hit->execute([strtotime('2026-06-09 10:00:00'), "/big/{$i}", "v{$i}"]);
            }
        }
        $hit->execute([strtotime('2026-06-09 10:00:00'), '/small/only', 'v0']);
        $pdo->commit();
        $store->rollup('2026-06-09');
        $n = fn (string $dim): int => (int) $pdo->query("SELECT COUNT(*) FROM daily_dim WHERE dim = '{$dim}'")->fetchColumn();
        self::assertSame(501, $n('page'));
        self::assertSame(1, (int) $pdo->query("SELECT visitors FROM daily_dim WHERE dim = 'page' AND value = '/small/only'")->fetchColumn());
    }
}
