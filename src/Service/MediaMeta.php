<?php

declare(strict_types=1);

namespace Station0\Service;

use Symfony\Component\Yaml\Yaml;

/**
 * Per-file image defaults (0.49): alt text, title, caption and copyright of a
 * file, kept in one `_media.yaml` next to it (page folder, collection item
 * folder), keyed by file name.
 *
 * ```yaml
 * team.jpg:
 *   alt: { cs: Tým ve studiu, en: The team in the studio }
 *   title: Tým
 *   copyright: Foto Jan Novák
 * ```
 *
 * A plain string applies to every language; a map holds one value per
 * language code (no fallback to another language — an English page never
 * gets Czech alt text). `copyright` is one value for every language.
 *
 * The fields next to an image field stay the source of truth: the admin fills
 * empty ones from these defaults when a file is picked or uploaded, and
 * templates opt in to them with `image_meta()` / `|image_meta` for empty
 * values. The file travels with its folder (rename / move / delete), is never
 * served by `/media` (not an asset extension) and is not listed among the
 * page's files.
 */
final class MediaMeta
{
    public const FILE   = '_media.yaml';
    public const KEYS   = ['alt', 'title', 'caption', 'copyright'];
    /** One value for every language. */
    public const SHARED = ['copyright'];
    /** Longest stored value (characters). */
    public const MAX_LENGTH = 1000;

    /** @var array<string, array{0: int, 1: array<string, mixed>}> dir => [mtime, parsed] */
    private array $memo = [];

    public function __construct(
        private readonly MediaService $media,
        private readonly ?Languages $languages = null,
        private readonly ?\Psr\Log\LoggerInterface $logger = null,
    ) {}

    /** @var array<string, true> broken files warned about (once each) */
    private array $warned = [];

    /**
     * Folder + file name of a stored `/media/…` URL (query ignored), or null
     * when it is not one of ours / the file is missing.
     *
     * @return array{dir: string, file: string}|null
     */
    public function locate(?string $url): ?array
    {
        $path = (string) parse_url((string) $url, PHP_URL_PATH);
        if (!str_starts_with($path, '/media/')) {
            return null;
        }
        $asset = $this->media->resolveAsset(rawurldecode(substr($path, strlen('/media/'))));
        if ($asset === null) {
            return null;
        }
        return ['dir' => dirname($asset['path']), 'file' => basename($asset['path'])];
    }

    /**
     * Defaults of a file in one language ('' = the current one), every key
     * present ('' when not set).
     *
     * @return array{alt: string, title: string, caption: string, copyright: string}
     */
    public function forUrl(?string $url, string $lang = ''): array
    {
        $at = $this->locate($url);
        return $at === null ? self::blank() : $this->forFile($at['dir'], $at['file'], $lang);
    }

    /** @return array{alt: string, title: string, caption: string, copyright: string} */
    public function forFile(string $dir, string $file, string $lang = ''): array
    {
        $lang  = $lang !== '' ? $lang : $this->currentLanguage();
        $entry = $this->read($dir)[$file] ?? [];
        $out   = self::blank();
        foreach (self::KEYS as $key) {
            $out[$key] = self::pick($entry[$key] ?? null, $lang);
        }
        return $out;
    }

    /**
     * Every stored value of a file as the admin editor shows it: per key a
     * map language => value (a plain string under each language).
     *
     * @return array<string, array<string, string>>
     */
    public function allLanguages(string $dir, string $file): array
    {
        $entry = $this->read($dir)[$file] ?? [];
        $codes = $this->codes();
        $out   = [];
        foreach (self::KEYS as $key) {
            $out[$key] = [];
            foreach ($codes as $code) {
                $out[$key][$code] = self::pick($entry[$key] ?? null, $code);
            }
        }
        return $out;
    }

