<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use Delight\Auth\Role;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Support\AfterResponse;
use Station0\Support\SqliteRepair;
use Station0\Tests\Support\DamagesSqlite;

/** A damaged analytics.sqlite: repaired with every row, or kept and said so — never replaced. */
final class DamagedDatabaseAppTest extends TestCase
{
    use BootsAnalytics;
    use DamagesSqlite;

    private function site(int $hits): App
    {
        $app = $this->boot([], null, function ($site): void {
            $site->configure(['sqlite' => ['journal' => 'delete']]);
            $site->write('site/content/pages/page.txt', "Title: Home\nStatus: published\n---\nHi");
        });
        $this->visit($app, '/');
        self::assertSame(1, $this->flush());
        $store = $this->container->get(\Station0\Plugin\Analytics\Store::class);
        for ($i = 1; $i < $hits; $i++) {
            $store->record(['path' => '/p' . $i, 'fingerprint' => 'f' . $i % 50, 'pv' => 'pv' . $i, 'channel' => 'direct',
                'source' => '', 'device' => 'desktop', 'browser' => 'Firefox', 'os' => 'Linux']);
        }
        unset($store);
        $this->container = null;
        gc_collect_cycles();
        return $app = $this->reboot();
    }

    private function countRows(string $table): int
    {
        return (int) self::plain($this->dbFile())->query("SELECT COUNT(*) FROM {$table} NOT INDEXED")->fetchColumn();
    }

    /** The damage of the live site: surplus entries in hits_pv, hits_visitor and the key of visits. */
    private function damageLikeTheLiveSite(): void
    {
        self::damageIndexes($this->dbFile(), 'DELETE FROM hits WHERE id > 290; DELETE FROM visits WHERE rowid IN (SELECT rowid FROM visits LIMIT 3)', 'visits');
    }

    public function testDamagedIndexesAreRepairedAndTheVisitCounted(): void
    {
        $app = $this->site(300);
        $this->damageLikeTheLiveSite();
        [$hits, $visits] = [$this->countRows('hits'), $this->countRows('visits')];
        self::assertGreaterThan(40, $visits);

        for ($i = 0; $i < 12; $i++) {   // new ids meet the entries the old ones left
            $this->visit($app, '/', ip: '198.51.' . $i . '.1');
        }
        $this->flush();
        $this->container->get(\Station0\Plugin\Analytics\Store::class)->checkDaily(true);

        self::assertSame(['ok'], self::integrity($this->dbFile()));
        self::assertSame($hits + 12, $this->countRows('hits'), 'every row kept, every visit counted');
        self::assertSame($visits + 12, $this->countRows('visits'));
        self::assertTrue($this->log->hasWarningThatContains('analytics: analytics.sqlite had damaged indexes: rebuilt'));

        $copy = self::plain(dirname($this->dbFile()) . '/' . self::kept($this->dbFile(), 'before-repair')[0]);
        self::assertSame(0, (int) $copy->query('SELECT COUNT(*) FROM salt')->fetchColumn(), 'no salt in a kept copy');
        self::assertSame(1, $this->countRows('salt'), "today's visitors stay recognizable");
    }

    /** REINDEX can't free a page of an index that is used twice (site without a console: counting must go on). */
    public function testDamagedIndexPagesMoveEverythingToANewFile(): void
    {
        $app = $this->site(400);
        $this->visit($app, '/', ip: '198.51.7.1');
        $this->flush();
        $visits = $this->countRows('visits');
        $salt   = (string) self::plain($this->dbFile())->query('SELECT value FROM salt')->fetchColumn();
        $this->container = null;
        gc_collect_cycles();
        self::shareIndexPage($this->dbFile(), 'hits_visitor', 'hits');

        $app = $this->reboot();
        self::assertSame(SqliteRepair::MOVED, $this->container->get(\Station0\Plugin\Analytics\Store::class)->checkDaily(true));
        self::assertSame(['ok'], self::integrity($this->dbFile()));
        self::assertSame(401, $this->countRows('hits'));

        $this->visit($app, '/', ip: '198.51.7.1');
        self::assertSame(1, $this->flush());
        self::assertSame(402, $this->countRows('hits'));
        self::assertSame($visits, $this->countRows('visits'), 'the same visitor, the same visit: today\'s salt came along');

        $kept = dirname($this->dbFile()) . '/' . self::kept($this->dbFile(), 'damaged')[0];
        self::assertStringContainsString($salt, (string) file_get_contents($this->dbFile()));
        self::assertStringNotContainsString($salt, (string) file_get_contents($kept), 'no salt in the kept file');
        $html = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/analytics')->getBody();
        self::assertStringNotContainsString('id="an-damaged"', $html);
    }

