<?php

declare(strict_types=1);

namespace Station0\Support;

use Closure;
use PDO;
use PDOException;
use Psr\Log\LoggerInterface;
use Throwable;
use WeakReference;

/**
 * Repair of a store whose data can't be rebuilt: the analytics database, the
 * redirect manager's log, the search log. (`relations.sqlite` /
 * `search.sqlite` are rebuilt from content, see DocumentIndex; `db.sqlite` is
 * only ever checked, see SqliteCheck.)
 *
 * On storage whose file locks don't work two processes write at once and
 * each overwrites the other's pages. Mostly that leaves indexes that differ
 * from sound tables. run():
 *
 * 1. claim() — one repairer, by an exclusive `mkdir` (works where flock does
 *    not); the stores of other processes stop writing while it is held
 *    (onHold()), and a short wait lets writes under way finish;
 * 2. a copy of the file, `<file>.before-repair-<time>`;
 * 3. REINDEX and a full integrity_check in ONE transaction, committed only
 *    when the check is clean and no table lost or gained a row, else rolled
 *    back: a repair that does not work leaves the file as it was;
 * 4. damage that stays: with $rebuild the readable rows go to a new file and
 *    the damaged one is kept as `<file>.damaged-<time>`; without it
 *    (analytics) the file stays where it is, and while pages are damaged
 *    nothing writes to it any more (each write could overwrite sound pages).
 *
 * A busy file or an I/O error is no damage: nothing is repaired, moved or
 * concluded. At most ATTEMPTS runs in 24 hours, each noted before it starts,
 * so a run that dies counts too.
 *
 * Bookkeeping: `.sqlite-health/<file name>/` next to the file (`hold/`
 * exists only while something is wrong — the one thing a write looks at).
 */
final class SqliteRepair
{
    /** The file has no damage (any more): go on. */
    public const SOUND = 'sound';
    /** REINDEX fixed it, every row kept. */
    public const REPAIRED = 'repaired';
    /** A new file with the readable rows is in place, the damaged one kept beside it. */
    public const REPLACED = 'replaced';
    /** Damaged beyond REINDEX; the file was left as it is. */
    public const KEPT = 'kept';
    /** Not now: another process is at it, the file is busy, no room for the copy. */
    public const BUSY = 'busy';
    /** Not now: too many attempts in 24 hours. */
    public const LIMIT = 'limit';

    /** onHold(): a repair is running / the file is damaged and no longer written to. */
    public const HOLD_REPAIR  = 'repair';
    public const HOLD_STOPPED = 'stopped';

    public const HOME = '.sqlite-health';
    public const ATTEMPTS = 3;
    public const WINDOW   = 86400;
    /** Copies kept per store: of files that were repaired, and of damaged files that were replaced. */
    public const KEEP_REPAIRED = 2;
    public const KEEP_DAMAGED  = 3;
    /** A claim older than this belongs to a process that died. */
    public const STALE = 900;
    /** Right after a finished repair the errors of parallel requests need no other run. */
    private const JUST_NOW = 10;

    /** The daily check: skipped in a web request above this size, and no further table begins after this time. */
    public const DAILY_MAX_BYTES = 128 * 1024 * 1024;
    public const DAILY_BUDGET    = 5.0;
    private const DAILY_EVERY    = 82800;

    private readonly Closure $clock;

