<?php

declare(strict_types=1);

namespace Station0\Service;

/**
 * A short record of admin page moves and renames (`writable/page-moves.json`),
 * so a save posted to a page's old address — an editor had the form open
 * while someone moved or renamed the page — can say where it went instead of
 * answering 404 (`PageController::update()`).
 *
 * Entries `{f: from, t: to, at: unix time}`, oldest first; the newest
 * {@see KEEP} within {@see MAX_AGE} are kept. Folder paths (`Page::$urlPath`),
 * the same in every language. Written under an exclusive lock, tmp + rename;
 * a broken or unreadable file reads as empty — the record is a convenience,
 * never a reason for a save to fail.
 */
final class PageMoves
{
    public const FILE    = 'page-moves.json';
    public const KEEP    = 200;
    public const MAX_AGE = 30 * 86400;
    /** Hops followed through chained moves (a → b, later b → c). */
    private const MAX_HOPS = 10;

    /** @param (\Closure(): int)|null $clock */
    public function __construct(
        private readonly string $file,
        private readonly ?\Closure $clock = null,
    ) {}

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    /** Note that the page at $from (and its subtree) is now at $to. */
    public function record(string $from, string $to): void
    {
        $from = self::normalize($from);
        $to   = self::normalize($to);
        if ($from === $to || $from === '/') {
            return;
        }
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false) {
            return;
        }
        try {
            flock($lock, LOCK_EX);
            $now     = $this->now();
            $entries = array_values(array_filter(
                $this->entries(),
                fn (array $e): bool => $e['at'] > $now - self::MAX_AGE,
            ));
            $entries[] = ['f' => $from, 't' => $to, 'at' => $now];
            $entries   = array_slice($entries, -self::KEEP);
            $tmp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
                @rename($tmp, $this->file);
            }
            @unlink($tmp);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Where the page last known at $path went: the newest move of the path or
     * of an ancestor (its subtree travelled with it), followed through later
     * moves of the result. Null when nothing recorded moves it. The caller
     * checks that a page exists there.
     */
    public function resolve(string $path): ?string
    {
        $path    = self::normalize($path);
        $entries = $this->entries();
        $since   = PHP_INT_MIN;
        $moved   = false;
        $now     = $this->now();
        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $hit = null;
            foreach ($entries as $e) {
                if ($e['at'] < $since || $e['at'] <= $now - self::MAX_AGE) {
                    continue;
                }
                if ($e['f'] === $path || str_starts_with($path, $e['f'] . '/')) {
                    $hit = $e;   // oldest first ⇒ the last match is the newest
                }
            }
            if ($hit === null) {
                break;
            }
            $path  = $hit['t'] . substr($path, strlen($hit['f']));
            $path  = self::normalize($path);
            $since = $hit['at'];
            $moved = true;
            // Later moves only: an entry at the same second may follow it,
            // the one just used never again.
            $entries = array_values(array_filter($entries, static fn (array $e): bool => $e !== $hit));
        }
        return $moved ? $path : null;
    }

    /** @return list<array{f: string, t: string, at: int}> */
    private function entries(): array
    {
        $raw = is_file($this->file) ? @file_get_contents($this->file) : false;
        $list = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $e) {
            if (is_array($e) && is_string($e['f'] ?? null) && is_string($e['t'] ?? null) && is_int($e['at'] ?? null)) {
                $out[] = ['f' => $e['f'], 't' => $e['t'], 'at' => $e['at']];
            }
        }
        return $out;
    }

    private static function normalize(string $path): string
    {
        $path = '/' . trim($path, '/');
        return $path;
    }
}
