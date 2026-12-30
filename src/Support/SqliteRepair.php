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
 *    (onHold()), and a short wait lets writes under way finish. Where they
 *    go on after that — another process does not see the claim yet — or the
 *    storage is known to be a network one, the repair is split: this run
 *    only leaves a note that writing is paused (`hold/postponed.json`), and
 *    the first write after PAUSE seconds does the repair, once the file has
 *    stood still (quiet()). No process waits, and a pause nobody ends is
 *    over after STALE;
 * 2. a copy of the file, `<file>.before-repair-<time>`;
 * 3. REINDEX and a full integrity_check in ONE transaction, committed only
 *    when the check is clean and no table lost or gained a row, else rolled
 *    back: a repair that does not work leaves the file as it was;
 * 4. damage that stays, but provably in indexes only (moveAll()): every row
 *    goes to a new file, the damaged one is kept as `<file>.damaged-<time>`;
 * 5. anything else: with $rebuild the readable rows go to a new file, the
 *    damaged one kept the same way; without it
 *    (analytics) the file stays where it is, and while pages are damaged
 *    nothing writes to it any more (each write could overwrite sound pages).
 *
 * A busy file or an I/O error is no damage: nothing is repaired, moved or
 * concluded. At most ATTEMPTS runs in 24 hours, each noted before it starts,
 * so a run that dies counts too. A repair of a damaged file that had to be put
 * off is tried again by the first write after RETRY seconds, without another
 * error. After the last attempt nothing is written until all of them are out
 * of the 24 hours (HOLD_HALTED), then it starts over.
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
    /** Only indexes were damaged, REINDEX could not help: a new file with every row is in place, the damaged one kept beside it. */
    public const MOVED = 'moved';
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
    /** onHold(): every attempt failed, no writes until the next one / a put-off repair is due, the next write does it. */
    public const HOLD_HALTED  = 'halted';
    public const HOLD_DUE     = 'due';

    public const HOME = '.sqlite-health';
    public const ATTEMPTS = 3;
    public const WINDOW   = 86400;
    /** Copies kept per store: of files that were repaired, and of damaged files that were replaced. */
    public const KEEP_REPAIRED = 2;
    public const KEEP_DAMAGED  = 3;
    /** A claim older than this belongs to a process that died. */
    public const STALE = 900;
    /** Seconds from the start of a pause to the repair: other processes may see it late (18 s were measured once). */
    public const PAUSE = 60;
    /** The file must not have changed for this long then; when it still does after MAX_PAUSE, the attempt has failed. */
    private const QUIET     = 10;
    private const MAX_PAUSE = 300;
    /** Seconds to the next attempt, after the first and the second. */
    public const RETRY = [300, 1800];
    /** repair(): other processes wrote to the file / the writes have to be paused first. */
    private const CHANGED = 'changed';
    private const WAIT    = 'wait';
    /** Seconds the file is watched, at least, before a new one takes its place. */
    private const WATCH = 0.2;
    /** Right after a finished repair the errors of parallel requests need no other run. */
    private const JUST_NOW = 10;

    /** The daily check: skipped in a web request above this size, and no further table begins after this time. */
    public const DAILY_MAX_BYTES = 128 * 1024 * 1024;
    public const DAILY_BUDGET    = 5.0;
    private const DAILY_EVERY    = 82800;

    private readonly Closure $clock;

    /** @var array<string, true> files whose due repair this process tried in vain: the write in hand goes on */
    private static array $tried = [];

    /**
     * @param array    $options Sqlite::options() of the site config
     * @param string   $label   how the log lines begin ("analytics")
     * @param ?Closure $rebuild (?PDO $old, PDO $new): string — fill a new file from the damaged one ($old null:
     *                          not readable at all), return what was saved; null = the file is never replaced
     * @param ?Closure $scrub   (PDO $db): void — delete what must not outlive the day in a kept copy
     * @param ?Closure $secrets (PDO $db): list<string> — the same as strings, wiped byte by byte from a kept
     *                          damaged file (SQL on damaged pages could fail, or damage more)
     * @param int      $copyDays days a copy of a repaired file is kept
     * @param int      $graceMs wait after the claim, longer than a store's own lock wait
     * @param ?bool    $network whether writes have to be paused by a request of their own; null = find out
     * @param int      $pause   seconds of that pause before the repair
     */
    public function __construct(
        private readonly string $file,
        private readonly array $options = [],
        private readonly ?LoggerInterface $logger = null,
        private readonly string $label = 'SQLite',
        private readonly ?Closure $rebuild = null,
        private readonly ?Closure $scrub = null,
        private readonly ?Closure $secrets = null,
        private readonly int $copyDays = 30,
        private readonly int $graceMs = 500,
        ?Closure $clock = null,
        private readonly ?bool $network = null,
        private readonly int $pause = self::PAUSE,
        /** Never delete older copies next to the file. */
        private readonly bool $keepCopies = false,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    // ── What the stores call ─────────────────────────────────────────────

    /**
     * Whether writes to $file must wait: a HOLD_ constant or null. One stat on a healthy site.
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
        if ($top > 0 && self::fresh($hold . '/' . $top)) {
            return self::HOLD_REPAIR;
        }
        $note = self::postponed($file);
        return match (true) {
            $note === null            => null,
            self::ripe($note)         => self::HOLD_DUE,
            isset($note['paused'])    => self::HOLD_REPAIR,
            self::changedSince($note, $file) => self::HOLD_DUE,   // repaired by hand, in place? run() looks
            !empty($note['halted'])   => self::HOLD_HALTED,
            default                   => null,
        };
    }

    /** @throws SqliteOnHold */
    public static function assertWritable(string $file): void
    {
        $hold = self::onHold($file);
        if ($hold === null || ($hold === self::HOLD_DUE && isset(self::$tried[$file]) && !self::pausedNow($file))) {
            return;
        }
        throw new SqliteOnHold(basename($file) . match ($hold) {
            self::HOLD_REPAIR => ' is being repaired',
            self::HOLD_DUE    => ' is damaged, its repair is due',
            self::HOLD_HALTED => ' is damaged and not written to until the next attempt to repair it (Settings → Databases)',
            default           => ' is damaged and not written to any more (Settings → Databases)',
        });
    }

    /**
     * Run $work; when it meets a damaged file, repair that and run $work
     * once more. The same when $work may not write because a put-off repair
     * is due. Every other error is the caller's, and so is the damage when it
     * could not be repaired.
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
        } catch (SqliteOnHold $e) {
            if (self::onHold($this->file) !== self::HOLD_DUE) {
                throw $e;
            }
            $error = null;
        } catch (Throwable $e) {
            if (!Sqlite::isCorrupt($e)) {
                throw $e;
            }
            $error = new PDOException($e->getMessage());
            $error->errorInfo = $e instanceof PDOException ? $e->errorInfo : null;
        }
        unset($e);   // its trace may hold the connection that has to close
        [$seen, $handle] = $release();
        if ($error === null) {
            return $this->resume($work, $seen, $handle);
        }
        if (!self::usable($this->run($seen, $handle, $error->getMessage()))) {
            throw $error;
        }
        return $work();
    }

    /** The due repair, then $work, unless writing has to wait (longer). */
    private function resume(Closure $work, ?int $seen, ?WeakReference $handle): mixed
    {
        if (!self::usable($this->run($seen, $handle))) {
            self::$tried[$this->file] = true;   // it may not even be possible to note that it failed: no reason to stop for good
        }
        try {
            return $work();
        } finally {
            unset(self::$tried[$this->file]);
        }
    }

    /** Whether a run() result means "try again". */
    public static function usable(string $result): bool
    {
        return in_array($result, [self::SOUND, self::REPAIRED, self::MOVED, self::REPLACED], true);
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
        $limit = TimeLimit::start(300);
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
        } finally {
            TimeLimit::restore($limit);
        }
        $this->write('check', ['state' => $state, 'next' => $next] + $note);
        $notes = $this->read('repairs');
        if ($state === SqliteIntegrity::OK && $next === '') {   // repaired by hand meanwhile
            if (($notes['result'] ?? '') === self::KEPT) {
                unset($notes['result'], $notes['done']);
                $this->write('repairs', $notes);
            }
            if (self::postponed($this->file) !== null) {
                $this->settle();
            }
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
        $note = self::postponed($this->file);
        if ($note !== null && !self::ripe($note) && !self::changedSince($note, $this->file)) {
            return self::BUSY;   // its time has not come, whatever errors the damage causes meanwhile
        }
        if ($note === null && $this->exhausted()) {
            $this->stopAgain();
            return self::LIMIT;
        }
        $claim = $this->claim();
        if ($claim === null) {
            return self::BUSY;
        }
        $aborted = ignore_user_abort(true);
        $limit   = null;
        try {
            // Someone may have finished between the look and the claim.
            if ($this->replacedSince($seen) || $this->finishedJustNow()) {
                return self::SOUND;
            }
            if (self::postponed($this->file) != $note) {
                return self::BUSY;
            }
            $why = $why !== '' ? $why : (string) ($note['why'] ?? '');
            $paused = isset($note['paused']);   // the second half of an attempt that is already counted
            if (!$paused && $this->exhausted()) {
                if ($note !== null && !empty($note['halted'])) {
                    // Changed although nothing here writes to it: repaired by hand, or a late write.
                    if (SqliteIntegrity::file($this->file, false)['state'] === SqliteIntegrity::OK) {
                        $this->settle();
                        $this->logger?->notice($this->label . ': ' . basename($this->file) . ' was repaired by hand, it is written to again.');
                        return self::SOUND;
                    }
                    $this->halt($note);
                } elseif ($note !== null) {     // the last attempt died
                    $text = $this->halt($note);   // not inside the call: without a logger it would not run
                    $this->logger?->error($this->label . ': ' . basename($this->file) . ' is damaged, the last repair did not finish.' . $text);
                }
                return self::LIMIT;
            }
            $quiet = !$paused || $this->quiet($claim);
            if (!$quiet && abs(time() - (int) $note['paused']) < max(self::MAX_PAUSE, $this->pause)) {
                return self::BUSY;              // still written to: the pause goes on, the next write looks again
            }
            $notes = $this->read('repairs');
            if (!$paused) {
                $notes['attempts'] = [...$this->attempts(), $this->now()];
                unset($notes['result'], $notes['done']);
                if (!$this->write('repairs', $notes)) {
                    return self::BUSY;          // no attempt without a note of it
                }
            }
            $notes += ['attempts' => []];
            $slow = !empty($note['slow']) || ($this->network ?? SqliteCheck::mountOf(dirname($this->file))['network']);
            $note = $note === null ? null : $this->postpone(self::STALE, ['slow' => $slow] + $note);   // should this run die
            $limit = TimeLimit::start(600);
            if (!$paused) {
                usleep($this->graceMs * 1000);
            }

            [$result, $text] = $quiet ? $this->repair($claim, $slow && !$paused, ['slow' => $slow, 'why' => $why])
                : [self::CHANGED, 'damaged, not repaired: other processes kept writing to it'];
            $note = self::postponed($this->file);   // there is one as soon as damage was found
            if (!$paused && in_array($result, [self::WAIT, self::CHANGED], true)
                && $this->postpone($this->pause, ['slow' => true] + (array) $note, time()) !== null) {
                $this->logger?->warning($this->label . ': ' . basename($this->file) . ' is damaged. Nothing is written to it for a moment, '
                    . 'the repair follows with the first write in ' . $this->pause . ' s or later' . ($why !== '' ? ' (after: ' . $why . ')' : ''));
                return self::BUSY;
            }
            if (in_array($result, [self::WAIT, self::CHANGED], true)) {
                $result = self::BUSY;
            }
            $left = self::ATTEMPTS - count($notes['attempts']);
            $last = false;
            if ($result !== self::BUSY) {
                $this->settle();
            } elseif ($note !== null) {
                $last = $left < 1;
                $text .= $last ? '.' . $this->halt($note)
                    : '. Next attempt after ' . date('H:i', $this->postpone(self::RETRY[count($notes['attempts']) - 1] ?? self::RETRY[0], $note)['next'] ?? time()) . '.';
            }
            $this->write('repairs', ['result' => $result, 'done' => $this->now(), 'text' => $text,
                'file' => Sqlite::identity($this->file)] + $notes);
            $line = $this->label . ': ' . basename($this->file) . ' ' . $text
                . ($why !== '' ? ' (after: ' . $why . ')' : ' (daily check)')
                . ($left < 1 && !$last && $result !== self::KEPT ? ' No further automatic repair within 24 hours.' : '');
            match (true) {
                $last || $result === self::KEPT => $this->logger?->error($line),
                $result === self::SOUND         => $this->logger?->notice($line),
                default                         => $this->logger?->warning($line),
            };
            return $result;
        } finally {
            $this->release($claim);
            $this->tidy();
            ignore_user_abort((bool) $aborted);
            if ($limit !== null) {
                TimeLimit::restore($limit);
            }
        }
    }

    /**
     * Repair a downloaded copy (`console sqlite:repair`): nobody else writes
     * to it, so there is no pause. Notes of the site that came along with the
     * copy don't count and stay as they are, and so do older copies next to it.
     */
    public static function copyOf(string $file, ?LoggerInterface $logger = null): string
    {
        $home  = self::home($file);
        $aside = is_dir($home) ? $home . '.aside-' . bin2hex(random_bytes(4)) : null;
        if ($aside !== null && !@rename($home, $aside)) {
            throw new \RuntimeException('the notes next to the copy could not be put aside: ' . $home);
        }
        try {
            return (new self($file, ['journal' => 'delete', 'busyMs' => null], $logger, 'SQLite', graceMs: 0, network: false, keepCopies: true))->run();
        } finally {
            Fs::removeTree($home);
            if ($aside !== null) {
                @rename($aside, $home);
            }
            @rmdir(dirname($home));   // stays when it holds something
        }
    }

    /**
     * What is known without checking: for the admin.
     *
     * `retry` = when a put-off repair is tried again, `failed` = all attempts
     * failed and the file is not repaired yet.
     *
     * @return array{hold: ?string, retry: ?int, failed: bool, checked: ?int, checkState: ?string, result: ?string, done: ?int, messages: list<string>,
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
        $hold = self::onHold($file);
        $note = self::postponed($file);
        return [
            'hold'       => $hold !== self::HOLD_DUE ? $hold : (self::pausedNow($file) ? self::HOLD_REPAIR : null),
            'retry'      => isset($note['next']) ? (int) $note['next'] : null,
            'failed'     => !empty($note['failed']),
            'checked'    => isset($check['at']) ? (int) $check['at'] : null,
            'checkState' => $check['state'] ?? null,
            'result'     => $same ? ($repairs['result'] ?? null) : null,
            'done'       => $same && isset($repairs['done']) ? (int) $repairs['done'] : null,
            'messages'   => array_values(array_map('strval', (array) (self::stopped($file)['messages'] ?? []))),
            'copies'     => $copies,
        ];
    }

    // ── The repair ───────────────────────────────────────────────────────

    /**
     * @param bool  $wait stop at WAIT once damage is found: writing has to be paused first
     * @param array $note what to remember of a damaged file (postpone())
     * @return array{0: string, 1: string} result (or WAIT, CHANGED) and what the log says after the file name
     */
    private function repair(int $claim, bool $wait, array $note): array
    {
        $found = SqliteIntegrity::file($this->file, false);
        if ($found['state'] === SqliteIntegrity::OK) {
            return [self::SOUND, 'checked, no damage found'];
        }
        if ($found['state'] === SqliteIntegrity::UNCHECKED) {
            return [self::BUSY, 'not repaired, it could not be checked: ' . ($found['messages'][0] ?? '')];
        }
        // Damaged, so from here on the repair comes back, also when this run dies.
        $this->postpone(self::STALE, $note + (self::postponed($this->file) ?? []));
        if ($wait) {
            return [self::WAIT, 'damaged, not repaired: writing to it could not be paused'];
        }

        for ($try = 1; ; $try++) {
            $before = $this->settledSignature();
            if ($before === null) {
                if ($try < 3) {
                    continue;
                }
                return [self::CHANGED, 'damaged, not repaired: other processes kept writing to it'];
            }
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
            if ($done === self::CHANGED && $try < 3) {
                continue;
            }
            if ($done !== self::KEPT) {
                return $done === self::CHANGED
                    ? [self::CHANGED, 'damaged, not repaired: other processes kept writing to it']
                    : [self::BUSY, 'damaged, not repaired: ' . $detail];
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
        for ($try = 1; ; $try++) {
            $moved = $this->moveAll($claim, $summary);
            if (($moved[0] ?? null) !== self::CHANGED || $try === 3) {
                break;
            }
        }
        return $moved ?? ($this->rebuild === null
            ? $this->keep(SqliteIntegrity::pagesSound($again['messages']), $messages, $summary)
            : $this->rebuildFile($claim, $summary));
    }

    /**
     * REINDEX, verified before the commit.
     *
     * @return array{0: string, 1: string} REPAIRED | KEPT (does not help) | CHANGED (written to since the copy) | BUSY
     */
    private function reindex(string $before, int $claim): array
    {
        $pdo = null;
        try {
            $pdo = Sqlite::open($this->file, ['busyMs' => 10000] + $this->options);
            $pdo->exec('BEGIN IMMEDIATE');
            if (self::signature($this->file) !== $before) {
                Sqlite::rollBack($pdo);
                return [self::CHANGED, ''];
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
        $this->scrubFile();
        $this->stop($messages);
        return [self::KEPT, $summary . '. The file is kept as it is and nothing is written to it any more: '
            . 'repair it by hand, or rename it to start a new one.'];
    }

    /** $scrub on the file itself, before writing to it stops. */
    private function scrubFile(): void
    {
        if ($this->scrub === null) {
            return;
        }
        try {
            $pdo = Sqlite::open($this->file, ['busyMs' => 10000] + $this->options);
            Sqlite::transaction($pdo, $this->scrub);
        } catch (Throwable) {
            // As damaged (or busy) as that: nothing more to be done about it here.
        }
        $pdo = null;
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

    /**
     * Every row into a new file with new indexes, when it is proven that only
     * indexes are damaged (a page of an index that something else uses too:
     * REINDEX can't free it). Null = not proven, CHANGED = written to
     * meanwhile; nothing was changed by either.
     *
     * Rows overwritten before the damage was found are gone without a trace;
     * no check can tell, and REINDEX could not either.
     */
    private function moveAll(int $claim, string $summary): ?array
    {
        $new = $this->tempName();
        $scratch = $this->tempName();
        $to = null;
        $changed = [self::CHANGED, $summary . ', not moved to a new file: other processes kept writing to it'];
        try {
            $before = $this->settledSignature();
            if ($before === null) {
                return $changed;
            }
            $settled = microtime(true);
            $this->duplicate($scratch);
            try {
                $proven = self::onlyIndexesDamaged($scratch);
            } catch (PDOException $e) {
                if (SqliteIntegrity::passing(Sqlite::code($e))) {
                    throw $e;
                }
                $proven = false;
            }
            if (!$proven) {
                // A copy made while someone wrote is torn, which says nothing about the file.
                return self::signature($this->file) === $before ? null : $changed;
            }
            self::unlinkDatabase($scratch);   // its room is needed for the new file

            // Who writes all the time shows within this; from the lock on such a write
            // would only wait, and then go to the old file. A larger one took as long anyway.
            usleep((int) max(0, 1e6 * ($settled + self::WATCH - microtime(true))));
            $to = Sqlite::open($new, ['busyMs' => 10000] + $this->options);
            $to->prepare('ATTACH ? AS old')->execute([$this->file]);
            $to->exec('BEGIN IMMEDIATE');     // locks both files
            if (self::signature($this->file) !== $before) {
                return $changed;
            }
            $rows = self::copyTables($to);
            $secrets = $rows === null || $this->secrets === null ? [] : ($this->secrets)($to);
            $to->exec($rows === null ? 'ROLLBACK' : 'COMMIT');
            if (self::signature($this->file) !== $before) {
                return $changed;
            }
            $to->exec('DETACH old');          // integrity_check looks at attached files too
            if ($rows === null || SqliteIntegrity::on($to)['state'] !== SqliteIntegrity::OK || self::countRows($to) !== $rows) {
                return null;
            }
            $to->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
            $to = null;
            // With a WAL the DETACH may have written it back, so only a file without one can be compared again.
            if (str_ends_with($before, '|-') && self::signature($this->file) !== $before) {
                return $changed;
            }
            $kept = $this->swap($new, $claim);
            $wiped = self::wipe($kept, $secrets);
            return [self::MOVED, $summary . ', in indexes only: a new file took its place with all '
                . array_sum($rows) . ' rows in ' . count($rows) . ' tables. The damaged one is kept as ' . basename($kept) . '.'
                . ($wiped ? '' : ' It could not be cleared of visitor salts: delete it.')];
        } catch (Throwable $e) {
            // A lock, the disk, another writer: another time. Damage after all, two rows with one key…: not provable.
            return $e instanceof PDOException && !SqliteIntegrity::passing(Sqlite::code($e))
                ? null
                : [self::BUSY, $summary . ', not moved to a new file: ' . $e->getMessage()];
        } finally {
            $to = null;
            self::unlinkDatabase($new);
            self::unlinkDatabase($scratch);
        }
    }

    /**
     * Whether every table of $scratch, a copy this destroys, is sound and
     * complete. Its indexes are struck from the schema and the tables
     * declared without keys, so that integrity_check walks nothing but the
     * tables and sqlite_master; a page two tables share, or a table and the
     * list of free pages, is reported then. That does not depend on the
     * wording of messages, which name the damaged tree only in new SQLite
     * versions, or on a check that breaks off at a damaged index.
     *
     * Not seen that way: a foreign page inside a long row (overflow pages
     * have no type) or a leaf of another table. So long rows, and values of
     * another type than their column, prove nothing.
     */
    private static function onlyIndexesDamaged(string $scratch): bool
    {
        $pdo = self::plain($scratch);
        $room = (int) $pdo->query('PRAGMA page_size')->fetchColumn() - 300;   // a row up to this has no overflow page
        $schema = $pdo->query('SELECT type, name, sql FROM sqlite_master ORDER BY rowid')->fetchAll(PDO::FETCH_ASSOC);
        $bare = [];
        foreach ($schema as ['type' => $type, 'name' => $name, 'sql' => $sql]) {
            if (strlen((string) $sql) + 3 * strlen($name) + 60 > $room) {
                return false;
            }
            if ($type === 'index' || self::internal($name)) {
                continue;
            }
            if ($type !== 'table' || !preg_match('/^CREATE TABLE\b/i', (string) $sql) || preg_match('/\bWITHOUT\s+ROWID\b/i', (string) $sql)) {
                return false;   // nothing Station0 makes
            }
            $columns = $pdo->query('PRAGMA table_xinfo(' . self::quote($name) . ')')->fetchAll(PDO::FETCH_ASSOC);
            $length = [];
            $wrong  = [];
            foreach ($columns as $column) {
                if ((int) $column['hidden'] !== 0) {
                    return false;
                }
                $field    = self::quote($column['name']);
                $length[] = "COALESCE(length(CAST({$field} AS BLOB)), 0) + 10";
                $types    = ['INTEGER' => "'integer'", 'TEXT' => "'text'"][strtoupper($column['type'])] ?? null;
                if ($types !== null) {
                    $wrong[] = "typeof({$field}) NOT IN ({$types}, 'null')";
                }
            }
            $bad = $pdo->query('SELECT COUNT(*) FROM ' . self::quote($name) . ' NOT INDEXED WHERE '
                . implode(' + ', $length) . " > {$room}" . ($wrong === [] ? '' : ' OR ' . implode(' OR ', $wrong)))->fetchColumn();
            if ((int) $bad !== 0) {
                return false;
            }
            $bare[$name] = 'CREATE TABLE ' . self::quote($name) . ' (' . implode(', ', array_map(self::quote(...), array_column($columns, 'name'))) . ')';
        }
        $pdo->exec('PRAGMA writable_schema = 1');
        $pdo->exec('BEGIN IMMEDIATE');
        $pdo->exec("DELETE FROM sqlite_master WHERE type = 'index'");
        $set = $pdo->prepare("UPDATE sqlite_master SET sql = ? WHERE type = 'table' AND name = ?");
        foreach ($bare as $name => $sql) {
            $set->execute([$sql, $name]);
        }
        $pdo->exec('COMMIT');
        $set = $pdo = null;
        // Every page of the old indexes is "never used" now: no limit may cut the list short.
        return SqliteIntegrity::on(self::plain($scratch), limit: 1_000_000_000)['state'] === SqliteIntegrity::OK;
    }

    /**
     * Schema, rows, versions of the attached `old` into `main`, in the
     * caller's transaction. Null = not every row arrived.
     *
     * @return ?array<string, int> rows per table
     */
    private static function copyTables(PDO $to): ?array
    {
        $schema = $to->query('SELECT type, name, sql FROM old.sqlite_master WHERE sql IS NOT NULL ORDER BY rowid')->fetchAll(PDO::FETCH_ASSOC);
        $rows = [];
        foreach ($schema as ['type' => $type, 'name' => $name, 'sql' => $sql]) {
            if ($type !== 'table' || self::internal($name)) {
                continue;
            }
            $table = self::quote($name);
            $to->exec($sql);
            $names = implode(', ', array_map(self::quote(...), $to->query("PRAGMA main.table_info({$table})")->fetchAll(PDO::FETCH_COLUMN, 1)));
            $rows[$name] = (int) $to->query("SELECT COUNT(*) FROM old.{$table} NOT INDEXED")->fetchColumn();
            if ($to->exec("INSERT INTO main.{$table} ({$names}) SELECT {$names} FROM old.{$table} NOT INDEXED ORDER BY rowid") !== $rows[$name]) {
                return null;
            }
        }
        if (in_array('sqlite_sequence', array_column($schema, 'name'), true)) {
            $to->exec('DELETE FROM main.sqlite_sequence');
            $to->exec('INSERT INTO main.sqlite_sequence (name, seq) SELECT name, seq FROM old.sqlite_sequence');
        }
        foreach ($schema as ['type' => $type, 'sql' => $sql]) {
            if ($type === 'index') {
                $to->exec($sql);
            }
        }
        foreach (['user_version', 'application_id'] as $pragma) {
            $to->exec("PRAGMA main.{$pragma} = " . (int) $to->query("PRAGMA old.{$pragma}")->fetchColumn());
        }
        ksort($rows);
        return $rows;
    }

    /** SQLite's own tables: `sqlite_sequence` is copied apart, `sqlite_stat*` only helps the query planner. */
    private static function internal(string $name): bool
    {
        return str_starts_with(strtolower($name), 'sqlite_');
    }

    private static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    private static function plain(string $file): PDO
    {
        return new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function tempName(): string
    {
        return dirname($this->file) . '/.s0-' . bin2hex(random_bytes(8)) . '.sqlite';
    }

    /** Overwrite every occurrence of $secrets in a file that nothing here has open through SQLite. */
    private static function wipe(string $file, array $secrets): bool
    {
        $secrets = array_filter($secrets, static fn (string $s): bool => $s !== '');
        if ($secrets === []) {
            return true;
        }
        $overlap = max(array_map(strlen(...), $secrets)) - 1;
        foreach ([$file, $file . '-wal'] as $path) {
            if (!is_file($path)) {
                continue;
            }
            $fh = @fopen($path, 'r+b');
            if ($fh === false) {
                return false;
            }
            $done = true;
            for ($at = 0; $done && fseek($fh, $at) === 0 && ($chunk = (string) fread($fh, 1 << 20)) !== ''; $at += max(1, strlen($chunk) - $overlap)) {
                foreach ($secrets as $secret) {
                    for ($i = 0; ($i = strpos($chunk, $secret, $i)) !== false; $i += strlen($secret)) {
                        $done = $done && fseek($fh, $at + $i) === 0 && fwrite($fh, str_repeat('0', strlen($secret))) === strlen($secret);
                    }
                }
                if (strlen($chunk) <= $overlap) {
                    break;
                }
            }
            if (!fclose($fh) || !$done) {
                return false;
            }
        }
        return true;
    }

    /**
     * Put $new in the place of the file and keep that as `damaged`; returns
     * its name. No connection of this process may be open.
     */
    private function swap(string $new, int $claim): string
    {
        if (!$this->owns($claim)) {
            throw new \RuntimeException('the repair took too long');
        }
        $kept = $this->freeName('damaged');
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
        return $kept;
    }

    /** Readable rows into a new file, the damaged one kept under another name. */
    private function rebuildFile(int $claim, string $summary): array
    {
        $new = $this->tempName();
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
            if (!$sound) {
                throw new \RuntimeException('the new file could not be completed');
            }
            $kept = $this->swap($new, $claim);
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
            // Of both files: the damaged one may be from before a column was added, which then keeps its default.
            $have    = self::columnsOf($old, $table);
            $columns = array_values(array_filter($new->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC),
                static fn (array $column): bool => in_array($column['name'], $have, true)));
            if ($columns === []) {
                $partly[] = $table;   // the table itself is not there
                continue;
            }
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
                    $whole = false;
                }
            }
            if (!$whole) {
                $partly[] = $table;
            }
        }
        return $rows . ' rows' . ($partly === [] ? '' : ' (' . implode(', ', $partly) . ' only in part)');
    }

    /** @return list<string> column names of a table; none = not there, or its definition can't be read */
    private static function columnsOf(PDO $pdo, string $table): array
    {
        try {
            return $pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_COLUMN, 1);
        } catch (PDOException $e) {
            if (!Sqlite::isCorrupt($e)) {
                throw $e;
            }
            return [];
        }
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

    // ── A repair put off ─────────────────────────────────────────────────

    /**
     * The note of a damaged file whose repair is still to come, while that
     * file is there: `next` (when), `paused` (since when nothing is written
     * because of it), `halted` (nothing is written until `next`: every
     * attempt failed), `failed` (that happened, and no repair since), `slow`
     * (writes went on after a claim, or network storage), `why`.
     */
    private static function postponed(string $file): ?array
    {
        $note = self::json(self::home($file) . '/hold/postponed.json');
        return $note !== [] && ($note['file'] ?? null) === Sqlite::identity($file) ? $note : null;
    }

    /** @return ?array the note, null = it could not be written */
    private function postpone(int $seconds, array $note, ?int $paused = null): ?array
    {
        $note = ['file' => Sqlite::identity($this->file), 'next' => time() + $seconds, 'paused' => $paused, 'halted' => false] + $note;
        return $this->write('hold/postponed', $note) ? $note : null;
    }

    private function settle(): void
    {
        @unlink($this->path('hold/postponed.json'));
    }

    /** No writes until every attempt so far is out of WINDOW, less than 24 hours from now. Returns the rest of the log line. */
    private function halt(array $note): string
    {
        $next = time() + max(60, max([0, ...$this->attempts()]) + self::WINDOW + 1 - $this->now());
        $this->scrubFile();   // nothing else would delete it in time
        $this->write('hold/postponed', ['file' => Sqlite::identity($this->file), 'next' => $next, 'paused' => null, 'halted' => true, 'failed' => true,
            'signature' => self::signature($this->file)] + $note);
        return ' No automatic repair succeeded: nothing is written to it until ' . date('Y-m-d H:i', $next) . ', then it is tried again.';
    }

    /** Whether a halted file is not the one that was given up any more. */
    private static function changedSince(array $note, string $file): bool
    {
        return !empty($note['halted']) && isset($note['signature']) && $note['signature'] !== self::signature($file);
    }

    /** Whether the time of a put-off repair has come. A time that can't be right (another clock) counts as come. */
    private static function ripe(array $note): bool
    {
        $wait = (int) ($note['next'] ?? 0) - time();
        return $wait <= 0 || $wait > self::WINDOW + 60 || (isset($note['paused']) && !self::pausing($note));
    }

    /** A pause ends by itself after STALE, whoever was to end it. */
    private static function pausing(array $note): bool
    {
        return isset($note['paused']) && abs(time() - (int) $note['paused']) < self::STALE;
    }

    private static function pausedNow(string $file): bool
    {
        return self::pausing(self::postponed($file) ?? []);
    }

    /**
     * Whether nothing was written for QUIET seconds, by the clock of the
     * storage (the claim was made there just now). A journal counts while it
     * is being written; one left by a dead process does not. Files are opened
     * first: network file systems look at the server's copy then. No
     * connection of this process may be open.
     */
    private function quiet(int $claim): bool
    {
        clearstatcache();
        $now = (int) @filemtime($this->path('hold/' . $claim)) ?: time();
        foreach (['', '-wal', '-journal'] as $suffix) {
            $fh = @fopen($this->file . $suffix, 'rb');
            if ($fh === false) {
                continue;
            }
            $written = (int) (fstat($fh)['mtime'] ?? 0);
            fclose($fh);
            if ($written > $now - min(self::QUIET, $this->pause)) {
                return false;
            }
        }
        return true;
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

    /**
     * The signature once the second of the last write is over, so that a
     * later write must change it. Null = written to all the time: a write in
     * the same second could go unnoticed.
     */
    private function settledSignature(): ?string
    {
        // By the clock of the storage: another one could be ahead of this machine's for good.
        $clock = $this->path('hold/clock');
        for ($i = 0; $i < 25; $i++) {
            @unlink($clock);
            $made = @touch($clock);   // new each time, so the storage sets its time
            clearstatcache();
            $now = $made ? (int) @filemtime($clock) : time();
            @unlink($clock);
            if (max((int) @filemtime($this->file), (int) @filemtime($this->file . '-wal')) < $now) {
                return self::signature($this->file);
            }
            usleep(50_000);
        }
        return null;
    }

    /** Copy the file (and its WAL) as `before-repair`. No connection of this process may be open. */
    private function copy(): string
    {
        $copy = $this->freeName('before-repair');
        try {
            $this->duplicate($copy);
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

    private function duplicate(string $copy): void
    {
        $size = (int) @filesize($this->file);
        $free = @disk_free_space(dirname($this->file));
        // The copy, and the journal of a REINDEX.
        if ($free !== false && $free < $size * 2 + 1024 * 1024) {
            throw new \RuntimeException('not enough disk space');
        }
        foreach (['', '-wal'] as $suffix) {
            $length = (int) @filesize($this->file . $suffix);
            if ($suffix !== '' && $length === 0) {
                continue;
            }
            if (!@copy($this->file . $suffix, $copy . $suffix) || filesize($copy . $suffix) < $length) {
                throw new \RuntimeException('writing a copy failed');
            }
            @chmod($copy . $suffix, (@fileperms($this->file) ?: 0664) & 0777);
        }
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
        foreach ($this->keepCopies ? [] : self::copies($this->file, 'before-repair') as $i => $copy) {
            if ($i >= self::KEEP_REPAIRED || self::copyTime($copy) < $this->now() - $this->copyDays * 86400) {
                self::unlinkDatabase($copy);
            }
        }
        foreach ($this->keepCopies ? [] : self::copies($this->file, 'damaged') as $i => $copy) {
            // With $scrub it holds visitor data, which has a retention period.
            if ($i >= self::KEEP_DAMAGED || ($this->scrub !== null && self::copyTime($copy) < $this->now() - $this->copyDays * 86400)) {
                self::unlinkDatabase($copy);
            }
        }
        $hold = $this->path('hold');
        if (!is_dir($hold)) {
            return;
        }
        if (is_file($hold . '/stopped.json') && self::stopped($this->file) === null) {
            @unlink($hold . '/stopped.json');   // about a file that has been repaired or replaced since
        }
        if (is_file($hold . '/postponed.json') && self::postponed($this->file) === null) {
            @unlink($hold . '/postponed.json');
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
