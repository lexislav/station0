<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

use PDO;
use Psr\Log\LoggerInterface;
use Station0\Support\Sqlite;
use Station0\Support\SqliteRepair;

/**
 * `writable/analytics.sqlite` — its own file, outside `cache/`, so
 * `cache:clear` keeps it and a slow write never locks the main database.
 *
 * - `hits`: one row per counted page view, kept `rawDays`. No IP, no user
 *   agent, no full referrer: `visitor` is the first 16 hex of
 *   sha256(daily salt | truncated IP | UA | host), meaningful within its
 *   day only; `vstart` = start of the visit (30 min rule); `source`,
 *   `channel`, `utm_*` belong to the visit (copied from its entry hit).
 * - `visits`: page views and last hit per (visitor, vstart) — bounces and
 *   exit pages without a scan; pruned with the hits.
 * - `daily` / `daily_dim`: rollups of finished days (totals; per dimension
 *   value), kept `retentionMonths`. `daily_h` / `daily_dim_h`: the same
 *   over views a browser confirmed (`human = 1`, beacon) — the Traffic
 *   report's "confirmed views"; a day in `daily` without a `daily_h` row
 *   was rolled up before 0.37 (no split known). `daily_b` / `daily_dim_b`
 *   (0.38): the same without probable bots (`bot = 0`, Bots) — the
 *   default of the reports in `server` / `beacon` mode.
 * - `beacon_limit` (0.39): per network hash (today's salt) the beacon
 *   requests of the current minute and the page views added today; one
 *   day kept.
 * - `proxy_check`: per day, counted hits and how many came through a proxy
 *   nobody told us about (a forwarding header while the address is the
 *   connecting one) — the admin's "behind a proxy" notice; kept `rawDays`.
 * - `salt`: today's random salt only. The rollup of a day deletes every
 *   older salt, so a past day's hashes can't be recomputed from an IP.
 *
 * Maintenance (rollup, salt rotation, pruning) runs on the first hit of a
 * day and from `console analytics:rollup`. Writes use a short busy timeout:
 * a hit is dropped rather than waited for.
 *
 * A damaged file is repaired (guard(), Support\SqliteRepair), never replaced
 * by an empty or partial one: when a rebuild of the indexes in place does not
 * help, a new file takes over only with provably every row; else it is kept
 * and, while its pages are damaged, no longer written to.
 */
final class Store
{
    public const FORMAT = 7;

    /** Beacon requests per network (/24, /48) and minute; more are dropped (beaconAllowed()). */
    public const BEACON_PER_MINUTE = 120;
    /** Page views a network may add through the beacon per day (`collect: beacon`). */
    public const BEACON_VIEWS_PER_DAY = 5000;
    public const VISIT_GAP = 1800;

    /** Rollup dimensions ⇒ the `hits` column (or expression) they group by. */
    public const DIMS = [
        'page'         => 'path',
        'entry'        => 'path',
        'exit'         => 'path',
        'source'       => 'source',
        'channel'      => 'channel',
        'utm_source'   => 'utm_source',
        'utm_medium'   => 'utm_medium',
        'utm_campaign' => 'utm_campaign',
        'device'       => 'device',
        'browser'      => 'browser',
        'os'           => 'os',
        'country'      => 'country',
        'lang'         => 'lang',
    ];

    /** Rows kept per day and dimension in the rollup (the long tail is cut). */
    public const ROLLUP_LIMIT = 500;
    /**
     * Pages beyond ROLLUP_LIMIT that a day still keeps: the first ones of each
     * folder, so the most read of a small section stay right on a site where
     * bigger ones fill the list (0.65). At most PAGES_EXTRA in all.
     */
    public const PAGES_PER_FOLDER = 50;
    public const PAGES_EXTRA      = 500;

