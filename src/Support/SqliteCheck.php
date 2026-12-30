<?php

declare(strict_types=1);

namespace Station0\Support;

use PDO;
use Throwable;

/**
 * Does SQLite's WAL journal work where the site keeps its stores, and does
 * the log show the errors of storage that breaks it? Behind
 * `console sqlite:check`.
 *
 * - wal: a store file in WAL is written by this process, read and written
 *   by a second PHP process while the first keeps it open, read again. A
 *   failure means WAL does not work here. A pass on one web node does not
 *   prove it works between several nodes sharing the storage — hence:
 * - storage: the file system the directory is on (Linux `/proc/mounts`);
 *   network / cluster file systems (NFS, SMB, Ceph…) are flagged.
 * - log: SQLite errors in `app.log` of the last days (locked, I/O,
 *   damaged file, masked rollback) — only those since the configured
 *   journal mode took effect (`Sqlite::switchedAt()`, or `--since`);
 *   older ones are only counted, as `before`.
 * - integrity: `PRAGMA integrity_check` of every database file, the account
 *   database included; also behind Settings → Databases. Only looks: the
 *   stores repair themselves (SqliteRepair), `db.sqlite` never is.
 * - stores: the journal mode each store file is in (its header), so a
 *   switch that has not happened yet (a WAL file still open somewhere) is
 *   seen.
 *
 * advice() turns the findings into suggested settings; none = all well.
 */
final class SqliteCheck
{
    /** File systems on which WAL's shared memory is not shared between hosts. */
    public const NETWORK_FS = ['nfs', 'nfs4', 'cifs', 'smb', 'smb2', 'smb3', 'smbfs', 'afs', 'ceph', 'glusterfs',
        'lustre', 'gpfs', '9p', 'ocfs2', 'gfs2', 'fuse.sshfs', 'fuse.glusterfs', 'fuse.cephfs', 'fuse.s3fs',
        'fuse.rclone', 'fuse.gcsfuse', 'beegfs', 'virtiofs', 'vboxsf', 'prl_fs'];

    /** Log message fragment ⇒ kind. */
    public const LOG_KINDS = [
        'database is locked'           => 'locked',
        'database table is locked'     => 'locked',
        'disk I/O error'               => 'io',
        'file is not a database'       => 'damaged',
        'database disk image is malformed' => 'damaged',
        'had damaged indexes'          => 'damaged',   // SqliteRepair, found by the daily check
        'is damaged beyond'            => 'damaged',
        'unable to open database file' => 'cantopen',
        'cannot rollback'              => 'rollback',
    ];

    /** The most of app.log read (its end). */
    private const LOG_TAIL = 8 * 1024 * 1024;

    /** $php default: find the CLI (`TaskLauncher::detectPhp()`). */
    public const DETECT_PHP = 'detect';

    private readonly ?string $phpOption;

    public function __construct(
        /** Where the stores live (writable/cache); its parent holds the others. */
        private readonly string $dir,
        /** Sqlite::options() of the site config. */
        private readonly array $options = [],
        private readonly ?string $logFile = null,
        /** PHP CLI for the second process; null = test with two connections of this process (not verified). */
        ?string $php = self::DETECT_PHP,
        private readonly string $mountsFile = '/proc/mounts',
        /** The account database (`paths.db`), opened read-only. */
        private readonly ?string $accounts = null,
        /** @var list<string> database files outside the store directories */
        private readonly array $others = [],
    ) {
        $this->phpOption = $php;
    }

    /** The PHP CLI for the second process, looked for on first use (Settings doesn't need it). */
    private function php(): ?string
    {
        return $this->phpOption === self::DETECT_PHP ? \Station0\Service\TaskLauncher::detectPhp() : $this->phpOption;
    }

    /** What a database file holds: accounts, data that exists nowhere else, or an index rebuilt from content. */
    public const ACCOUNTS = 'accounts';
    public const STORE    = 'store';
    public const INDEX    = 'index';
    private const INDEXES = ['search.sqlite', 'relations.sqlite'];
    /** integrity(): not looked at, the time was up. */
    public const SKIPPED = 'skipped';

    /** @return array<string, string> file ⇒ kind, the accounts first */
    public function databases(): array
    {
        $out = [];
        if ($this->accounts !== null && is_file($this->accounts)) {
            $out[$this->accounts] = self::ACCOUNTS;
        }
        $files = [];
        foreach ($this->storeDirs() as $dir) {
            array_push($files, ...(glob($dir . '/*.sqlite') ?: []));
        }
        $known = array_map(realpath(...), array_keys($out));
        foreach ([...$files, ...$this->others] as $file) {
            if (!is_file($file) || in_array(realpath($file), $known, true)) {
                continue;
            }
            $known[]    = realpath($file);
            $out[$file] = in_array(basename($file), self::INDEXES, true) ? self::INDEX : self::STORE;
        }
        return $out;
    }