    /**
     * @param array    $options Sqlite::options() of the site config
     * @param string   $label   how the log lines begin ("analytics")
     * @param ?Closure $rebuild (?PDO $old, PDO $new): string — fill a new file from the damaged one ($old null:
     *                          not readable at all), return what was saved; null = the file is never replaced
     * @param ?Closure $scrub   (PDO $db): void — delete what must not outlive the day in a kept copy
     * @param int      $copyDays days a copy of a repaired file is kept
     * @param int      $graceMs wait after the claim, longer than a store's own lock wait
     */
    public function __construct(
        private readonly string $file,
        private readonly array $options = [],
        private readonly ?LoggerInterface $logger = null,
        private readonly string $label = 'SQLite',
        private readonly ?Closure $rebuild = null,
        private readonly ?Closure $scrub = null,
        private readonly int $copyDays = 30,
        private readonly int $graceMs = 500,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    // ── What the stores call ─────────────────────────────────────────────

    /**
     * Whether writes to $file must wait: HOLD_REPAIR, HOLD_STOPPED or null.
     * One stat on a healthy site.
     */
    public static function onHold(string $file): ?string
    {
        $hold = self::home($file) . '/hold';
        if (!is_dir($hold)) {
            return null;
        }
        if (self::stopped($file) !== null) {
            return self::HOLD_STOPPED;
        }
        $top = self::topClaim($hold);
        return $top > 0 && self::fresh($hold . '/' . $top) ? self::HOLD_REPAIR : null;
    }

    /** @throws SqliteOnHold */
    public static function assertWritable(string $file): void
    {
        $hold = self::onHold($file);
        if ($hold !== null) {
            throw new SqliteOnHold(basename($file) . ($hold === self::HOLD_REPAIR
                ? ' is being repaired'
                : ' is damaged and not written to any more (Settings → Databases)'));
        }
    }

    /**
     * Run $work; when it meets a damaged file, repair that and run $work
     * once more. Every other error is the caller's, and so is the damage
     * when it could not be repaired.
     *
     * $release closes the store's connection and returns what run() needs:
     * [identity of the file it had open, WeakReference to the PDO | null].
     *
     * @template T
     * @param Closure(): T $work
     * @param Closure(): array{0: ?int, 1: ?WeakReference} $release
     * @return T
     */
    public function guard(Closure $work, Closure $release): mixed
    {
        try {
            return $work();
        } catch (Throwable $e) {
            if (!Sqlite::isCorrupt($e)) {
                throw $e;
            }
            $error = new PDOException($e->getMessage());
            $error->errorInfo = $e instanceof PDOException ? $e->errorInfo : null;
        }
        unset($e);   // its trace may hold the connection that has to close
        [$seen, $handle] = $release();
        if (!self::usable($this->run($seen, $handle, $error->getMessage()))) {
            throw $error;
        }
        return $work();
    }

    /** Whether a run() result means "try again". */
    public static function usable(string $result): bool
    {
        return in_array($result, [self::SOUND, self::REPAIRED, self::REPLACED], true);
    }

    /** [identity, reference] of a connection its owner is about to drop, for run(). */
    public static function handle(?PDO $pdo, ?int $seen): array
    {
        return [$seen, $pdo === null ? null : WeakReference::create($pdo)];
    }

    /** Whether the daily check is due (one read; for a store's occasional housekeeping). */
    public function due(): bool
    {
        return (int) ($this->read('check')['at'] ?? 0) <= $this->now() - self::DAILY_EVERY;
    }

    /**
     * The daily look for damage that no error has shown yet. Table by table
     * (each its own short read lock); $unbounded = no size or time limit
     * (console). True = damage found, the caller closes its connection and
     * calls run().
     */
    public function check(bool $unbounded = false): bool
    {
        if (!is_file($this->file) || (!$unbounded && !$this->due())) {
            return false;
        }
        $last = $this->read('check');
        $note = ['at' => $this->now(), 'state' => SqliteIntegrity::UNCHECKED, 'next' => (string) ($last['next'] ?? '')];
        clearstatcache(true, $this->file);
        $large = !$unbounded && filesize($this->file) > self::DAILY_MAX_BYTES;
        if ($large) {
            $note['state'] = 'large';
        }
        if (!$this->write('check', $note)) {
            return false;   // could not note it: it would run on every request
        }
        $this->tidy();
        if ($large || self::onHold($this->file) !== null) {
            return false;
        }
        @set_time_limit(300);

        $state = SqliteIntegrity::OK;
        $next  = '';
        try {
            $pdo    = SqliteIntegrity::open($this->file, false);
            $tables = self::tables($pdo);
            if ($unbounded) {
                $state = SqliteIntegrity::on($pdo)['state'];
            } else {
                // A check cut short goes on where it stopped.
                $from   = array_search($note['next'], $tables, true) ?: 0;
                $tables = [...array_slice($tables, $from), ...array_slice($tables, 0, $from)];
                $start  = microtime(true);
                foreach ($tables as $table) {
                    if (microtime(true) - $start > self::DAILY_BUDGET) {
                        $next = $table;
                        break;
                    }
                    $state = SqliteIntegrity::on($pdo, $table)['state'];
                    if ($state !== SqliteIntegrity::OK) {
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $state = Sqlite::isCorrupt($e) ? SqliteIntegrity::DAMAGED : SqliteIntegrity::UNCHECKED;
        }
        $this->write('check', ['state' => $state, 'next' => $next] + $note);
        $notes = $this->read('repairs');
        if ($state === SqliteIntegrity::OK && $next === '' && ($notes['result'] ?? '') === self::KEPT) {
            unset($notes['result'], $notes['done']);   // repaired by hand meanwhile
            $this->write('repairs', $notes);
        }
        return in_array($state, [SqliteIntegrity::INDEXES, SqliteIntegrity::DAMAGED], true);
    }

    /**
     * Repair the file. The caller must have closed its connection: $handle
     * is a weak reference to it, and while that is alive nothing is done —
     * copying the file would drop the locks SQLite holds in this process.
     *
     * @param ?int   $seen Sqlite::identity() of the damaged file; another file there now ⇒ SOUND
     * @param string $why  the error that showed the damage (for the log)
     */
    public function run(?int $seen = null, ?WeakReference $handle = null, string $why = ''): string
    {
        if ($handle?->get() !== null) {
            gc_collect_cycles();
            if ($handle->get() !== null) {
                return self::BUSY;
            }
        }
        if ($this->replacedSince($seen) || $this->finishedJustNow()) {
            return self::SOUND;
        }
        if ($this->exhausted()) {
            $this->stopAgain();
            return self::LIMIT;
        }
        $claim = $this->claim();
        if ($claim === null) {
            return self::BUSY;
        }
        $aborted = ignore_user_abort(true);
        try {
            // Someone may have finished between the look and the claim.
            if ($this->replacedSince($seen) || $this->finishedJustNow()) {
                return self::SOUND;
            }
            if ($this->exhausted()) {
                return self::LIMIT;
            }
            $notes = $this->read('repairs');
            $notes['attempts'] = [...$this->attempts(), $this->now()];
            unset($notes['result'], $notes['done']);
            if (!$this->write('repairs', $notes)) {
                return self::BUSY;   // no attempt without a note of it
            }
            @set_time_limit(600);
            usleep($this->graceMs * 1000);

            [$result, $text] = $this->repair($claim);
            $left = self::ATTEMPTS - count($notes['attempts']);
            $this->write('repairs', ['result' => $result, 'done' => $this->now(), 'text' => $text,
                'file' => Sqlite::identity($this->file)] + $notes);
            $line = $this->label . ': ' . basename($this->file) . ' ' . $text
                . ($why !== '' ? ' (after: ' . $why . ')' : ' (daily check)')
                . ($left < 1 && $result !== self::KEPT ? ' No further automatic repair within 24 hours.' : '');
            match ($result) {
                self::KEPT  => $this->logger?->error($line),
                self::SOUND => $this->logger?->notice($line),
                default     => $this->logger?->warning($line),
            };
            return $result;
        } finally {
            $this->release($claim);
            $this->tidy();
            ignore_user_abort((bool) $aborted);
        }
    }

    /**
     * What is known without checking: for the admin.
     *
     * @return array{hold: ?string, checked: ?int, checkState: ?string, result: ?string, done: ?int, messages: list<string>,
     *               copies: list<array{name: string, size: int, at: int}>}
     */
    public static function status(string $file): array
    {
        $check   = self::json(self::home($file) . '/check.json');
        $repairs = self::json(self::home($file) . '/repairs.json');
        // A result about a file that is no longer there says nothing.
        $same    = isset($repairs['file']) && $repairs['file'] === Sqlite::identity($file);
        // Writing had stopped and the file changed since: repaired by hand, in place.
        if (($repairs['result'] ?? '') === self::KEPT && self::json(self::home($file) . '/hold/stopped.json') !== [] && self::stopped($file) === null) {
            $same = false;
        }
        $copies  = [];
        foreach ([...self::copies($file, 'damaged'), ...self::copies($file, 'before-repair')] as $copy) {
            $copies[] = ['name' => basename($copy), 'size' => (int) @filesize($copy), 'at' => self::copyTime($copy)];
        }
        return [
            'hold'       => self::onHold($file),
            'checked'    => isset($check['at']) ? (int) $check['at'] : null,
            'checkState' => $check['state'] ?? null,
            'result'     => $same ? ($repairs['result'] ?? null) : null,
            'done'       => $same && isset($repairs['done']) ? (int) $repairs['done'] : null,
            'messages'   => array_values(array_map('strval', (array) (self::stopped($file)['messages'] ?? []))),
            'copies'     => $copies,
        ];
    }

    // ── The repair ───────────────────────────────────────────────────────

    /** @return array{0: string, 1: string} result and what the log says after the file name */
    private function repair(int $claim): array
    {
        $found = SqliteIntegrity::file($this->file, false);
        if ($found['state'] === SqliteIntegrity::OK) {
            return [self::SOUND, 'checked, no damage found'];
        }
        if ($found['state'] === SqliteIntegrity::UNCHECKED) {
            return [self::BUSY, 'not repaired, it could not be checked: ' . ($found['messages'][0] ?? '')];
        }

        for ($try = 1; ; $try++) {
            $before = $this->settledSignature();
            try {
                $copy = $this->copy();
            } catch (Throwable $e) {
                if (Sqlite::isCorrupt($e)) {
                    break;   // even the copy can't be scrubbed: beyond REINDEX
                }
                return [self::BUSY, 'damaged, not repaired: no copy could be made (' . $e->getMessage() . ')'];
            }
            [$done, $detail] = $this->reindex($before, $claim);
            if ($done === self::REPAIRED) {
                return [self::REPAIRED, 'had damaged indexes: rebuilt, ' . $detail
                    . '; the file as it was is kept as ' . basename($copy)];
            }
            self::unlinkDatabase($copy);   // the file itself is unchanged
            if ($done === 'changed' && $try < 3) {
                continue;
            }
            if ($done !== self::KEPT) {
                return [self::BUSY, 'damaged, not repaired: ' . ($done === 'changed' ? 'other processes kept writing to it' : $detail)];
            }
            break;
        }

        // Look again before concluding: a page read while another process wrote it looks damaged too.
        $again = SqliteIntegrity::file($this->file, false);
        if ($again['state'] === SqliteIntegrity::OK) {
            return [self::SOUND, 'checked twice, no damage the second time'];
        }
        if ($again['state'] === SqliteIntegrity::UNCHECKED) {
            return [self::BUSY, 'not repaired, it could not be checked again: ' . ($again['messages'][0] ?? '')];
        }
        $messages = array_slice($again['messages'], 0, 5);
        $summary  = 'is damaged beyond a rebuild of its indexes (' . implode('; ', array_slice($messages, 0, 2)) . ')';
        return $this->rebuild === null
            ? $this->keep(SqliteIntegrity::pagesSound($again['messages']), $messages, $summary)
            : $this->rebuildFile($claim, $summary);
    }

    /**
     * REINDEX, verified before the commit.
     *
     * @return array{0: string, 1: string} REPAIRED | KEPT (does not help) | 'changed' (written to since the copy) | BUSY
     */
    private function reindex(string $before, int $claim): array
    {
        $pdo = null;
        try {
            $pdo = Sqlite::open($this->file, ['busyMs' => 10000] + $this->options);
            $pdo->exec('BEGIN IMMEDIATE');
            if (self::signature($this->file) !== $before) {
                Sqlite::rollBack($pdo);
                return ['changed', ''];
            }
            $rows = self::countRows($pdo);
            $pdo->exec('REINDEX');
            $check = SqliteIntegrity::on($pdo);
            $same  = $check['state'] === SqliteIntegrity::OK && self::countRows($pdo) === $rows;
            if ($same && $this->owns($claim)) {
                $pdo->exec('COMMIT');
                return [self::REPAIRED, array_sum($rows) . ' rows in ' . count($rows) . ' tables all kept'];
            }
            Sqlite::rollBack($pdo);
            return $same || $check['state'] === SqliteIntegrity::UNCHECKED
                ? [self::BUSY, $same ? 'the repair took too long' : ($check['messages'][0] ?? '')]
                : [self::KEPT, ''];
        } catch (Throwable $e) {
            if ($pdo !== null) {
                Sqlite::rollBack($pdo);
            }
            // 19 = two rows with the same key: rebuilding the unique index would mean deleting one.
            return Sqlite::isCorrupt($e) || Sqlite::code($e) === 19 ? [self::KEPT, ''] : [self::BUSY, $e->getMessage()];
        }
    }

    /** No $rebuild: the file stays; with damaged pages, nothing writes to it any more. */
    private function keep(bool $pagesSound, array $messages, string $summary): array
    {
        if ($pagesSound) {
            // Two rows with the same key: the pages are sound, so counting may go on.
            return [self::KEPT, $summary . '. The file is kept and still written to; it needs a repair by hand.'];
        }
        if ($this->scrub !== null) {
            try {
                $pdo = Sqlite::open($this->file, ['busyMs' => 10000] + $this->options);
                Sqlite::transaction($pdo, $this->scrub);
            } catch (Throwable) {
                // As damaged as that: nothing more to be done about it here.
            }
            $pdo = null;
        }
        $this->stop($messages);
        return [self::KEPT, $summary . '. The file is kept as it is and nothing is written to it any more: '
            . 'repair it by hand, or rename it to start a new one.'];
    }

    private function stop(array $messages): void
    {
        $this->write('hold/stopped', ['at' => $this->now(), 'signature' => self::signature($this->file), 'messages' => $messages]);
    }

    /**
     * The file changed after writing had stopped (a WAL written back late, a
     * process that did not know of it), which lifts the stop, and is still
     * damaged: stop again without another full check.
     */
    private function stopAgain(): void
    {
        $note = $this->read('hold/stopped');
        if ($note !== [] && self::onHold($this->file) === null
            && ($this->read('repairs')['file'] ?? null) === Sqlite::identity($this->file)) {
            $this->stop((array) ($note['messages'] ?? []));
        }
    }

    /** Readable rows into a new file, the damaged one kept under another name. */
    private function rebuildFile(int $claim, string $summary): array
    {
        $new  = dirname($this->file) . '/.s0-' . bin2hex(random_bytes(8)) . '.sqlite';
        $kept = $this->freeName('damaged');
        try {
            $old = null;
            try {
                $old = SqliteIntegrity::open($this->file, false, 10000);
                $old->query('SELECT COUNT(*) FROM sqlite_master')->fetchColumn();
            } catch (Throwable $e) {
                if (!Sqlite::isCorrupt($e)) {
                    throw $e;
                }
                $old = null;
            }
            $to    = Sqlite::open($new, ['busyMs' => 1000] + $this->options);
            $saved = Sqlite::transaction($to, fn (PDO $to): string => ($this->rebuild)($old, $to));
            $sound = SqliteIntegrity::on($to)['state'] === SqliteIntegrity::OK;
            $to->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();   // all of it in the one file that is moved
            $old = $to = null;
            if (!$sound || !$this->owns($claim)) {
                throw new \RuntimeException('the new file could not be completed');
            }
            @chmod($new, (@fileperms($this->file) ?: 0664) & 0777);
            // A second name first, so the damaged file never has none.
            if (!@link($this->file, $kept) && !@rename($this->file, $kept)) {
                throw new \RuntimeException('the damaged file could not be kept under another name');
            }
            if (@filesize($this->file . '-wal') > 0) {
                @rename($this->file . '-wal', $kept . '-wal');
            }
            // Never let the old file's journal be played back into the new one.
            foreach (['-wal', '-shm', '-journal'] as $suffix) {
                @unlink($this->file . $suffix);
            }
            if (!@rename($new, $this->file)) {
                @rename($kept, $this->file);
                throw new \RuntimeException('the new file could not be put in place');
            }
            return [self::REPLACED, $summary . ". It is kept as " . basename($kept) . "; a new file took its place with {$saved}."];
        } catch (Throwable $e) {
            $old = $to = null;
            return [self::BUSY, $summary . ', not replaced: ' . $e->getMessage()];
        } finally {
            self::unlinkDatabase($new);
        }
    }

    /**
     * Copy the tables that $new has from a damaged database, for $rebuild
     * closures. Tables are read in row order, never through an index; at a
     * damaged page the rest is read from the other end. Rows whose values
     * don't fit the column (a page of another table) are left out.
     *
     * @param list<string> $tables
     * @return string "123 rows (station0_404 only in part)"
     */
    public static function salvage(?PDO $old, PDO $new, array $tables): string
    {
        $rows = 0;
        $partly = [];
        foreach ($old === null ? [] : $tables as $table) {
            $columns = $new->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC);
            $names   = implode(', ', array_column($columns, 'name'));
            $insert  = $new->prepare("INSERT OR IGNORE INTO {$table} ({$names}) VALUES (" . implode(', ', array_fill(0, count($columns), '?')) . ')');
            $low = null;
            $high = null;
            $whole = true;
            foreach (['ASC', 'DESC'] as $order) {
                try {
                    do {
                        $where = [...($low !== null ? ["rowid > {$low}"] : []), ...($high !== null ? ["rowid < {$high}"] : [])];
                        $chunk = $old->query("SELECT rowid, {$names} FROM {$table} NOT INDEXED"
                            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . " ORDER BY rowid {$order} LIMIT 200");
                        // Row by row: those before a damaged page still count.
                        for ($n = 0; ($row = $chunk->fetch(PDO::FETCH_NUM)) !== false; $n++) {
                            $id = (int) array_shift($row);
                            $order === 'ASC' ? $low = $id : $high = $id;
                            if (self::fits($row, $columns)) {
                                $insert->execute($row);
                                $rows += $insert->rowCount();
                            } else {
                                $whole = false;
                            }
                        }
                    } while ($n === 200);
                    break;   // read to its end
                } catch (PDOException $e) {
                    if (!Sqlite::isCorrupt($e) && Sqlite::code($e) !== 1) {
                        throw $e;
                    }
                    $whole = false;   // 1 = the table itself is not there
                }
            }
            if (!$whole) {
                $partly[] = $table;
            }
        }
        return $rows . ' rows' . ($partly === [] ? '' : ' (' . implode(', ', $partly) . ' only in part)');
    }

    private static function fits(array $row, array $columns): bool
    {
        foreach ($columns as $i => $column) {
            $value = $row[$i];
            if ($value === null) {
                if ((int) $column['notnull'] === 1 || (int) $column['pk'] > 0) {
                    return false;
                }
            } elseif ($column['type'] === 'INTEGER' ? !is_int($value) : !is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                return false;
            }
        }
        return true;
    }

    // ── Claims ───────────────────────────────────────────────────────────

    /**
     * Become the one repairer: `hold/<n>` made by mkdir, which only one
     * process can succeed in, on network storage too. A claim older than
     * STALE is overtaken by making the next number — never by removing it,
     * which two processes could do one after the other.
     */
    private function claim(): ?int
    {
        $hold = $this->path('hold');
        if (!is_dir($hold)) {
            @mkdir($hold, 0775, true);
        }
        $top = self::topClaim($hold);
        if ($top > 0 && self::fresh($hold . '/' . $top)) {
            return null;
        }
        return @mkdir($hold . '/' . ($top + 1), 0775) ? $top + 1 : null;
    }

    /** Still the repairer: not overtaken as dead. */
    private function owns(int $claim): bool
    {
        return self::topClaim($this->path('hold')) === $claim;
    }

    private function release(int $claim): void
    {
        for ($n = $claim; $n > 0; $n--) {
            @rmdir($this->path('hold/' . $n));
        }
        @rmdir($this->path('hold'));   // stays when it holds a newer claim or stopped.json
    }

    private static function topClaim(string $hold): int
    {
        return max([0, ...array_map('intval', array_filter(@scandir($hold) ?: [], 'ctype_digit'))]);
    }

    private static function fresh(string $dir): bool
    {
        clearstatcache(true, $dir);
        $made = @filemtime($dir);
        return $made !== false && abs(time() - $made) < self::STALE;
    }

    // ── Notes and limits ─────────────────────────────────────────────────

    /** @return list<int> times of the runs within WINDOW */
    private function attempts(): array
    {
        $since = $this->now() - self::WINDOW;
        return array_values(array_filter(array_map('intval', (array) ($this->read('repairs')['attempts'] ?? [])), fn (int $t): bool => $t > $since));
    }

    private function exhausted(): bool
    {
        $notes = $this->read('repairs');
        // Found beyond repair within the window, and still the same file.
        $kept = ($notes['result'] ?? '') === self::KEPT && ($notes['done'] ?? 0) > $this->now() - self::WINDOW
            && ($notes['file'] ?? null) === Sqlite::identity($this->file);
        return $kept || count($this->attempts()) >= self::ATTEMPTS;
    }

    private function finishedJustNow(): bool
    {
        $notes = $this->read('repairs');
        return self::usable((string) ($notes['result'] ?? '')) && abs($this->now() - (int) ($notes['done'] ?? 0)) < self::JUST_NOW;
    }

    private function replacedSince(?int $seen): bool
    {
        $now = Sqlite::identity($this->file);
        return $now === null || ($seen !== null && $now !== $seen);
    }

    /** The note that writing has stopped, while it is about the file that is there. */
    private static function stopped(string $file): ?array
    {
        $note = self::json(self::home($file) . '/hold/stopped.json');
        return ($note['signature'] ?? null) === self::signature($file) ? $note : null;
    }

    private static function home(string $file): string
    {
        return dirname($file) . '/' . self::HOME . '/' . basename($file);
    }

    private function path(string $name): string
    {
        return self::home($this->file) . '/' . $name;
    }

    private function read(string $name): array
    {
        return self::json($this->path($name . '.json'));
    }

    private function write(string $name, array $data): bool
    {
        return AtomicFile::tryWrite($this->path($name . '.json'), (string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function json(string $path): array
    {
        $data = json_decode((string) @file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    // ── Files ────────────────────────────────────────────────────────────

    /** Changes with every write to the file or its WAL (stat only: opening it here would drop SQLite's locks). */
    private static function signature(string $file): string
    {
        $out = [];
        foreach ([$file, $file . '-wal'] as $path) {
            clearstatcache(true, $path);
            $stat = @stat($path);
            // An empty WAL is as good as none.
            $out[] = $stat === false || ($stat['size'] === 0 && $path !== $file) ? '-' : $stat['ino'] . ':' . $stat['size'] . ':' . $stat['mtime'];
        }
        return implode('|', $out);
    }

    /** The signature once the second of the last write is over, so that a later write must change it. */
    private function settledSignature(): string
    {
        for ($i = 0; $i < 25; $i++) {
            clearstatcache();
            if (max((int) @filemtime($this->file), (int) @filemtime($this->file . '-wal')) < time()) {
                break;
            }
            usleep(50_000);
        }
        return self::signature($this->file);
    }

    /** Copy the file (and its WAL) as `before-repair`. No connection of this process may be open. */
    private function copy(): string
    {
        $size = (int) @filesize($this->file);
        $free = @disk_free_space(dirname($this->file));
        // The copy, and the journal of a REINDEX.
        if ($free !== false && $free < $size * 2 + 1024 * 1024) {
            throw new \RuntimeException('not enough disk space');
        }
        $copy = $this->freeName('before-repair');
        try {
            foreach (['', '-wal'] as $suffix) {
                $length = (int) @filesize($this->file . $suffix);
                if ($suffix !== '' && $length === 0) {
                    continue;
                }
                if (!@copy($this->file . $suffix, $copy . $suffix) || filesize($copy . $suffix) < $length) {
                    throw new \RuntimeException('writing it failed');
                }
                @chmod($copy . $suffix, (@fileperms($this->file) ?: 0664) & 0777);
            }
            if ($this->scrub !== null) {
                $pdo = Sqlite::open($copy, ['journal' => 'delete', 'busyMs' => 1000]);
                $pdo->exec('PRAGMA secure_delete = 1');
                Sqlite::transaction($pdo, $this->scrub);
                $pdo = null;
            }
        } catch (Throwable $e) {
            $pdo = null;
            self::unlinkDatabase($copy);
            throw $e;
        }
        return $copy;
    }

    private function freeName(string $kind): string
    {
        $base = $this->file . '.' . $kind . '-' . date('Ymd-His', $this->now());
        for ($name = $base, $i = 2; file_exists($name); $i++) {
            $name = $base . '-' . $i;
        }
        return $name;
    }

    /** @return list<string> copies of a kind, newest first */
    private static function copies(string $file, string $kind): array
    {
        $prefix = basename($file) . '.' . $kind . '-';
        $out = [];
        foreach (@scandir(dirname($file)) ?: [] as $name) {
            if (str_starts_with($name, $prefix) && preg_match('/^\d{8}-\d{6}(-\d+)?$/', substr($name, strlen($prefix)))) {
                $out[] = dirname($file) . '/' . $name;
            }
        }
        natsort($out);
        return array_reverse(array_values($out));
    }

    private static function copyTime(string $copy): int
    {
        return preg_match('/-(\d{8})-(\d{6})(-\d+)?$/', $copy, $m) ? (int) strtotime($m[1] . 'T' . $m[2]) : 0;
    }

    /** Copies beyond the limits, and the claim of a repairer that died. */
    private function tidy(): void
    {
        foreach (self::copies($this->file, 'before-repair') as $i => $copy) {
            if ($i >= self::KEEP_REPAIRED || self::copyTime($copy) < $this->now() - $this->copyDays * 86400) {
                self::unlinkDatabase($copy);
            }
        }
        foreach (array_slice(self::copies($this->file, 'damaged'), self::KEEP_DAMAGED) as $copy) {
            self::unlinkDatabase($copy);
        }
        $hold = $this->path('hold');
        if (!is_dir($hold)) {
            return;
        }
        if (is_file($hold . '/stopped.json') && self::stopped($this->file) === null) {
            @unlink($hold . '/stopped.json');   // about a file that has been repaired or replaced since
        }
        $top = self::topClaim($hold);
        if ($top === 0 || !self::fresh($hold . '/' . $top)) {
            $this->release($top);
        }
    }

    private static function unlinkDatabase(string $file): void
    {
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            @unlink($file . $suffix);
        }
    }

    /** @return list<string> the file's own tables */
    private static function tables(PDO $pdo): array
    {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<string, int> rows per table, counted in the table itself */
    private static function countRows(PDO $pdo): array
    {
        $out = [];
        foreach (self::tables($pdo) as $table) {
            $out[$table] = (int) $pdo->query('SELECT COUNT(*) FROM "' . str_replace('"', '""', $table) . '" NOT INDEXED')->fetchColumn();
        }
        return $out;
    }
}
