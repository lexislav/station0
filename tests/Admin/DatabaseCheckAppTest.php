<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;
use Station0\Tests\Support\DamagesSqlite;

/** Settings → Databases and `console sqlite:check`: every file checked, none changed. */
final class DatabaseCheckAppTest extends TestCase
{
    use BootsApp;
    use DamagesSqlite;

    private function app(int $role = Role::ADMIN, string $locale = 'en'): App
    {
        return $this->boot([], $role, null, function (TestSite $site) use ($locale): void {
            $site->configure(['admin_locale' => $locale]);
            @mkdir($site->dir . '/writable/cache', 0775, true);
            foreach (['station0.sqlite', 'analytics.sqlite', 'cache/search.sqlite'] as $name) {
                self::plain($site->dir . '/writable/' . $name)->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, k TEXT); CREATE INDEX t_k ON t (k);
                    WITH RECURSIVE c (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM c WHERE i < 2000) INSERT INTO t SELECT i, \'key \' || i FROM c');
            }
        });
    }

    /** Settings itself opens the account database; a request writes nothing to it. */
    private function hashes(): array
    {
        $out = [];
        foreach (['station0.sqlite', 'analytics.sqlite', 'cache/search.sqlite'] as $name) {
            $out[$name] = hash_file('sha256', $this->site->dir . '/writable/' . $name);
        }
        return $out;
    }

    public function testNothingIsCheckedUntilAsked(): void
    {
        $html = (string) $this->get($this->app(), '/admin/settings')->getBody();
        self::assertStringContainsString('id="databases"', $html);
        self::assertStringContainsString('<code>analytics.sqlite</code>', $html);
        self::assertStringContainsString('<code>station0.sqlite</code>', $html);
        self::assertStringNotContainsString('data-db-state="ok"', $html);
        self::assertStringNotContainsString($this->site->dir, $html, 'no server path');
    }

    public function testSoundDatabases(): void
    {
        $res = $this->post($this->app(), '/admin/settings/check-databases', [], '/admin/settings');
        self::assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertGreaterThanOrEqual(3, substr_count($html, 'data-db-state="ok"'));
        self::assertStringContainsString('All databases are in order.', $html);
    }

    public function testDamageIsReportedAndNothingRepaired(): void
    {
        $app = $this->app();
        $this->get($app, '/admin/settings');   // creates the tables it needs
        $app = $this->reboot();
        gc_collect_cycles();
        self::damageIndexes($this->site->dir . '/writable/station0.sqlite', 'DELETE FROM t WHERE id < 5');
        self::damageTable($this->site->dir . '/writable/analytics.sqlite', 't');
        $before = $this->hashes();

        $html = (string) $this->post($app, '/admin/settings/check-databases', [], '/admin/settings')->getBody();

        self::assertStringContainsString('data-db-state="indexes"', $html);
        self::assertStringContainsString('data-db-state="damaged"', $html);
        self::assertStringContainsString('Station0 never repairs this file by itself', $html);
        self::assertStringContainsString('Damage was found.', $html);
        self::assertSame($before, $this->hashes());
        self::assertStringContainsString('A repair is tried automatically', $html);
        self::assertStringNotContainsString('It is repaired automatically', $html);

        // Tried and given up: no promise of an automatic repair next to that.
        $file = $this->site->dir . '/writable/analytics.sqlite';
        self::assertSame('kept', (new \Station0\Support\SqliteRepair($file, ['journal' => 'delete'], graceMs: 0))->run());
        $html = (string) $this->post($this->reboot(), '/admin/settings/check-databases', [], '/admin/settings')->getBody();
        self::assertStringContainsString('The automatic repair did not help.', $html);
        self::assertStringNotContainsString('A repair is tried automatically', $html);
    }

    public function testARepairThatWasPutOffOrGivenUp(): void
    {
        $app  = $this->app();
        $file = $this->site->dir . '/writable/analytics.sqlite';
        self::damageIndexes($file, 'DELETE FROM t WHERE id < 5');
        self::putOff($file, ['next' => time() + 300]);
        $html = (string) $this->get($app, '/admin/settings')->getBody();
        self::assertStringContainsString('data-db-repair="put-off"', $html);
        self::assertStringNotContainsString('{time}', $html);

        self::putOff($file, ['next' => time() + 3600, 'halted' => true, 'failed' => true]);
        $html = (string) $this->post($this->reboot(), '/admin/settings/check-databases', [], '/admin/settings')->getBody();
        self::assertStringContainsString('data-db-repair="failed"', $html);
        self::assertStringContainsString('Nothing is written to the file until', $html);
        self::assertStringNotContainsString('It is repaired automatically', $html);
        [$code, $out] = $this->console();
        self::assertSame(1, $code);
        self::assertStringContainsString('Další pokus o opravu: s prvním zápisem po', $out);
        self::assertStringContainsString('Ruční oprava s pauzou zápisů', $out);
    }

    public function testConsoleRepairsACopyOnly(): void
    {
        $this->app();
        $file = $this->site->dir . '/writable/analytics.sqlite';
        self::shareIndexPage($file, 't_k', 't');
        $before = hash_file('sha256', $file);
        [$code, $out] = $this->console('sqlite:repair', $file);
        self::assertSame(2, $code, $out);
        self::assertSame($before, hash_file('sha256', $file));

        mkdir($this->site->dir . '/download');
        $copy = $this->site->dir . '/download/analytics.sqlite';
        copy($file, $copy);
        [$code, $out] = $this->console('sqlite:repair', $copy);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('OPRAVENO', $out);
        self::assertMatchesRegularExpression('/^  t\s+2000 řádků$/m', $out);
        self::assertSame(['ok'], self::integrity($copy));
        self::assertSame(['analytics.sqlite', self::kept($copy, 'damaged')[0]], array_values(array_diff(scandir(dirname($copy)), ['.', '..'])));
        [$code, $out] = $this->console('sqlite:repair', $copy);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Bez poškození', $out);

        self::damageTable($copy, 't');
        [$code, $out] = $this->console('sqlite:repair', $copy);
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('.recover', $out);
        self::assertSame(2, $this->console('sqlite:repair')[0]);
        self::assertSame(2, $this->console('sqlite:repair', __FILE__)[0]);
    }

    public function testCzech(): void
    {
        $html = (string) $this->post($this->app(locale: 'cs'), '/admin/settings/check-databases', [], '/admin/settings')->getBody();
        self::assertStringContainsString('Všechny databáze jsou v pořádku.', $html);
        self::assertStringContainsString('Zkontrolovat databáze', $html);
    }

    public function testAdminsOnlyAndWithAToken(): void
    {
        $res = $this->post($this->app(Role::EDITOR), '/admin/settings/check-databases', [], '/admin');
        self::assertSame(403, $res->getStatusCode());
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/settings/check-databases');
        self::assertSame(400, $this->app()->handle($request)->getStatusCode());
    }

    public function testConsoleReportsAndExitsWithOne(): void
    {
        $this->app();
        [$code, $out] = $this->console();
        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('/station0\.sqlite\s+OK/', $out);
        self::assertMatchesRegularExpression('/search\.sqlite\s+OK/', $out);

        $accounts = $this->site->dir . '/writable/station0.sqlite';
        self::damageIndexes($accounts, 'DELETE FROM t WHERE id < 5');
        $before = hash_file('sha256', $accounts);
        [$code, $out] = $this->console();
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('POŠKOZENÉ INDEXY', $out);
        self::assertStringContainsString('REINDEX', $out);
        self::assertSame($before, hash_file('sha256', $accounts), 'only reported');

        self::damageTable($accounts, 't');
        [$code, $out] = $this->console();
        self::assertSame(1, $code);
        self::assertMatchesRegularExpression('/station0\.sqlite\s+POŠKOZENÁ/', $out);
        self::assertStringContainsString('ze zálohy', $out);
    }

    /** @return array{int, string} */
    private function console(string ...$args): array
    {
        $root = dirname(__DIR__, 2);
        exec('cd ' . escapeshellarg($root) . ' && SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' '
            . escapeshellarg(PHP_BINARY) . ' bin/console ' . implode(' ', array_map(escapeshellarg(...), $args ?: ['sqlite:check'])) . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    }
}
