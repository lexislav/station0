<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Log\LoggerInterface;
use Station0\Support\AtomicFile;
use Station0\Support\FrontMatter;
use Station0\Support\Fs;

/**
 * Previous versions of pages and collection items (0.61, config `history`).
 *
 * The repositories call it around every write: snapshot() reads the file
 * about to be replaced, saved() archives it once the new one is in place —
 * and only when the text changed (TextState). A failure here never touches
 * the content: the save stands, `app.log` gets a warning.
 *
 * Storage: `writable/history/`, a mirror of the content tree —
 *
 *   history/pages/about/.v/_.20261223101500123-1f3a….txt    default language
 *   history/pages/about/.v/en.20261223101500123-9b0c….txt   translation
 *   history/pages/about/.v/_.head                           who saved the live file, when
 *   history/collections/banners/sale/.v/…
 *
 * so a renamed or moved page takes its history (and its sub-pages') along
 * with one folder rename. A version = one line of JSON (`at`, `by`,
 * `action`: the save that made that state) + the exact bytes of the file.
 */
final class ContentHistory
{
    public const DIR          = 'history';
    public const DEFAULT_KEEP = 20;
    public const MAX_KEEP     = 500;

    /** How a state came to be. '' = before the history knew the file. */
    public const SAVE     = 'save';
    public const RESTORE  = 'restore';
    public const REVISION = 'revision';
    /** Written without a signed-in user: a task, an import, the console. */
    public const SCRIPT   = 'script';
    /** The file differs from the last one saved here: hand edit, deploy, history was off. */
    public const OUTSIDE  = 'outside';

    /** Per-entry folder; no slug starts with a dot. */
    private const VERSIONS = '.v';
    private const ID       = '\d{17}-[0-9a-f]{16}';

    private string $action = self::SAVE;
    private bool $warned   = false;