    /**
     * Check every database. No further file is begun after $budget seconds
     * (a web request); it is SKIPPED then.
     *
     * @return list<array{name: string, kind: string, size: int, state: string, messages: list<string>, repair: array}>
     */
    public function integrity(?float $budget = null): array
    {
        $start = microtime(true);
        $out = [];
        foreach ($this->databases() as $file => $kind) {
            $check = $budget !== null && microtime(true) - $start > $budget
                ? ['state' => self::SKIPPED, 'messages' => []]
                : SqliteIntegrity::file($file, $kind === self::ACCOUNTS);
            $out[] = [
                'name'     => basename($file),
                'kind'     => $kind,
                'size'     => (int) @filesize($file),
                'state'    => $check['state'],
                'messages' => array_slice($check['messages'], 0, 5),
                'repair'   => SqliteRepair::status($file),
            ];
        }
        return $out;
    }

    /**
     * Two-process WAL test in $dir. `verified` = a second process took
     * part; a pass with two connections of one process proves nothing about
     * shared memory between processes (it passes on NFS too).
     *
     * @return array{ok: bool, verified: bool, processes: int, detail: string}
     */
    public function wal(): array
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        $file = $this->dir . '/.sqlite-check-' . bin2hex(random_bytes(4)) . '.sqlite';
        $processes = 1;
        $pdo = null;
        try {
            $pdo  = Sqlite::open($file, ['journal' => 'wal', 'busyMs' => 2000]);
            $mode = (string) $pdo->query('PRAGMA journal_mode')->fetchColumn();
            if ($mode !== 'wal') {
                return ['ok' => false, 'verified' => true, 'processes' => 1, 'detail' => "SQLite refused WAL here (journal_mode = {$mode})"];
            }
            $pdo->exec('CREATE TABLE t (a INTEGER)');
            $pdo->exec('INSERT INTO t VALUES (1)');
            // This connection stays open, so the file stays in WAL with its -shm.
            $other = $this->secondProcess($file);
            if ($other === null) {
                $b = Sqlite::open($file, ['journal' => 'wal', 'busyMs' => 2000]);
                $other = ['seen' => (int) $b->query('SELECT COUNT(*) FROM t')->fetchColumn()];
                $b->exec('INSERT INTO t VALUES (2)');
                unset($b);
            } else {
                $processes = 2;
            }
            if (isset($other['error'])) {
                return ['ok' => false, 'verified' => true, 'processes' => 2, 'detail' => 'second process: ' . $other['error']];
            }
            if (($other['seen'] ?? null) !== 1) {
                return ['ok' => false, 'verified' => true, 'processes' => $processes, 'detail' => 'the other connection did not see the first write'];
            }
            $seen = (int) $pdo->query('SELECT COUNT(*) FROM t')->fetchColumn();
            if ($seen !== 2) {
                return ['ok' => false, 'verified' => true, 'processes' => $processes, 'detail' => 'the first connection did not see the other write'];
            }
            return ['ok' => true, 'verified' => $processes === 2, 'processes' => $processes, 'detail' => $processes === 2
                ? 'two processes wrote and read the same WAL file'
                : 'only two connections of one process (no PHP CLI for a second process) — that passes on network storage too'];
        } catch (Throwable $e) {
            return ['ok' => false, 'verified' => true, 'processes' => $processes, 'detail' => $e->getMessage()];
        } finally {
            $pdo = null;
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
    }