    /**
     * Store the defaults of one file in one language ('' = the default
     * language). Keys not in `$values` are left alone, an empty value removes
     * it (in that language), an entry with nothing left is dropped, a file
     * with no entries removed.
     *
     * @param array<string, mixed> $values
     */
    public function save(string $dir, string $file, array $values, string $lang = ''): void
    {
        if ($file === '' || str_contains($file, '/') || str_starts_with($file, '.') || $file === self::FILE) {
            throw new \InvalidArgumentException('Invalid file name.');
        }
        $multi = $this->multilingual();
        $lang  = $multi ? ($lang !== '' && in_array($lang, $this->codes(), true) ? $lang : $this->defaultLanguage()) : '';

        $this->locked($dir, function (array $data) use ($file, $values, $lang, $multi): array {
            $entry = is_array($data[$file] ?? null) ? $data[$file] : [];
            foreach (self::KEYS as $key) {
                if (!array_key_exists($key, $values)) {
                    continue;
                }
                $value = self::clean($values[$key]);
                if (!$multi || in_array($key, self::SHARED, true)) {
                    // One value: a map left from a multilingual setup keeps
                    // its language values only while nothing is typed here.
                    if ($value === '') {
                        unset($entry[$key]);
                    } else {
                        $entry[$key] = $value;
                    }
                    continue;
                }
                $current = $entry[$key] ?? null;
                if (is_string($current) || is_scalar($current)) {
                    // A plain value (every language) becomes the default
                    // language's once a single language is written.
                    $current = ((string) $current) === '' ? [] : [$this->defaultLanguage() => (string) $current];
                }
                $map = is_array($current) ? array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $current) : [];
                if ($value === '') {
                    unset($map[$lang]);
                } else {
                    $map[$lang] = $value;
                }
                $map = array_filter($map, fn (string $v): bool => $v !== '');
                if ($map === []) {
                    unset($entry[$key]);
                } else {
                    $entry[$key] = $map;
                }
            }
            // Keys in a fixed order (alt, title, caption, copyright), others after.
            $entry = array_merge(array_intersect_key(array_flip(self::KEYS), $entry), $entry);
            if ($entry === []) {
                unset($data[$file]);
            } else {
                $data[$file] = $entry;
            }
            return $data;
        });
    }

    /** Drop a file's entry (file deleted). */
    public function forget(string $dir, string $file): void
    {
        if (!is_file($dir . '/' . self::FILE)) {
            return;
        }
        $this->locked($dir, function (array $data) use ($file): array {
            unset($data[$file]);
            return $data;
        });
    }

    /** Move a file's entry to its new name (file renamed). */
    public function rename(string $dir, string $from, string $to): void
    {
        if ($from === $to || !is_file($dir . '/' . self::FILE)) {
            return;
        }
        $this->locked($dir, function (array $data) use ($from, $to): array {
            if (isset($data[$from])) {
                $data[$to] = $data[$from];
                unset($data[$from]);
            }
            return $data;
        });
    }

    /**
     * Per-usage values over the defaults: each key of `$own` that is not
     * empty wins (`image_meta(img.src, img)`).
     *
     * @param array<string, mixed> $own
     * @return array{alt: string, title: string, caption: string, copyright: string}
     */
    public static function merge(array $defaults, array $own): array
    {
        $out = self::blank();
        foreach (self::KEYS as $key) {
            $mine      = $own[$key] ?? null;
            $mine      = is_scalar($mine) || $mine instanceof \Stringable ? trim((string) $mine) : '';
            $out[$key] = $mine !== '' ? $mine : (string) ($defaults[$key] ?? '');
        }
        return $out;
    }

    /** @return array{alt: string, title: string, caption: string, copyright: string} */
    public static function blank(): array
    {
        return ['alt' => '', 'title' => '', 'caption' => '', 'copyright' => ''];
    }

    /** @return list<string> language codes ([''] on a single-language site) */
    public function codes(): array
    {
        return $this->multilingual() ? $this->languages->codes() : [''];
    }

    public function multilingual(): bool
    {
        return $this->languages !== null && $this->languages->enabled();
    }

    // ─── Storage ───

    /** @return array<string, array<string, mixed>> file => entry */
    public function read(string $dir): array
    {
        $path  = $dir . '/' . self::FILE;
        clearstatcache(true, $path);
        $mtime = is_file($path) ? (int) filemtime($path) : 0;
        if ($mtime === 0) {
            unset($this->memo[$dir]);
            return [];
        }
        if (isset($this->memo[$dir]) && $this->memo[$dir][0] === $mtime) {
            return $this->memo[$dir][1];
        }
        $data = $this->parse((string) @file_get_contents($path), $path);
        $this->memo[$dir] = [$mtime, $data];
        return $data;
    }

    /** @return array<string, array<string, mixed>> */
    private function parse(string $yaml, string $path): array
    {
        try {
            $data = $yaml === '' ? [] : Yaml::parse($yaml);
        } catch (\Throwable $e) {
            if (!isset($this->warned[$path])) {
                $this->warned[$path] = true;
                $this->logger?->warning($path . ' is not valid YAML — image defaults ignored', ['error' => $e->getMessage()]);
            }
            return [];
        }
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $file => $entry) {
            if (is_array($entry)) {
                $out[(string) $file] = array_change_key_case($entry, CASE_LOWER);
            }
        }
        return $out;
    }

    /**
     * Read-modify-write under an exclusive lock, tmp + rename. A broken file
     * is never overwritten.
     *
     * @param \Closure(array<string, array<string, mixed>>): array<string, array<string, mixed>> $change
     */
    private function locked(string $dir, \Closure $change): void
    {
        if (!is_dir($dir)) {
            throw new \RuntimeException('Folder not found.');
        }
        $path = $dir . '/' . self::FILE;
        $lock = fopen(sys_get_temp_dir() . '/station0-media-' . sha1($dir) . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot lock the image defaults.');
        }
        try {
            flock($lock, LOCK_EX);
            clearstatcache(true, $path);
            $raw = is_file($path) ? (string) file_get_contents($path) : '';
            if ($raw !== '') {
                try {
                    $parsed = Yaml::parse($raw);
                } catch (\Throwable $e) {
                    throw new \RuntimeException('_media.yaml is not valid YAML — fix it first: ' . $e->getMessage());
                }
            }
            $data = $change($this->parse($raw, $path));
            ksort($data, SORT_NATURAL | SORT_FLAG_CASE);
            if ($data === []) {
                if (is_file($path)) {
                    @unlink($path);
                }
            } else {
                $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
                $yaml = "# Image defaults per file (alt, title, caption, copyright) — station0 docs/media.md\n"
                    . Yaml::dump($data, 4, 2);
                if (file_put_contents($tmp, $yaml) === false || !rename($tmp, $path)) {
                    @unlink($tmp);
                    throw new \RuntimeException('Cannot write ' . self::FILE . '.');
                }
            }
            unset($this->memo[$dir]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // ─── Values ───

    private static function pick(mixed $value, string $lang): string
    {
        if (is_array($value)) {
            $v = $lang !== '' ? ($value[$lang] ?? null) : null;
            if ($v === null && $lang === '') {
                // Single-language site reading a map: its first value.
                $v = reset($value);
            }
            return is_scalar($v) ? trim((string) $v) : '';
        }
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function clean(mixed $value): string
    {
        $value = is_scalar($value) ? (string) $value : '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        return mb_substr($value, 0, self::MAX_LENGTH);
    }

    private function currentLanguage(): string
    {
        return $this->multilingual() ? $this->languages->current() : '';
    }

    private function defaultLanguage(): string
    {
        return $this->multilingual() ? $this->languages->default() : '';
    }
}