    private ?PDO $pdo = null;
    /** Sqlite::identity() of the file before it was opened. */
    private ?int $seen = null;
    private ?SqliteRepair $repair = null;
    /** maintain() ran in this instance: time for the daily look at the file. */
    private bool $maintained = false;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    public function __construct(
        private readonly string $file,
        private readonly int $rawDays = 30,
        private readonly int $retentionMonths = 25,
        ?\Closure $clock = null,
        private readonly int $busyMs = 250,
        /** Sqlite::options() of the site config (journal mode, lock wait). */
        private readonly array $sqlite = [],
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    public function today(): string
    {
        return date('Y-m-d', $this->now());
    }

    public function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $this->seen = Sqlite::identity($this->file);
        $pdo = Sqlite::open($this->file, $this->sqlite, $this->busyMs);
        if (self::version($pdo) < self::FORMAT) {
            SqliteRepair::assertWritable($this->file);
            $this->pdo = $pdo;   // rollup() in upgrade() works on this connection
            try {
                // Schema, upgrade and version stand or fall together: a step
                // that fails leaves the old version, and the next open retries.
                Sqlite::transaction($pdo, function (PDO $pdo): void {
                    $version = self::version($pdo);   // another request may have done it meanwhile
                    if ($version >= self::FORMAT) {
                        return;
                    }
                    $pdo->exec(self::SCHEMA);
                    if ($version >= 1) {
                        $this->upgrade($pdo, $version);
                    }
                    $pdo->exec('PRAGMA user_version = ' . self::FORMAT);
                });
            } catch (\Throwable $e) {
                $this->pdo = null;
                throw $e;
            }
        }
        return $this->pdo = $pdo;
    }

    /** The database for a write; throws while the file is being repaired or is too damaged to write to. */
    private function writable(): PDO
    {
        SqliteRepair::assertWritable($this->file);
        return $this->pdo();
    }

    /**
     * Run $work (which uses this store); a damaged file it meets is repaired
     * and $work runs once more. After the response or in the console only: a
     * large file takes a while.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function guard(\Closure $work): mixed
    {
        return $this->repairer()->guard($work, $this->release(...));
    }

    /** Repair the file now (an admin's request met the damage; run after its response). */
    public function repair(string $why = ''): string
    {
        return $this->repairer()->run(...[...$this->release(), $why]);
    }

    /**
     * Once a day, after maintain(): look for damage that no error has shown
     * yet, and repair it. $force = now and without a size limit (console).
     */
    public function checkDaily(bool $force = false): ?string
    {
        if (!$force && !$this->maintained) {
            return null;
        }
        $this->maintained = false;
        return $this->repairer()->check($force) ? $this->repair() : null;
    }

    /** SqliteRepair::status() of the file, for the admin. */
    public function health(): array
    {
        return SqliteRepair::status($this->file);
    }

    private function repairer(): SqliteRepair
    {
        return $this->repair ??= new SqliteRepair($this->file, $this->sqlite, $this->logger, 'analytics',
            // The salts of a kept copy would let a past day's visitors be recomputed.
            scrub: static function (PDO $db): void {
                $db->exec('DELETE FROM salt');
                $db->exec('DELETE FROM beacon_limit');
            },
            secrets: static fn (PDO $db): array => $db->query('SELECT value FROM main.salt')->fetchAll(PDO::FETCH_COLUMN),
            copyDays: min(30, $this->rawDays));
    }

    /** Close the connection. */
    private function release(): array
    {
        $handle = SqliteRepair::handle($this->pdo, $this->seen);
        $this->pdo = null;
        return $handle;
    }