    /**
     * @param int $keep versions kept per entry and language; 0 = off
     * @param (\Closure(): ?int)|null $user id of the signed-in admin user, null = none
     */
    public function __construct(
        private readonly string $dir,
        private readonly string $pagesDir,
        private readonly string $collectionsDir,
        private readonly int $keep = self::DEFAULT_KEEP,
        private readonly ?\Closure $user = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * Config `history`: absent / true = the default depth, false / 0 = off,
     * a number = the depth, or `['keep' => …]`.
     */
    public static function keepFrom(mixed $config): int
    {
        if (is_array($config)) {
            $config = $config['keep'] ?? true;
        }
        if (is_string($config) && !is_numeric(trim($config))) {
            $config = trim($config) === '' ? null : filter_var($config, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }
        if ($config === null || $config === true) {
            return self::DEFAULT_KEEP;
        }
        return max(0, min(self::MAX_KEEP, (int) $config));
    }

    public function enabled(): bool
    {
        return $this->keep > 0;
    }

    public function keep(): int
    {
        return $this->keep;
    }

    /** Run $fn with its saves recorded as $action (RESTORE, REVISION). */
    public function during(string $action, \Closure $fn): mixed
    {
        $previous = $this->action;
        $this->action = $action;
        try {
            return $fn();
        } finally {
            $this->action = $previous;
        }
    }

    // ─────────────────── Recording ───────────────────

    /**
     * $file as it is before a write or delete: its bytes and mtime; null when
     * there is none (or the history is off).
     *
     * @return array{raw: ?string, mtime: int}|null raw null = it can't be read
     */
    public function snapshot(string $file): ?array
    {
        if (!$this->enabled() || !is_file($file)) {
            return null;
        }
        $mtime = (int) @filemtime($file);
        $raw   = @file_get_contents($file);
        return ['raw' => $raw === false ? null : $raw, 'mtime' => $mtime];
    }

    /**
     * $contentFile (the entry's default-language file) was written in $lang
     * ('' = default): $before was replaced by $after; $after null = deleted.
     *
     * @param array{raw: ?string, mtime: int}|null $before snapshot() taken before the write
     * @param \Closure(string, string): bool $same whether two raw files say the same
     */
    public function saved(string $contentFile, string $lang, ?array $before, ?string $after, \Closure $same): void
    {
        if (!$this->enabled()) {
            return;
        }
        $this->guard(function () use ($contentFile, $lang, $before, $after, $same): void {
            $dir = $this->versionsDir(dirname($contentFile));
            if ($dir === null) {
                return;
            }
            if ($before !== null && $before['raw'] === null) {
                throw new \RuntimeException('the replaced file could not be read.');
            }
            if ($before === null && $lang === '' && is_dir($dir)) {
                // A new entry where another one was removed by hand: not its past.
                Fs::removeTree($dir);
            }
            $state = $before !== null ? $this->stateOf($dir, $lang, $before) : null;
            if ($before !== null && $state !== null && ($after === null || ($before['raw'] !== $after && !$same($before['raw'], $after)))) {
                $this->archive($dir, $lang, $before['raw'], $state);
                $state = null;
            }
            $head = $dir . '/' . self::key($lang) . '.head';
            if ($after === null) {
                @unlink($head);
                return;
            }
            // Nothing changed: the text is still the one of the earlier save.
            if ($state === null) {
                $by    = $this->user !== null ? ($this->user)() : null;
                $state = [
                    'at'     => time(),
                    'by'     => $by,
                    'action' => $by === null && $this->action === self::SAVE ? self::SCRIPT : $this->action,
                ];
            }
            AtomicFile::write($head, self::json(['hash' => self::hash($after)] + $state));
        }, $contentFile);
    }

    /** A page or item folder was renamed / moved: its history and that of everything below goes along. */
    public function moved(string $oldDir, string $newDir): void
    {
        $this->guard(function () use ($oldDir, $newDir): void {
            [$from, $to] = [$this->treeDir($oldDir), $this->treeDir($newDir)];
            if ($from === null || $to === null) {
                return;
            }
            // The same folder in another case (About → about) on a case-insensitive disk is no leftover.
            if (is_dir($to) && !(is_dir($from) && fileinode($from) === fileinode($to))) {
                Fs::removeTree($to);   // left by an entry removed by hand
            }
            if (!is_dir($from)) {
                return;
            }
            if (!is_dir(dirname($to))) {
                @mkdir(dirname($to), 0775, true);
            }
            if (!@rename($from, $to)) {
                throw new \RuntimeException('the versions could not be moved.');
            }
        }, $newDir);
    }

    /** The entry in $contentDir was deleted; $subtree: with everything below it. */
    public function deleted(string $contentDir, bool $subtree = true): void
    {
        $this->guard(function () use ($contentDir, $subtree): void {
            $dir = $subtree ? $this->treeDir($contentDir) : $this->versionsDir($contentDir);
            if ($dir !== null && is_dir($dir) && !Fs::removeTree($dir)) {
                throw new \RuntimeException('the versions could not be deleted.');
            }
        }, $contentDir);
    }

    // ─────────────────── Reading ───────────────────

    /**
     * Stored versions of an entry in one language, newest first (at most the
     * configured depth).
     *
     * @return list<array{id: string, hash: string, at: int, by: ?int, action: string}>
     */
    public function versions(string $contentFile, string $lang = ''): array
    {
        $dir = $this->enabled() ? $this->versionsDir(dirname($contentFile)) : null;
        $out = [];
        foreach ($dir !== null ? array_slice($this->ids($dir, $lang), 0, $this->keep) : [] as $id) {
            $line = self::headerOf($this->file($dir, $lang, $id));
            if ($line !== null) {
                $out[] = ['id' => $id, 'hash' => substr($id, -16)] + $line;
            }
        }
        return $out;
    }

    public function count(string $contentFile, string $lang = ''): int
    {
        $dir = $this->enabled() ? $this->versionsDir(dirname($contentFile)) : null;
        return $dir === null ? 0 : min($this->keep, count($this->ids($dir, $lang)));
    }

    /**
     * One stored version, parsed; null when there is no such one.
     *
     * @return array{id: string, hash: string, at: int, by: ?int, action: string, raw: string, meta: array<string, mixed>, body: string}|null
     */
    public function version(string $contentFile, string $lang, string $id): ?array
    {
        foreach ($this->versions($contentFile, $lang) as $version) {
            if ($version['id'] !== $id) {
                continue;
            }
            $raw = @file_get_contents($this->file((string) $this->versionsDir(dirname($contentFile)), $lang, $id));
            $eol = $raw !== false ? strpos($raw, "\n") : false;
            if ($raw === false || $eol === false) {
                return null;
            }
            $raw = substr($raw, $eol + 1);
            // Cut short or edited by hand: not the state it claims to be.
            if (self::hash($raw) !== $version['hash']) {
                return null;
            }
            [$meta, $body] = FrontMatter::parse($raw);
            return $version + ['raw' => $raw, 'meta' => $meta, 'body' => $body];
        }
        return null;
    }

    /** The newest version whose file had the ContentVersion $hash (an edit form's `base_version`). */
    public function versionByHash(string $contentFile, string $lang, string $hash): ?array
    {
        foreach ($this->versions($contentFile, $lang) as $version) {
            if ($version['hash'] === $hash) {
                return $this->version($contentFile, $lang, $version['id']);
            }
        }
        return null;
    }

    /**
     * Who made the live $file ($contentFile or its translation) what it is.
     *
     * @return array{at: int, by: ?int, action: string}|null null when there is no such file
     */
    public function live(string $contentFile, string $lang, string $file): ?array
    {
        $dir = $this->versionsDir(dirname($contentFile));
        $now = $this->snapshot($file);
        return $dir === null || $now === null || $now['raw'] === null ? null : $this->stateOf($dir, $lang, $now);
    }

    // ─────────────────── Files ───────────────────

    /** @param array{at: int, by: ?int, action: string} $state */
    private function archive(string $dir, string $lang, string $raw, array $state): void
    {
        $ids  = $this->ids($dir, $lang);
        $hash = self::hash($raw);
        if ($ids !== [] && str_ends_with($ids[0], '-' . $hash)) {
            return;
        }
        // Milliseconds; always after the newest one, also when the clock went back.
        $stamp = (int) (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('YmdHisv');
        if ($ids !== []) {
            $stamp = max($stamp, (int) substr($ids[0], 0, 17) + 1);
        }
        $id = $stamp . '-' . $hash;
        AtomicFile::write($this->file($dir, $lang, $id), self::json($state) . "\n" . $raw);
        foreach (array_slice([$id, ...$ids], $this->keep) as $old) {
            @unlink($this->file($dir, $lang, $old));
        }
    }

    /**
     * When and by whom the text in $now was saved: the head file when it is
     * about these bytes.
     *
     * @param array{raw: string, mtime: int} $now
     * @return array{at: int, by: ?int, action: string}
     */
    private function stateOf(string $dir, string $lang, array $now): array
    {
        $raw  = @file_get_contents($dir . '/' . self::key($lang) . '.head');
        $head = $raw !== false ? json_decode($raw, true) : null;
        if (is_array($head) && ($head['hash'] ?? null) === self::hash($now['raw'])) {
            return self::state($head);
        }
        return ['at' => $now['mtime'], 'by' => null, 'action' => is_array($head) ? self::OUTSIDE : ''];
    }

    /** @return list<string> version ids, newest first */
    private function ids(string $dir, string $lang): array
    {
        $ids = [];
        foreach (is_dir($dir) ? (@scandir($dir) ?: []) : [] as $name) {
            if (preg_match('/^' . preg_quote(self::key($lang), '/') . '\.(' . self::ID . ')\.txt$/D', $name, $m)) {
                $ids[] = $m[1];
            }
        }
        rsort($ids, SORT_STRING);
        return $ids;
    }

    private function file(string $dir, string $lang, string $id): string
    {
        return $dir . '/' . self::key($lang) . '.' . $id . '.txt';
    }

    /** @return array{at: int, by: ?int, action: string}|null */
    private static function headerOf(string $file): ?array
    {
        $fh   = @fopen($file, 'rb');
        $line = $fh !== false ? fgets($fh, 4096) : false;
        if ($fh !== false) {
            fclose($fh);
        }
        $data = $line !== false ? json_decode($line, true) : null;
        return is_array($data) ? self::state($data) : null;
    }

    /** @return array{at: int, by: ?int, action: string} */
    private static function state(array $data): array
    {
        return [
            'at'     => (int) ($data['at'] ?? 0),
            'by'     => is_int($data['by'] ?? null) && $data['by'] > 0 ? $data['by'] : null,
            'action' => is_string($data['action'] ?? null) ? $data['action'] : '',
        ];
    }

    private static function key(string $lang): string
    {
        return $lang === '' ? '_' : (string) preg_replace('/[^A-Za-z0-9-]/', '', $lang);
    }

    /** As ContentVersion::of() of the file. */
    private static function hash(string $raw): string
    {
        return substr(sha1($raw), 0, 16);
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    private function versionsDir(string $contentDir): ?string
    {
        $tree = $this->treeDir($contentDir);
        return $tree === null ? null : $tree . '/' . self::VERSIONS;
    }

    /** Where the history of a content folder and everything below it is; null outside the content. */
    private function treeDir(string $contentDir): ?string
    {
        $contentDir = rtrim($contentDir, '/');
        foreach (['pages' => $this->pagesDir, 'collections' => $this->collectionsDir] as $kind => $root) {
            $root = rtrim($root, '/');
            if ($contentDir === $root || str_starts_with($contentDir, $root . '/')) {
                $rel = substr($contentDir, strlen($root));
                return str_contains($rel . '/', '/../') ? null : $this->dir . '/' . $kind . $rel;
            }
        }
        return null;
    }

    /** The history must never fail a save: any error is one warning per request. */
    private function guard(\Closure $fn, string $what): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if (!$this->warned) {
                $this->warned = true;
                $this->logger?->warning('Content history of ' . basename(dirname($what)) . '/' . basename($what) . ' not kept: ' . $e->getMessage());
            }
        }
    }
}