    /**
     * The second process: read the row, add one. Null when it cannot be
     * started (no proc_open, no CLI binary).
     *
     * @return array{seen?: int, error?: string}|null
     */
    private function secondProcess(string $file): ?array
    {
        $php = $this->php();
        if ($php === null || $php === '' || !function_exists('proc_open') || !is_executable($php)) {
            return null;
        }
        $code = '$f = $argv[1]; try {'
            . ' $p = new PDO("sqlite:" . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
            . ' $p->exec("PRAGMA busy_timeout = 2000");'
            . ' $seen = (int) $p->query("SELECT COUNT(*) FROM t")->fetchColumn();'
            . ' $p->exec("INSERT INTO t VALUES (2)");'
            . ' echo json_encode(["seen" => $seen]);'
            . ' } catch (Throwable $e) { echo json_encode(["error" => $e->getMessage()]); }';
        $proc = @proc_open([$php, '-r', $code, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        $out = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $data = json_decode(trim($out), true);
        // No JSON = the binary did not run the code (not a CLI, no pdo_sqlite): no second process.
        return is_array($data) ? $data : null;
    }

    /**
     * The file system $dir is on (Linux), null elsewhere.
     *
     * @return array{fs: ?string, mount: ?string, network: bool}
     */
    public function storage(): array
    {
        return self::mountOf($this->dir, $this->mountsFile);
    }

    /** storage() of any directory. */
    public static function mountOf(string $dir, string $mountsFile = '/proc/mounts'): array
    {
        $none = ['fs' => null, 'mount' => null, 'network' => false];
        $lines = @file($mountsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $path = realpath($dir) ?: $dir;
        if (!is_array($lines)) {
            return $none;
        }
        $best = null;
        foreach ($lines as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) < 3) {
                continue;
            }
            // /proc/mounts escapes spaces etc. as octal (\040).
            $mount = (string) preg_replace_callback('/\\\\([0-7]{3})/', fn (array $m): string => chr((int) octdec($m[1])), $parts[1]);
            $prefix = rtrim($mount, '/') . '/';
            if (($path === $mount || str_starts_with($path . '/', $prefix)) && ($best === null || strlen($mount) >= strlen($best['mount']))) {
                $best = ['fs' => strtolower($parts[2]), 'mount' => $mount];
            }
        }
        if ($best === null) {
            return $none;
        }
        return $best + ['network' => in_array($best['fs'], self::NETWORK_FS, true) || str_starts_with($best['fs'], 'nfs')];
    }

    /**
     * SQLite errors in app.log since $days days ago. With $from (a
     * timestamp, e.g. the journal switch) only later errors are counted in
     * total / kinds; earlier ones in the window only in `before`.
     *
     * @return array{total: int, kinds: array<string, int>, since: string, from: ?int, before: int, last: ?string}
     */
    public function log(int $days = 7, ?int $now = null, ?int $from = null): array
    {
        $since = date('Y-m-d', ($now ?? time()) - max(0, $days) * 86400);
        $out   = ['total' => 0, 'kinds' => [], 'since' => $since, 'from' => $from, 'before' => 0, 'last' => null];
        if ($this->logFile === null || !is_file($this->logFile)) {
            return $out;
        }
        $size = (int) filesize($this->logFile);
        $fh = @fopen($this->logFile, 'r');
        if ($fh === false) {
            return $out;
        }
        if ($size > self::LOG_TAIL) {
            fseek($fh, $size - self::LOG_TAIL);
            fgets($fh);   // a cut line
        }
        while (($line = fgets($fh)) !== false) {
            // Monolog: "[2026-12-16T10:00:00.000000+01:00] station0.WARNING: …"
            if (!preg_match('/^\[(\d{4}-\d{2}-\d{2})/', $line, $m) || $m[1] < $since) {
                continue;
            }
            foreach (self::LOG_KINDS as $needle => $kind) {
                if (stripos($line, $needle) !== false) {
                    if ($from !== null && self::lineTime($line) < $from) {
                        $out['before']++;
                        break;
                    }
                    $out['kinds'][$kind] = ($out['kinds'][$kind] ?? 0) + 1;
                    $out['total']++;
                    $out['last'] = substr($line, 1, 19);
                    break;
                }
            }
        }
        fclose($fh);
        return $out;
    }

    /** The time of a Monolog line ("[2026-12-16T10:00:00.000000+01:00] …"); 0 when unreadable. */
    private static function lineTime(string $line): int
    {
        if (!preg_match('/^\[([^\]]+)\]/', $line, $m)) {
            return 0;
        }
        try {
            return (new \DateTimeImmutable($m[1]))->getTimestamp();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * The directories holding stores: writable/cache and writable/.
     *
     * @return list<string>
     */
    private function storeDirs(): array
    {
        return array_values(array_unique([$this->dir, dirname($this->dir)]));
    }

    /**
     * The journal mode of each store file (`*.sqlite` in the store
     * directories, not the account database `db.sqlite`), from the file
     * header: `wal` or `rollback` (delete / truncate / persist).
     *
     * @return array<string, string> file name ⇒ mode
     */
    public function stores(): array
    {
        $out = [];
        foreach ($this->storeDirs() as $dir) {
            foreach (glob($dir . '/*.sqlite') ?: [] as $file) {
                if (basename($file) === 'db.sqlite') {
                    continue;
                }
                $head = (string) @file_get_contents($file, false, null, 0, 20);
                if (strlen($head) < 20 || !str_starts_with($head, "SQLite format 3\0")) {
                    continue;
                }
                $out[basename($file)] = ord($head[18]) === 2 ? 'wal' : 'rollback';
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * When the configured journal mode took effect: the latest switch to it
     * noted by `Sqlite::open()` in a store directory, or null (never
     * switched — the files were created in it — or the note is gone).
     *
     * @return array{journal: string, from: string, at: int}|null
     */
    public function switched(): ?array
    {
        $journal = $this->journal();
        $best = null;
        foreach ($this->storeDirs() as $dir) {
            $s = Sqlite::switchedAt($dir);
            if ($s !== null && $s['journal'] === $journal && ($best === null || $s['at'] > $best['at'])) {
                $best = $s;
            }
        }
        return $best;
    }

    private function journal(): string
    {
        return ($this->options['journal'] ?? 'wal') ?: 'wal';
    }

    /**
     * Everything at once plus the advice.
     *
     * $since (a timestamp) overrides the noted switch as the start of the
     * errors judged. `pending` = the configuration is out of WAL but a
     * store file still is in it (the switch waits for a quiet moment).
     *
     * @return array{journal: string, busyMs: ?int, wal: array, storage: array, stores: array, switched: ?array, pending: bool, log: array, integrity: list<array>, advice: list<string>}
     */
    public function run(int $days = 7, ?int $now = null, ?int $since = null): array
    {
        $journal  = $this->journal();
        $stores   = $this->stores();
        $switched = $this->switched();
        $result = [
            'journal'  => $journal,
            'busyMs'   => $this->options['busyMs'] ?? null,
            'wal'      => $this->wal(),
            'storage'  => $this->storage(),
            'stores'   => $stores,
            'switched' => $switched,
            'pending'  => $journal !== 'wal' && in_array('wal', $stores, true),
            'log'      => $this->log($days, $now, $since ?? $switched['at'] ?? null),
            'integrity' => $this->integrity(),
        ];
        $result['advice'] = self::advice($result);
        return $result;
    }

    /**
     * Suggestions (codes) from run()'s findings; empty = nothing to change.
     * `journal-delete` (WAL fails, network storage, or storage errors in the
     * log while in WAL), `busy-ms` (lock errors although not in WAL),
     * `ask-host` (errors not explained by the journal mode). The log counts
     * only errors since the current mode took effect (run()); while a
     * switch out of WAL is `pending`, its errors still belong to WAL and
     * suggest nothing. From the integrity check: `accounts-indexes` /
     * `accounts-damaged` (`db.sqlite`), `store-damaged`,
     * `store-kept` (its automatic repair did not help), `store-failed` (no
     * attempt got through, there will be more), `index-damaged`,
     * `check-again` (a file could not be checked).
     *
     * @return list<string>
     */
    public static function advice(array $r): array
    {
        $wal    = ($r['journal'] ?? 'wal') === 'wal';
        $kinds  = (array) ($r['log']['kinds'] ?? []);
        $errors = (int) ($r['log']['total'] ?? 0);
        $out = [];
        if ($wal && (!($r['wal']['ok'] ?? true) || ($r['storage']['network'] ?? false) || $errors > 0)) {
            $out[] = 'journal-delete';
        }
        $judged = !$wal && !($r['pending'] ?? false);
        if ($judged && ($kinds['locked'] ?? 0) > 0) {
            $out[] = 'busy-ms';
        }
        if ($judged && (($kinds['io'] ?? 0) > 0 || ($kinds['damaged'] ?? 0) > 0)) {
            $out[] = 'ask-host';
        }
        foreach ((array) ($r['integrity'] ?? []) as $db) {
            $damaged = in_array($db['state'], [SqliteIntegrity::INDEXES, SqliteIntegrity::DAMAGED], true);
            if ($damaged) {
                $out[] = match ($db['kind']) {
                    self::ACCOUNTS => $db['state'] === SqliteIntegrity::INDEXES ? 'accounts-indexes' : 'accounts-damaged',
                    self::INDEX    => 'index-damaged',
                    default        => match (true) {
                        $db['repair']['result'] === SqliteRepair::KEPT => 'store-kept',
                        $db['repair']['failed'] ?? false               => 'store-failed',
                        default                                        => 'store-damaged',
                    },
                };
            } elseif ($db['state'] !== SqliteIntegrity::OK) {
                $out[] = 'check-again';
            }
        }
        return array_values(array_unique($out));
    }
}