    private static function version(PDO $pdo): int
    {
        return (int) $pdo->query('PRAGMA user_version')->fetchColumn();
    }

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS hits (
            id INTEGER PRIMARY KEY, ts INTEGER NOT NULL, day TEXT NOT NULL,
            path TEXT NOT NULL, lang TEXT NOT NULL DEFAULT '',
            visitor TEXT NOT NULL, vstart INTEGER NOT NULL, entry INTEGER NOT NULL DEFAULT 0,
            ref TEXT NOT NULL DEFAULT '', source TEXT NOT NULL DEFAULT '', channel TEXT NOT NULL DEFAULT 'direct',
            utm_source TEXT NOT NULL DEFAULT '', utm_medium TEXT NOT NULL DEFAULT '', utm_campaign TEXT NOT NULL DEFAULT '',
            device TEXT NOT NULL DEFAULT '', browser TEXT NOT NULL DEFAULT '', os TEXT NOT NULL DEFAULT '',
            country TEXT NOT NULL DEFAULT '', pv TEXT NOT NULL DEFAULT '',
            human INTEGER NOT NULL DEFAULT 0, engaged INTEGER NOT NULL DEFAULT 0, via TEXT NOT NULL DEFAULT 's',
            bot INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS hits_day ON hits (day);
        CREATE INDEX IF NOT EXISTS hits_visitor ON hits (visitor, day);
        CREATE INDEX IF NOT EXISTS hits_pv ON hits (pv);
        CREATE INDEX IF NOT EXISTS hits_ts ON hits (ts);
        CREATE TABLE IF NOT EXISTS daily (
            day TEXT PRIMARY KEY, visitors INTEGER NOT NULL, visits INTEGER NOT NULL,
            pageviews INTEGER NOT NULL, bounces INTEGER NOT NULL,
            engaged INTEGER NOT NULL DEFAULT 0, engaged_n INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS daily_dim (
            day TEXT NOT NULL, dim TEXT NOT NULL, value TEXT NOT NULL,
            visitors INTEGER NOT NULL, visits INTEGER NOT NULL, pageviews INTEGER NOT NULL, bounces INTEGER NOT NULL,
            PRIMARY KEY (day, dim, value));
        CREATE INDEX IF NOT EXISTS daily_dim_value ON daily_dim (dim, value, day);
        CREATE TABLE IF NOT EXISTS visits (
            visitor TEXT NOT NULL, vstart INTEGER NOT NULL, day TEXT NOT NULL,
            n INTEGER NOT NULL DEFAULT 1, last INTEGER NOT NULL,
            PRIMARY KEY (visitor, vstart));
        CREATE INDEX IF NOT EXISTS visits_day ON visits (day);
        CREATE TABLE IF NOT EXISTS salt (day TEXT PRIMARY KEY, value TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS daily_h (
            day TEXT PRIMARY KEY, visitors INTEGER NOT NULL, visits INTEGER NOT NULL,
            pageviews INTEGER NOT NULL, bounces INTEGER NOT NULL,
            engaged INTEGER NOT NULL DEFAULT 0, engaged_n INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS daily_dim_h (
            day TEXT NOT NULL, dim TEXT NOT NULL, value TEXT NOT NULL,
            visitors INTEGER NOT NULL, visits INTEGER NOT NULL, pageviews INTEGER NOT NULL, bounces INTEGER NOT NULL,
            PRIMARY KEY (day, dim, value));
        CREATE INDEX IF NOT EXISTS daily_dim_h_value ON daily_dim_h (dim, value, day);
        CREATE TABLE IF NOT EXISTS daily_b (
            day TEXT PRIMARY KEY, visitors INTEGER NOT NULL, visits INTEGER NOT NULL,
            pageviews INTEGER NOT NULL, bounces INTEGER NOT NULL,
            engaged INTEGER NOT NULL DEFAULT 0, engaged_n INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS daily_dim_b (
            day TEXT NOT NULL, dim TEXT NOT NULL, value TEXT NOT NULL,
            visitors INTEGER NOT NULL, visits INTEGER NOT NULL, pageviews INTEGER NOT NULL, bounces INTEGER NOT NULL,
            PRIMARY KEY (day, dim, value));
        CREATE INDEX IF NOT EXISTS daily_dim_b_value ON daily_dim_b (dim, value, day);
        CREATE TABLE IF NOT EXISTS beacon_limit (
            k TEXT PRIMARY KEY, win INTEGER NOT NULL, n INTEGER NOT NULL,
            day TEXT NOT NULL, views INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS marks (
            k TEXT PRIMARY KEY, v TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS proxy_check (
            day TEXT PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 0, forwarded INTEGER NOT NULL DEFAULT 0,
            private INTEGER NOT NULL DEFAULT 0, header TEXT NOT NULL DEFAULT '');
        SQL;

    /**
     * An older database: the `bot` column (0.38), then the split rollups
     * (confirmed 0.37, without bots 0.38) for the days whose raw hits are
     * still there. From 3 (0.38.1): `proxy_check` is emptied — it counted a
     * forwarding header that only repeated `REMOTE_ADDR` as a proxy, so the
     * notice starts over (Collector::proxySignal()). 7: before it the version
     * was set ahead of the upgrade, so a failed one could leave a current
     * version without the `bot` column — such a file is upgraded again.
     * Runs in pdo()'s transaction.
     */
    private function upgrade(PDO $pdo, int $from): void
    {
        $columns = $pdo->query('PRAGMA table_info(hits)')->fetchAll(PDO::FETCH_COLUMN, 1);
        $noBots  = !in_array('bot', $columns, true);
        if ($from >= 4 && !$noBots) {
            return;   // 4 → 5: only the new beacon_limit table; 5 → 6: only `marks`
        }
        if ($from < 4) {
            $pdo->exec('DELETE FROM proxy_check');
        }
        if ($from >= 3 && !$noBots) {
            return;
        }
        if ($noBots) {
            $pdo->exec('ALTER TABLE hits ADD COLUMN bot INTEGER NOT NULL DEFAULT 0');
        }
        $days = $pdo->query('SELECT day FROM daily WHERE day IN (SELECT DISTINCT day FROM hits) ORDER BY day');
        foreach ($days->fetchAll(PDO::FETCH_COLUMN) as $day) {
            $this->rollup((string) $day);
        }
    }

    // ── Writing ──────────────────────────────────────────────────────────

    /**
     * Store one page view. $hit carries the classes (path, lang, ref,
     * source, channel, utm_*, device, browser, os, country, pv, via,
     * human) and `fingerprint` = truncated IP | UA | host, which is hashed
     * with today's salt here and then forgotten.
     */
    public function record(array $hit): void
    {
        $pdo = $this->writable();
        $now = $this->now();
        $day = date('Y-m-d', $now);
        $salt = $this->salt($day);
        $visitor = substr(hash('sha256', $salt . '|' . (string) ($hit['fingerprint'] ?? '')), 0, 16);

        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $last = $pdo->prepare('SELECT ts, vstart, source, channel, utm_source, utm_medium, utm_campaign
                FROM hits WHERE visitor = ? AND day = ? ORDER BY id DESC LIMIT 1');
            $last->execute([$visitor, $day]);
            $prev = $last->fetch(PDO::FETCH_ASSOC) ?: null;
            $continues = $prev !== null && $now - (int) $prev['ts'] < self::VISIT_GAP
                // A visit that arrives with a new campaign starts a new visit.
                && (($hit['utm_source'] ?? '') === '' || ($hit['utm_source'] ?? '') === $prev['utm_source']);
            $row = [
                'ts' => $now, 'day' => $day,
                'path' => mb_strcut((string) $hit['path'], 0, 500), 'lang' => (string) ($hit['lang'] ?? ''),
                'visitor' => $visitor,
                'vstart' => $continues ? (int) $prev['vstart'] : $now,
                'entry' => $continues ? 0 : 1,
                'ref' => (string) ($hit['ref'] ?? ''),
                'source' => $continues ? $prev['source'] : (string) ($hit['source'] ?? ''),
                'channel' => $continues ? $prev['channel'] : (string) ($hit['channel'] ?? 'direct'),
                'utm_source' => $continues ? $prev['utm_source'] : (string) ($hit['utm_source'] ?? ''),
                'utm_medium' => $continues ? $prev['utm_medium'] : (string) ($hit['utm_medium'] ?? ''),
                'utm_campaign' => $continues ? $prev['utm_campaign'] : (string) ($hit['utm_campaign'] ?? ''),
                'device' => (string) ($hit['device'] ?? ''), 'browser' => (string) ($hit['browser'] ?? ''),
                'os' => (string) ($hit['os'] ?? ''), 'country' => (string) ($hit['country'] ?? ''),
                'pv' => (string) ($hit['pv'] ?? ''), 'human' => (int) ($hit['human'] ?? 0),
                'via' => (string) ($hit['via'] ?? 's'),
            ];
            $cols = array_keys($row);
            $pdo->prepare('INSERT INTO hits (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')')
                ->execute($row);
            // The visit: page views so far and its last hit (bounce, exit page).
            $pdo->prepare('INSERT INTO visits (visitor, vstart, day, n, last) VALUES (?, ?, ?, 1, ?)
                ON CONFLICT(visitor, vstart) DO UPDATE SET n = n + 1, last = excluded.last')
                ->execute([$visitor, $row['vstart'], $day, (int) $pdo->lastInsertId()]);
            if (array_key_exists('proxy', $hit)) {
                // Per day: hits through a proxy nobody configured (Collector::proxySignal()).
                $signal = (string) $hit['proxy'];
                $pdo->prepare('INSERT INTO proxy_check (day, hits, forwarded, private, header) VALUES (?, 1, ?, ?, ?)
                    ON CONFLICT(day) DO UPDATE SET hits = hits + 1, forwarded = forwarded + excluded.forwarded,
                    private = private + excluded.private,
                    header = CASE WHEN excluded.header <> \'\' THEN excluded.header ELSE header END')
                    ->execute([$day, $signal !== '' ? 1 : 0, str_starts_with($signal, '!') ? 1 : 0, ltrim($signal, '!')]);
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            Sqlite::rollBack($pdo);
            throw $e;
        }
    }

    /** Beacon: the page view `pv` of today was shown by a browser that runs scripts. */
    public function confirm(string $pv): bool
    {
        $st = $this->writable()->prepare('UPDATE hits SET human = 1 WHERE pv = ? AND day = ?');
        $st->execute([$pv, $this->today()]);
        return $st->rowCount() > 0;
    }

    public function hasPv(string $pv): bool
    {
        $st = $this->pdo()->prepare('SELECT 1 FROM hits WHERE pv = ? AND day = ? LIMIT 1');
        $st->execute([$pv, $this->today()]);
        return $st->fetchColumn() !== false;
    }

    /** Beacon: visible time (ms) of the page view `pv`, added up. */
    public function engage(string $pv, int $ms): void
    {
        $ms = max(0, min($ms, self::VISIT_GAP * 1000));
        $this->writable()->prepare('UPDATE hits SET engaged = MIN(engaged + ?, ?) WHERE pv = ? AND day = ?')
            ->execute([$ms, 4 * 3600 * 1000, $pv, $this->today()]);
    }

    /**
     * Count one beacon request of a network (`Detect::truncateIp()`; stored
     * only as a hash with today's salt). Returns 0 = go on, 1 = over the
     * limit, 2 = over it for the first time in this window (log it once).
     * `$view`: the request would add a page view (beacon mode) — those are
     * also capped per day.
     */
    public function beaconAllowed(string $network, bool $view = false): int
    {
        $pdo = $this->writable();
        $day = $this->today();
        $key = substr(hash('sha256', $this->salt($day) . '|beacon|' . $network), 0, 16);
        $win = intdiv($this->now(), 60);
        $pdo->prepare('INSERT INTO beacon_limit (k, win, n, day, views) VALUES (?, ?, 1, ?, ?)
            ON CONFLICT (k) DO UPDATE SET
                n = CASE WHEN win = excluded.win THEN n + 1 ELSE 1 END,
                win = excluded.win,
                views = CASE WHEN day = excluded.day THEN views + excluded.views ELSE excluded.views END,
                day = excluded.day')
            ->execute([$key, $win, $day, $view ? 1 : 0]);
        $st = $pdo->prepare('SELECT n, views FROM beacon_limit WHERE k = ?');
        $st->execute([$key]);
        [$n, $views] = array_map('intval', $st->fetch(PDO::FETCH_NUM) ?: [0, 0]);
        if ($n > self::BEACON_PER_MINUTE) {
            return $n === self::BEACON_PER_MINUTE + 1 ? 2 : 1;
        }
        if ($view && $views > self::BEACON_VIEWS_PER_DAY) {
            return $views === self::BEACON_VIEWS_PER_DAY + 1 ? 2 : 1;
        }
        return 0;
    }

    /** Today's salt; on the first call of a day, maintenance runs first. */
    private function salt(string $day): string
    {
        $pdo = $this->pdo();
        $st = $pdo->prepare('SELECT value FROM salt WHERE day = ?');
        $st->execute([$day]);
        $salt = $st->fetchColumn();
        if (is_string($salt)) {
            return $salt;
        }
        $this->maintain();
        $pdo->prepare('INSERT OR IGNORE INTO salt (day, value) VALUES (?, ?)')->execute([$day, bin2hex(random_bytes(32))]);
        $st->execute([$day]);
        return (string) $st->fetchColumn();
    }

    // ── Maintenance ──────────────────────────────────────────────────────

    /**
     * Delete the salts (and beacon counters keyed by them) of past days now —
     * cheap, without the rollup. maintain() does it too, but only on a day's
     * first counted hit; on a quiet site yesterday's salt would otherwise stay
     * next to yesterday's hits. Run when the Traffic report is built.
     */
    public function forgetPastSalts(): void
    {
        $pdo   = $this->writable();
        $today = $this->today();
        $pdo->prepare('DELETE FROM salt WHERE day < ?')->execute([$today]);
        $pdo->prepare('DELETE FROM beacon_limit WHERE day < ?')->execute([$today]);
    }

    /**
     * Roll up every finished day that has raw hits and no rollup, delete
     * salts of past days, prune raw hits older than rawDays and rollups
     * older than retentionMonths.
     *
     * @return array{rolled: list<string>, pruned: int}
     */
    public function maintain(): array
    {
        $pdo   = $this->writable();
        $today = $this->today();
        $rolled = [];
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $days = $pdo->prepare('SELECT DISTINCT day FROM hits WHERE day < ? AND day NOT IN (SELECT day FROM daily) ORDER BY day');
            $days->execute([$today]);
            foreach ($days->fetchAll(PDO::FETCH_COLUMN) as $day) {
                $this->rollup((string) $day);
                $rolled[] = (string) $day;
            }
            $pdo->prepare('DELETE FROM salt WHERE day < ?')->execute([$today]);
            $pdo->prepare('DELETE FROM beacon_limit WHERE day < ?')->execute([$today]);
            $rawCut = date('Y-m-d', strtotime($today . ' -' . $this->rawDays . ' days'));
            $del = $pdo->prepare('DELETE FROM hits WHERE day < ?');
            $del->execute([$rawCut]);
            $pdo->prepare('DELETE FROM visits WHERE day < ?')->execute([$rawCut]);
            $pdo->prepare('DELETE FROM proxy_check WHERE day < ?')->execute([$rawCut]);
            $pruned = $del->rowCount();
            $keepCut = $this->oldestKeptDay();
            $pdo->prepare('DELETE FROM daily WHERE day < ?')->execute([$keepCut]);
            $pdo->prepare('DELETE FROM daily_dim WHERE day < ?')->execute([$keepCut]);
            $pdo->prepare('DELETE FROM daily_h WHERE day < ?')->execute([$keepCut]);
            $pdo->prepare('DELETE FROM daily_dim_h WHERE day < ?')->execute([$keepCut]);
            $pdo->prepare('DELETE FROM daily_b WHERE day < ?')->execute([$keepCut]);
            $pdo->prepare('DELETE FROM daily_dim_b WHERE day < ?')->execute([$keepCut]);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            Sqlite::rollBack($pdo);
            throw $e;
        }
        $this->maintained = true;
        return ['rolled' => $rolled, 'pruned' => $pruned];
    }

    /**
     * (Re)build the rollup of one day from its raw hits: every view
     * (`daily`, `daily_dim`) and the views a browser confirmed (`daily_h`,
     * `daily_dim_h`; a zero row when there are none, so the day counts as split).
     */
    public function rollup(string $day): void
    {
        $this->markBots($day);
        $this->rollupInto($day, ['day = ?'], '');
        $this->rollupInto($day, ['day = ?', 'human = 1'], '_h');
        $this->rollupInto($day, ['day = ?', 'bot = 0'], '_b');
    }

    /**
     * Flag the hits of a day's probable-bot visits (Bots::isSuspect()),
     * clearing earlier flags of that day. Returns the visits flagged.
     * Writes only the visits whose flag changes, in one transaction (or the
     * caller's): on slow / shared storage every separate write costs a sync.
     */
    public function markBots(string $day): int
    {
        $pdo = $this->pdo();
        $st = $pdo->prepare('SELECT h.visitor, h.vstart, h.ts FROM hits h
            JOIN visits v ON v.visitor = h.visitor AND v.vstart = h.vstart
            WHERE h.day = ? AND v.n >= ? ORDER BY h.visitor, h.vstart, h.ts');
        $st->execute([$day, Bots::REGULAR_MIN]);
        $visits = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$visitor, $vstart, $ts]) {
            $visits[$visitor . '|' . $vstart][] = (int) $ts;
        }
        $suspect = array_fill_keys(array_keys(array_filter($visits, Bots::isSuspect(...))), true);

        $flagged = $pdo->prepare('SELECT DISTINCT visitor, vstart FROM hits WHERE day = ? AND bot = 1');
        $flagged->execute([$day]);
        $was = [];
        foreach ($flagged->fetchAll(PDO::FETCH_NUM) as [$visitor, $vstart]) {
            $was[$visitor . '|' . $vstart] = true;
        }
        $set   = array_keys(array_diff_key($suspect, $was));
        $clear = array_keys(array_diff_key($was, $suspect));
        if ($set !== [] || $clear !== []) {
            $write = function (PDO $pdo) use ($day, $set, $clear): void {
                $mark = $pdo->prepare('UPDATE hits SET bot = ? WHERE day = ? AND visitor = ? AND vstart = ?');
                foreach ([1 => $set, 0 => $clear] as $flag => $keys) {
                    foreach ($keys as $key) {
                        [$visitor, $vstart] = explode('|', (string) $key, 2);
                        $mark->execute([$flag, $day, $visitor, (int) $vstart]);
                    }
                }
            };
            $pdo->inTransaction() ? $write($pdo) : Sqlite::transaction($pdo, $write);
        }
        return count($suspect);
    }

    /** Seconds between two markBotsToday() runs that do work. */
    public const MARK_EVERY = 60;

    /**
     * markBots() for today (reports over unrolled hits), skipped while the
     * last run is younger than MARK_EVERY seconds or no view came in since.
     * The marker lives in the database (`marks`), so it holds across
     * requests — switching report views does not recount every time.
     * Returns whether it ran.
     */
    public function markBotsToday(): bool
    {
        $pdo   = $this->pdo();
        $now   = $this->now();
        $today = $this->today();
        $st = $pdo->prepare('SELECT MAX(id) FROM hits WHERE day = ?');
        $st->execute([$today]);
        $last = (int) $st->fetchColumn();

        $key = 'bots:' . $today;
        $get = $pdo->prepare('SELECT v FROM marks WHERE k = ?');
        $get->execute([$key]);
        [$at, $upTo] = array_map('intval', array_pad(explode('|', (string) $get->fetchColumn()), 2, '0'));
        if ($last === $upTo || ($at > 0 && $now - $at < self::MARK_EVERY) || SqliteRepair::onHold($this->file) !== null) {
            return false;
        }
        try {
            $this->markBots($today);
            $pdo->prepare('INSERT OR REPLACE INTO marks (k, v) VALUES (?, ?)')->execute([$key, $now . '|' . $last]);
            $pdo->prepare("DELETE FROM marks WHERE k LIKE 'bots:%' AND k < ?")->execute([$key]);
        } catch (\PDOException) {
            // Busy (a page view being written): the report shows the last flags.
            return false;
        }
        return true;
    }

    private function rollupInto(string $day, array $where, string $suffix): void
    {
        $pdo = $this->pdo();
        $agg = new Aggregate($pdo);
        $totals = $agg->totals($where, [$day], $day, $day);
        $pdo->prepare("DELETE FROM daily{$suffix} WHERE day = ?")->execute([$day]);
        $pdo->prepare("DELETE FROM daily_dim{$suffix} WHERE day = ?")->execute([$day]);
        $pdo->prepare("INSERT INTO daily{$suffix} (day, visitors, visits, pageviews, bounces, engaged, engaged_n) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$day, $totals['visitors'], $totals['visits'], $totals['pageviews'], $totals['bounces'], $totals['engaged'], $totals['engaged_n']]);
        if ($totals['pageviews'] === 0) {
            return;
        }
        $ins = $pdo->prepare("INSERT INTO daily_dim{$suffix} (day, dim, value, visitors, visits, pageviews, bounces) VALUES (?, ?, ?, ?, ?, ?, ?)");
        foreach (array_keys(self::DIMS) as $dim) {
            $rows = $agg->dimension($dim, $where, [$day], $day, $day, $dim === 'page' ? PHP_INT_MAX : self::ROLLUP_LIMIT);
            foreach ($dim === 'page' ? self::keptPages($rows) : $rows as $row) {
                $ins->execute([$day, $dim, $row['value'], $row['visitors'], $row['visits'], $row['pageviews'], $row['bounces']]);
            }
        }
    }

    /**
     * The page rows a day keeps, of all of them in order.
     *
     * @param list<array{value: string}> $rows
     * @return list<array{value: string}>
     */
    public static function keptPages(array $rows): array
    {
        $rank = $extra = [];
        foreach ($rows as $i => $row) {
            $folder = substr($row['value'], 0, (int) strrpos($row['value'], '/'));
            $rank[$folder] = ($rank[$folder] ?? 0) + 1;
            if ($i >= self::ROLLUP_LIMIT && $rank[$folder] <= self::PAGES_PER_FOLDER) {
                $extra[$i] = $rank[$folder];
            }
        }
        // Too many folders: every folder's first before any folder's second.
        asort($extra);
        $kept = array_slice($rows, 0, self::ROLLUP_LIMIT);
        foreach (array_keys(array_slice($extra, 0, self::PAGES_EXTRA, true)) as $i) {
            $kept[] = $rows[$i];
        }
        return $kept;
    }

    /**
     * Counted hits of the last $days days and how many of them came through
     * an unconfigured proxy (Collector::proxySignal()).
     *
     * @return array{hits: int, forwarded: int, private: int, header: string}
     */
    public function proxyCheck(int $days = 7): array
    {
        $from = date('Y-m-d', strtotime($this->today() . ' -' . max(0, $days - 1) . ' days'));
        $st = $this->pdo()->prepare('SELECT COALESCE(SUM(hits), 0), COALESCE(SUM(forwarded), 0), COALESCE(SUM(private), 0),
            (SELECT header FROM proxy_check WHERE day >= ? AND header <> \'\' ORDER BY day DESC LIMIT 1)
            FROM proxy_check WHERE day >= ?');
        $st->execute([$from, $from]);
        [$hits, $fwd, $private, $header] = $st->fetch(PDO::FETCH_NUM) ?: [0, 0, 0, ''];
        return ['hits' => (int) $hits, 'forwarded' => (int) $fwd, 'private' => (int) $private, 'header' => (string) $header];
    }

    /** Delete data: everything, or days before $before (Y-m-d). Returns rows removed. */
    public function purge(?string $before = null): int
    {
        $pdo = $this->writable();
        $n = 0;
        foreach (['hits', 'visits', 'daily', 'daily_dim', 'daily_h', 'daily_dim_h', 'daily_b', 'daily_dim_b', 'proxy_check', 'beacon_limit', 'salt'] as $table) {
            if ($before === null) {
                $n += (int) $pdo->exec('DELETE FROM ' . $table);
            } else {
                $st = $pdo->prepare('DELETE FROM ' . $table . ' WHERE day < ?');
                $st->execute([$before]);
                $n += $st->rowCount();
            }
        }
        if ($before === null) {
            $pdo->exec('DELETE FROM marks');   // bookkeeping about the deleted hits, not counted
        }
        return $n;
    }

    /** Earliest day with raw hits ('' when none). */
    public function firstRawDay(): string
    {
        return (string) ($this->pdo()->query('SELECT MIN(day) FROM hits')->fetchColumn() ?: '');
    }

    /** The oldest day whose rollup is kept (`retentionMonths`); maintain() prunes what is before it. */
    public function oldestKeptDay(): string
    {
        return date('Y-m-d', strtotime($this->today() . ' -' . $this->retentionMonths . ' months'));
    }
}
