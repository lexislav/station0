<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Plugin\Analytics\Bots;
use Station0\Plugin\Analytics\Report;
use Station0\Plugin\Analytics\Store;

/** Probable bots in server mode: long, regular visits are flagged and left out of the reports; people stay. */
final class BotHeuristicsTest extends TestCase
{
    use BootsAnalytics;

    private string $dir;
    private int $clock;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-bots-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->clock = (int) strtotime('2026-12-09 03:00:00');
    }

    protected function tearDown(): void
    {
        $this->container?->get(\Station0\Plugin\Analytics\Collector::class)->flush();
        $this->site?->remove();
        unset($_SESSION);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function store(): Store
    {
        return new Store($this->dir . '/a.sqlite', 30, 25, fn () => $this->clock);
    }

    /** @param list<int> $gaps seconds between page views */
    private function walk(Store $s, string $who, array $gaps, string $start): void
    {
        $this->clock = (int) strtotime($start);
        $s->record(['path' => '/p0', 'fingerprint' => $who]);
        foreach ($gaps as $i => $gap) {
            $this->clock += $gap;
            $s->record(['path' => '/p' . ($i + 1), 'fingerprint' => $who]);
        }
    }

    /** A crawler: $n pages, 4–8 s apart. */
    private static function crawler(int $n): array
    {
        $gaps = [];
        for ($i = 1; $i < $n; $i++) {
            $gaps[] = 4 + ($i * 7) % 5;
        }
        return $gaps;
    }

    public function testRules(): void
    {
        $at = fn (array $gaps): array => array_reduce($gaps, fn (array $ts, int $g) => [...$ts, end($ts) + $g], [1000]);
        self::assertTrue(Bots::isSuspect($at(self::crawler(25))), 'regular, a few seconds apart');
        self::assertFalse(Bots::isSuspect($at(self::crawler(15))), 'too short to tell');
        // A person reading 30 pages: seconds to minutes between them.
        $reader = [12, 95, 40, 7, 180, 33, 61, 9, 240, 15, 70, 28, 5, 130, 44, 19, 300, 22, 8, 66, 35, 150, 11, 90, 27, 48, 6, 200, 38];
        self::assertFalse(Bots::isSuspect($at($reader)));
        // Regular but slow (a slideshow, 2 minutes a page): not flagged.
        self::assertFalse(Bots::isSuspect($at(array_fill(0, 30, 120))));
        // Irregular but 150 pages at ~3 s: flagged.
        $fast = [];
        for ($i = 0; $i < 150; $i++) {
            $fast[] = $i % 10 === 0 ? 400 : 1 + $i % 4;
        }
        self::assertTrue(Bots::isSuspect($at($fast)));
        self::assertTrue(Bots::isSuspect(array_fill(0, 25, 1000)), 'all in the same second');
    }

    public function testFlaggedAtRollupAndLeftOutOfTheReport(): void
    {
        $s = $this->store();
        $this->walk($s, 'bot', self::crawler(40), '2026-12-09 03:10:00');
        $this->walk($s, 'reader', [12, 95, 40, 7, 180, 33, 61, 9, 240, 15, 70, 28, 5, 130, 44, 19, 300, 22, 8, 66, 35], '2026-12-09 10:00:00');
        $this->walk($s, 'quick', [30, 20], '2026-12-09 12:00:00');

        // Today (no rollup yet): flagged when a report asks.
        $r = new Report($s);
        self::assertSame(65, $r->totals('2026-12-09', '2026-12-09')['pageviews']);
        $clean = $r->scoped('b')->totals('2026-12-09', '2026-12-09');
        self::assertSame([25, 2], [$clean['pageviews'], $clean['visitors']]);
        self::assertSame(40, (int) $s->pdo()->query('SELECT COUNT(*) FROM hits WHERE bot = 1')->fetchColumn());

        // Next day: the rollup flags and splits; stored hits are kept.
        $this->clock = (int) strtotime('2026-12-10 09:00:00');
        $s->record(['path' => '/', 'fingerprint' => 'x']);
        self::assertSame(1, (int) $s->pdo()->query("SELECT COUNT(*) FROM daily_b WHERE day = '2026-12-09'")->fetchColumn());
        self::assertSame(25, $r->scoped('b')->totals('2026-12-09', '2026-12-09')['pageviews']);
        self::assertSame(65, $r->totals('2026-12-09', '2026-12-09')['pageviews']);
        self::assertSame(66, (int) $s->pdo()->query('SELECT COUNT(*) FROM hits')->fetchColumn());
        $pages = array_column($r->scoped('b')->dimension('page', '2026-12-09', '2026-12-09', [], 100), 'pageviews', 'value');
        self::assertSame(2, $pages['/p0']);   // reader and quick, not the bot
        self::assertArrayNotHasKey('/p30', $pages, 'only the bot reached page 30');
        self::assertSame(1, $r->scoped('b')->pageViews(7)['/p21'] ?? 0);
    }

    public function testTodaysMarkingIsSharedAcrossRequestsAndWritesOnlyChanges(): void
    {
        $this->walk($this->store(), 'bot', self::crawler(40), '2026-12-09 03:10:00');

        // First report request: flags the crawler.
        self::assertTrue($this->store()->markBotsToday());
        $flagged = fn (): int => (int) $this->store()->pdo()->query('SELECT COUNT(*) FROM hits WHERE bot = 1')->fetchColumn();
        self::assertSame(40, $flagged());

        // Next requests (switching report views): no new views ⇒ nothing to do,
        // even after a minute.
        self::assertFalse($this->store()->markBotsToday());
        $this->clock += 3600;
        self::assertFalse($this->store()->markBotsToday());

        // A new view: marked again, but not within a minute of the last run.
        $s = $this->store();
        $s->record(['path' => '/', 'fingerprint' => 'person']);
        self::assertTrue($this->store()->markBotsToday());
        $s->record(['path' => '/x', 'fingerprint' => 'person']);
        $this->clock += 10;
        self::assertFalse($this->store()->markBotsToday(), 'within MARK_EVERY');
        $this->clock += Store::MARK_EVERY;
        $s2 = $this->store();
        self::assertSame(1, $s2->markBots('2026-12-09'));
        self::assertSame(0, (int) $s2->pdo()->query('SELECT total_changes()')->fetchColumn(), 'unchanged flags: no writes');
        self::assertSame(40, $flagged());

        // A visit that stops looking like a bot is cleared.
        $this->store()->pdo()->exec("UPDATE visits SET n = 1 WHERE n >= 20");
        self::assertSame(0, $this->store()->markBots('2026-12-09'));
        self::assertSame(0, $flagged());
    }

    public function testTrafficPageLeavesOutProbableBotsInServerMode(): void
    {
        $app = $this->boot();
        $store = $this->container->get(Store::class);
        // A crawler posing as a browser: 30 pages, one visitor (through the app, then spaced in the store).
        for ($i = 0; $i < 30; $i++) {
            $this->visit($app, $i % 2 ? '/about' : '/blog');
        }
        $this->flush();
        $pdo = $store->pdo();
        $pdo->exec('UPDATE hits SET ts = (SELECT MIN(ts) FROM hits) + id * 6');   // 6 s apart
        $this->visit($app, '/', [], '198.51.100.9');
        $this->flush();

        $html = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/analytics?period=today')->getBody();
        self::assertMatchesRegularExpression('#Page views</span><strong>1</strong>#', $html);
        self::assertStringContainsString('Probable bots left out: 30 page views (97 %)', $html);
        self::assertStringContainsString('href="/admin/analytics?period=today&amp;views=all">Include them</a>', $html);

        $html = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/analytics?period=today&views=all')->getBody();
        self::assertMatchesRegularExpression('#Page views</span><strong>31</strong>#', $html);
        self::assertStringContainsString('Every counted view, including 30 page views', $html);

        $dash = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/dashboard/box/analytics/traffic')->getBody();
        self::assertStringContainsString('Probable bots left out (30 views this week).', $dash);
    }
}