    public function testDamagedPagesKeepTheFileAndStopTheWrites(): void
    {
        $app = $this->site(400);
        self::damageTable($this->dbFile(), 'hits');
        self::assertSame(SqliteRepair::KEPT, $this->container->get(\Station0\Plugin\Analytics\Store::class)->checkDaily(true));
        $kept = hash_file('sha256', $this->dbFile());
        $lines = count($this->log->getRecords());

        for ($i = 0; $i < 3; $i++) {
            $this->visit($app, '/');
            self::assertSame(0, $this->flush());
        }
        self::assertSame($kept, hash_file('sha256', $this->dbFile()), 'not written to, not replaced');
        self::assertCount($lines, $this->log->getRecords(), 'said once, not per visit');
        self::assertTrue($this->log->hasErrorThatContains('is damaged beyond a rebuild of its indexes'));

        $res = $this->visit($this->reboot(Role::EDITOR), '/admin/analytics');
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('id="an-damaged"', (string) $res->getBody());
        self::assertStringContainsString('.recover | sqlite3 new.sqlite', (string) $res->getBody());

        // The admin renames it: counting starts again.
        rename($this->dbFile(), $this->dbFile() . '.old');
        $app = $this->reboot();
        $this->visit($app, '/');
        self::assertSame(1, $this->flush());
        self::assertSame(1, $this->countRows('hits'));
    }

    /** Every attempt failed: said on the Traffic page, no writes until the next one, which a visit starts. */
    public function testGivenUpUntilTheNextAttempt(): void
    {
        $this->site(300);
        $this->damageLikeTheLiveSite();
        $hits = $this->countRows('hits');
        self::putOff($this->dbFile(), ['next' => time() + 3600, 'halted' => true, 'failed' => true]);
        $app = $this->reboot();
        $this->visit($app, '/');
        self::assertSame(0, $this->flush());
        self::assertSame([], $this->log->getRecords());
        $html = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/analytics')->getBody();
        self::assertStringContainsString('id="an-damaged"', $html);
        self::assertStringContainsString('New page views are not counted', $html);
        self::assertStringContainsString('tried again by itself with the first page view after', $html);
        self::assertStringNotContainsString('{time}', $html);

        self::putOff($this->dbFile(), ['next' => time() + 60, 'failed' => true]);
        $html = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/analytics')->getBody();
        self::assertStringContainsString('Page views are still counted', $html);

        self::putOff($this->dbFile(), ['next' => time() - 1, 'halted' => true, 'failed' => true]);
        $app = $this->reboot();
        $this->visit($app, '/');
        self::assertSame(1, $this->flush(), 'repaired, and the visit counted');
        self::assertSame(['ok'], self::integrity($this->dbFile()));
        self::assertSame($hits + 1, $this->countRows('hits'));
        $html = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/analytics')->getBody();
        self::assertStringNotContainsString('id="an-damaged"', $html);
    }

    /** The report itself meets the damage: a page that says so, the repair after it. */
    public function testTheTrafficPageAnswersAndTheRepairFollows(): void
    {
        $this->site(400);
        self::damageTable($this->dbFile(), 'hits');
        $before = hash_file('sha256', $this->dbFile());
        $app  = $this->reboot(Role::EDITOR);
        $jobs = new AfterResponse(manual: true);
        $this->container->set(AfterResponse::class, $jobs);

        $res = $this->visit($app, '/admin/analytics');
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('id="an-repairing"', (string) $res->getBody());
        self::assertSame($before, hash_file('sha256', $this->dbFile()), 'not while the admin waits');
        unset($res);

        $jobs->run();
        self::assertTrue($this->log->hasErrorThatContains('nothing is written to it any more'));
        $html = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/analytics')->getBody();
        self::assertStringContainsString('id="an-damaged"', $html);
        self::assertStringNotContainsString('id="an-repairing"', $html);
    }

    public function testMaintenanceFindsSilentDamage(): void
    {
        $this->site(300);
        $file = $this->dbFile();
        \Station0\Support\Fs::removeTree(dirname($file) . '/' . SqliteRepair::HOME);
        $this->damageLikeTheLiveSite();
        $store = $this->container->get(\Station0\Plugin\Analytics\Store::class);
        self::assertNull($store->checkDaily(), 'only after the day\'s maintenance');
        $store->maintain();
        self::assertSame(SqliteRepair::REPAIRED, $store->checkDaily());
        self::assertSame(['ok'], self::integrity($file));
    }
}
