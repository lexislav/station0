<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Log\LoggerInterface;
use Station0\Support\AfterResponse;

/**
 * Optional shrinking of uploaded images (`media.shrink`, 0.51) — off unless
 * the site (or an image field's `shrink:`) turns it on.
 *
 * The upload itself never waits for it: MediaService stores the original
 * exactly as before and calls queue(), which writes a small job file into
 * `{cache}/media-shrink/` and defers drain() until after the response
 * (Support\AfterResponse: `fastcgi_finish_request`, else a flush). drain()
 * takes a non-blocking lock, so one process at a time decodes — ten gallery
 * photos are shrunk one after another by whichever request got the lock,
 * the others just leave their job. Jobs a process left behind (killed,
 * timed out) are picked up by the next admin request (resume()) or by
 * `console assets:shrink`; a job that failed MAX_ATTEMPTS times is dropped.
 *
 * process() is the one code path (jobs and the console): JPEG, PNG and WebP
 * only (never GIF, SVG, animated PNG / WebP), never upscales, decodes under
 * the same memory guard as ThumbService (too large ⇒ left alone, logged),
 * bakes the EXIF orientation of a JPEG it resizes, keeps PNG / WebP alpha
 * and a JPEG's ICC profile, writes a dot tmp file next to the image and
 * renames it over the original — same name, same format, same mtime (so
 * `|thumb` signatures and cached pages stay valid) — and only when the
 * result is smaller (`onlySmaller`). An image already within the box is
 * never touched (byte-identical).
 */
final class ImageShrink
{
    public const DEFAULTS = [
        'maxWidth'    => 2560,
        'maxHeight'   => 2560,
        'quality'     => 85,
        'webpQuality' => 80,
        'onlySmaller' => true,
        'maxPixels'   => 50_000_000,
    ];

    /** Image upload cap when shrinking is on and `media.maxImageSize` is not set. */
    public const UPLOAD_CAP = 20 * 1024 * 1024;

    public const MAX_ATTEMPTS = 3;

    /** Upper bound the memory limit may be raised to while decoding (as ThumbService). */
    private const MEMORY_CEILING = 512 * 1024 * 1024;
    private const PNG_LEVEL      = 9;

    private const RASTER = ['image/jpeg' => true, 'image/png' => true, 'image/webp' => true];

    private bool $deferred = false;

    /**
     * @param array<string, mixed>|null $site normalized site settings (settings()), null = off
     */
    public function __construct(
        private readonly ?array $site,
        private readonly string $queueDir,
        private readonly string $contentDir,
        private readonly ?AfterResponse $after = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    // ─── Settings ───

    /**
     * Normalized settings from the site's `media.shrink` and an image field's
     * `shrink:`; null = off. Site: null / false = off, true = DEFAULTS, a map
     * = DEFAULTS + the map. Field: null = the site's, false = off, true = the
     * site's (or DEFAULTS), a map = laid over them (so a field can turn it on
     * for itself, change the box, or opt out).
     *
     * @return array{maxWidth: int, maxHeight: int, quality: int, webpQuality: int, onlySmaller: bool, maxPixels: int}|null
     */
    public static function settings(mixed $site, mixed $field = null): ?array
    {
        $base = match (true) {
            $site === true          => self::DEFAULTS,
            is_array($site)         => (($site['enabled'] ?? true) === false) ? null : $site + self::DEFAULTS,
            default                 => null,
        };
        if ($field === false) {
            return null;
        }
        if ($field === true) {
            $base ??= self::DEFAULTS;
        } elseif (is_array($field)) {
            if (($field['enabled'] ?? true) === false) {
                return null;
            }
            $base = $field + ($base ?? self::DEFAULTS);
        }
        if ($base === null) {
            return null;
        }

        $out = [
            'maxWidth'    => self::int($base['maxWidth'] ?? null, 0, 20000, self::DEFAULTS['maxWidth']),
            'maxHeight'   => self::int($base['maxHeight'] ?? null, 0, 20000, self::DEFAULTS['maxHeight']),
            'quality'     => self::int($base['quality'] ?? null, 1, 100, self::DEFAULTS['quality']),
            'webpQuality' => self::int($base['webpQuality'] ?? null, 1, 100, self::DEFAULTS['webpQuality']),
            'onlySmaller' => ($base['onlySmaller'] ?? true) !== false,
            'maxPixels'   => self::int($base['maxPixels'] ?? null, 1, 500_000_000, self::DEFAULTS['maxPixels']),
        ];
        if ($out['maxWidth'] === 0 && $out['maxHeight'] === 0) {
            return null; // no box = nothing to do
        }
        return $out;
    }

    private static function int(mixed $value, int $min, int $max, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }
        return max($min, min($max, (int) $value));
    }

    /** The site-wide settings (null = off). */
    public function siteSettings(): ?array
    {
        return $this->site;
    }

    // ─── Queue ───

    /**
     * Note an image just stored by an upload; shrunk after the response when
     * the settings (site + the upload's field rule) say so. Never throws.
     *
     * @param array<string, mixed>|null $rule UploadRules rule of the upload (`shrink` = the field's raw value)
     */
    public function queue(string $path, ?array $rule = null): void
    {
        try {
            // A `file` field holds a file to hand out as it is, image or not.
            if (($rule['kind'] ?? null) === 'file') {
                return;
            }
            $settings = $rule !== null && array_key_exists('shrink', $rule)
                ? self::settings($this->site, $rule['shrink'])
                : $this->site;
            if ($settings === null || !extension_loaded('gd')) {
                return;
            }
            $rel = $this->relative($path);
            if ($rel === null || !isset(self::RASTER[self::mimeOf($path)])) {
                return;
            }
            if (!is_dir($this->queueDir) && !@mkdir($this->queueDir, 0775, true) && !is_dir($this->queueDir)) {
                throw new \RuntimeException('cannot create ' . $this->queueDir);
            }
            $job = ['path' => $rel, 'settings' => $settings, 'attempts' => 0, 'queued' => time()];
            $tmp = $this->queueDir . '/.' . bin2hex(random_bytes(6)) . '.tmp';
            if (file_put_contents($tmp, json_encode($job, JSON_UNESCAPED_SLASHES)) === false
                || !rename($tmp, $this->jobFile($rel))) {
                @unlink($tmp);
                throw new \RuntimeException('cannot write job');
            }
            $this->scheduleDrain();
        } catch (\Throwable $e) {
            $this->logger?->warning('Image shrink: not queued (' . basename($path) . '): ' . $e->getMessage());
        }
    }

    /** Jobs waiting in the queue. */
    public function pending(): int
    {
        return count($this->jobFiles());
    }

    /** Leftover jobs (a process stopped mid-queue) ⇒ drain after this response. Cheap when there are none. */
    public function resume(): void
    {
        if (is_dir($this->queueDir) && $this->jobFiles() !== []) {
            $this->scheduleDrain();
        }
    }

    private function scheduleDrain(): void
    {
        if ($this->deferred) {
            return;
        }
        $this->deferred = true;
        if ($this->after !== null) {
            $this->after->defer(function (): void {
                $this->deferred = false;
                $this->drain();
            });
        } else {
            $this->deferred = false;
            $this->drain();
        }
    }

    /**
     * Work through the queue under the lock; returns the number of jobs
     * handled. $wait = block until the lock is free (console); otherwise a
     * held lock means another process is on it and this one leaves.
     */
    public function drain(bool $wait = false): int
    {
        $done   = 0;
        $rounds = 0;
        // Re-check after unlocking: a job queued while the lock was held by
        // us — whose own drain gave up on the lock — is not left behind.
        do {
            $handled = $this->withLock(fn (): int => $this->drainLocked(), $wait);
            if ($handled === null) {
                return $done;
            }
            $done += $handled;
        } while ($this->jobFiles() !== [] && ++$rounds < 5);
        return $done;
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T|null null = the lock is held elsewhere (non-blocking)
     */
    public function withLock(\Closure $work, bool $wait = true): mixed
    {
        if (!is_dir($this->queueDir) && !@mkdir($this->queueDir, 0775, true) && !is_dir($this->queueDir)) {
            return null;
        }
        $lock = @fopen($this->queueDir . '/.lock', 'c');
        if ($lock === false) {
            return null;
        }
        try {
            if (!flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
                return null;
            }
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function drainLocked(): int
    {
        $done = 0;
        while (($files = $this->jobFiles()) !== []) {
            $file = $files[0];
            $job  = json_decode((string) @file_get_contents($file), true);
            if (!is_array($job) || !is_string($job['path'] ?? null) || !is_array($job['settings'] ?? null)
                || str_contains($job['path'], '..')) {
                @unlink($file);
                continue;
            }
            $attempts = (int) ($job['attempts'] ?? 0) + 1;
            if ($attempts > self::MAX_ATTEMPTS) {
                $this->logger?->warning('Image shrink: gave up on ' . $job['path'] . ' after ' . self::MAX_ATTEMPTS . ' attempts; the original is kept');
                @unlink($file);
                continue;
            }
            // Counted before the work: a job that kills the process (out of
            // memory, time limit) is not retried for ever.
            $job['attempts'] = $attempts;
            @file_put_contents($file, json_encode($job, JSON_UNESCAPED_SLASHES));
            // 120 s per image, then the process's own limit again: a limit left
            // behind would cut short whatever runs after the drain (the rest
            // of a console command, a test suite).
            $limit = (int) ini_get('max_execution_time');
            if (function_exists('set_time_limit')) {
                @set_time_limit($limit === 0 ? 120 : max($limit, 120));
            }
            try {
                $this->process($this->contentDir . '/' . $job['path'], self::settings($job['settings']) ?? self::DEFAULTS);
            } finally {
                if (function_exists('set_time_limit')) {
                    @set_time_limit($limit);
                }
            }
            @unlink($file);
            $done++;
        }
        return $done;
    }

    /** @return list<string> job files, oldest first */
    private function jobFiles(): array
    {
        $files = glob($this->queueDir . '/*.json') ?: [];
        $times = [];
        foreach ($files as $f) {
            $times[$f] = (int) @filemtime($f);
        }
        asort($times);
        return array_keys($times);
    }

    private function jobFile(string $rel): string
    {
        return $this->queueDir . '/' . sha1($rel) . '.json';
    }

    private function relative(string $path): ?string
    {
        $real = realpath($path);
        $base = realpath($this->contentDir);
        if ($real === false || $base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return substr($real, strlen($base) + 1);
    }

    // ─── The work ───

    /**
     * Shrink one image file in place. Never throws.
     *
     * status: `shrunk` (replaced; `dry` = would be), `kept` (already within
     * the box, or the result was not smaller), `skipped` (not a candidate:
     * type, animation, too large to decode, missing), `failed` (decode /
     * write error — the original is intact).
     *
     * @param array<string, mixed> $settings normalized settings()
     * @return array{status: string, reason: string, width: int, height: int, newWidth: int, newHeight: int, bytes: int, newBytes: int}
     */
    public function process(string $path, array $settings, bool $dryRun = false): array
    {
        $result = ['status' => 'skipped', 'reason' => '', 'width' => 0, 'height' => 0, 'newWidth' => 0, 'newHeight' => 0, 'bytes' => 0, 'newBytes' => 0];
        $label  = $this->relative($path) ?? basename($path);
        try {
            clearstatcache(true, $path);
            if (!is_file($path)) {
                return ['reason' => 'missing'] + $result;
            }
            $mime = self::mimeOf($path);
            if (!isset(self::RASTER[$mime])) {
                return ['reason' => 'type'] + $result;
            }
            if (self::isAnimated($path, $mime)) {
                return ['reason' => 'animated'] + $result;
            }
            $info = @getimagesize($path);
            if ($info === false || $info[0] < 1 || $info[1] < 1) {
                return ['status' => 'failed', 'reason' => 'unreadable'] + $result;
            }
            $bytes  = (int) filesize($path);
            $mtime  = (int) filemtime($path);
            $orient = self::orientation($path, $mime);
            [$w, $h] = $orient >= 5 ? [(int) $info[1], (int) $info[0]] : [(int) $info[0], (int) $info[1]];
            $plan = ThumbService::plan($w, $h, $settings['maxWidth'], $settings['maxHeight'], false);
            $result = ['width' => $w, 'height' => $h, 'newWidth' => $plan['dw'], 'newHeight' => $plan['dh'], 'bytes' => $bytes, 'newBytes' => $bytes] + $result;
            if ($plan['dw'] === $w && $plan['dh'] === $h) {
                return ['status' => 'kept', 'reason' => 'within'] + $result;
            }
            $pixels = (int) $info[0] * (int) $info[1];
            if ($pixels > $settings['maxPixels']) {
                $this->logger?->warning("Image shrink: {$label} ({$w}×{$h}) is above maxPixels; the original is kept");
                return ['reason' => 'too-large'] + $result;
            }
            if ($dryRun) {
                return ['status' => 'shrunk', 'reason' => 'dry'] + $result;
            }
            if (!self::ensureMemory($pixels + $plan['dw'] * $plan['dh'])) {
                $this->logger?->warning("Image shrink: {$label} ({$w}×{$h}) is too large to decode within the memory limit; the original is kept");
                return ['reason' => 'too-large'] + $result;
            }

            $tmp = dirname($path) . '/.' . basename($path) . '.shrink-' . bin2hex(random_bytes(4));
            try {
                $this->encode($path, $mime, $orient, $plan['dw'], $plan['dh'], $tmp, $settings);
                clearstatcache(true, $tmp);
                $newBytes = (int) filesize($tmp);
                if ($settings['onlySmaller'] && $newBytes >= $bytes) {
                    return ['status' => 'kept', 'reason' => 'not-smaller', 'newBytes' => $newBytes] + $result;
                }
                // Replaced or removed while we worked (a new upload under the
                // same name is a new file) ⇒ leave it.
                clearstatcache(true, $path);
                if (!is_file($path) || (int) filesize($path) !== $bytes || (int) filemtime($path) !== $mtime) {
                    return ['reason' => 'changed'] + $result;
                }
                $perms = @fileperms($path);
                if ($perms !== false) {
                    @chmod($tmp, $perms & 0777);
                }
                // Same mtime: `|thumb` URLs are signed with it, and pages
                // cached with those URLs must keep working.
                @touch($tmp, $mtime);
                if (!@rename($tmp, $path)) {
                    throw new \RuntimeException('cannot replace the file');
                }
                $this->logger?->info(sprintf('Image shrink: %s %d×%d → %d×%d, %s → %s',
                    $label, $w, $h, $plan['dw'], $plan['dh'], self::size($bytes), self::size($newBytes)));
                return ['status' => 'shrunk', 'newBytes' => $newBytes] + $result;
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        } catch (\Throwable $e) {
            $this->logger?->warning("Image shrink: {$label} failed ({$e->getMessage()}); the original is kept");
            return ['status' => 'failed', 'reason' => $e->getMessage()] + $result;
        }
    }

    /** @param array<string, mixed> $settings */
    private function encode(string $src, string $mime, int $orient, int $dw, int $dh, string $dest, array $settings): void
    {
        $img = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($src),
            'image/png'  => @imagecreatefrompng($src),
            'image/webp' => @imagecreatefromwebp($src),
        };
        if ($img === false) {
            throw new \RuntimeException('cannot decode');
        }
        if (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }
        $img = self::applyOrientation($img, $orient);

        $out = imagecreatetruecolor($dw, $dh);
        if ($mime !== 'image/jpeg') {
            imagealphablending($out, false);
            imagesavealpha($out, true);
            imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        }
        imagecopyresampled($out, $img, 0, 0, 0, 0, $dw, $dh, imagesx($img), imagesy($img));
        unset($img);

        $ok = match ($mime) {
            'image/jpeg' => imageinterlace($out, true) !== false && imagejpeg($out, $dest, $settings['quality']),
            'image/png'  => imagepng($out, $dest, self::PNG_LEVEL),
            'image/webp' => imagewebp($out, $dest, $settings['webpQuality']),
        };
        unset($out);
        if (!$ok || !is_file($dest)) {
            throw new \RuntimeException('cannot encode');
        }
        if ($mime === 'image/jpeg') {
            self::copyIccProfile($src, $dest);
        }
    }

    // ─── Helpers ───

    private static function mimeOf(string $path): string
    {
        $info = @getimagesize($path);
        return is_array($info) ? (string) ($info['mime'] ?? '') : '';
    }

    /** Animated PNG (`acTL` before the image data) or WebP (VP8X animation flag): GD would keep one frame. */
    public static function isAnimated(string $path, string $mime): bool
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }
        try {
            if ($mime === 'image/webp') {
                $head = (string) fread($fh, 21);
                return strlen($head) === 21 && substr($head, 12, 4) === 'VP8X' && (ord($head[20]) & 0x02) !== 0;
            }
            if ($mime !== 'image/png') {
                return false;
            }
            fseek($fh, 8);
            while (($hdr = fread($fh, 8)) !== false && strlen($hdr) === 8) {
                $len  = unpack('N', substr($hdr, 0, 4))[1];
                $type = substr($hdr, 4, 4);
                if ($type === 'acTL') {
                    return true;
                }
                if ($type === 'IDAT' || $type === 'IEND') {
                    return false;
                }
                fseek($fh, $len + 4, SEEK_CUR);
            }
            return false;
        } finally {
            fclose($fh);
        }
    }

    /** EXIF orientation (1–8) of a JPEG; 1 when absent or unreadable. */
    private static function orientation(string $path, string $mime): int
    {
        if ($mime !== 'image/jpeg' || !function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($path, 'IFD0');
        $o    = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        return $o >= 1 && $o <= 8 ? $o : 1;
    }

    private static function applyOrientation(\GdImage $img, int $orientation): \GdImage
    {
        $angle = match ($orientation) {
            3, 4    => 180,
            5, 6    => -90,
            7, 8    => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $rotated = imagerotate($img, $angle, 0);
            if ($rotated !== false) {
                $img = $rotated;
            }
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($img, IMG_FLIP_HORIZONTAL);
        }
        return $img;
    }

    /**
     * Copy the source JPEG's ICC profile (APP2 `ICC_PROFILE` segments) into
     * the re-encoded file, so photos in Adobe RGB / Display P3 keep their
     * colours. GD writes none; nothing happens when the source has none.
     */
    private static function copyIccProfile(string $src, string $dest): void
    {
        $data = (string) @file_get_contents($src, false, null, 0, 4 * 1024 * 1024);
        if (!str_starts_with($data, "\xFF\xD8")) {
            return;
        }
        $icc = '';
        $pos = 2;
        $len = strlen($data);
        while ($pos + 4 <= $len && $data[$pos] === "\xFF") {
            $marker = ord($data[$pos + 1]);
            if ($marker === 0xDA || $marker === 0xD9) {
                break; // image data — no more headers
            }
            $size = unpack('n', substr($data, $pos + 2, 2))[1];
            if ($marker === 0xE2 && substr($data, $pos + 4, 12) === "ICC_PROFILE\0") {
                $icc .= substr($data, $pos, $size + 2);
            }
            $pos += $size + 2;
        }
        if ($icc === '') {
            return;
        }
        $out = (string) file_get_contents($dest);
        if (!str_starts_with($out, "\xFF\xD8")) {
            return;
        }
        // After SOI and GD's JFIF APP0 segment.
        $at = 2;
        if (substr($out, 2, 2) === "\xFF\xE0") {
            $at = 4 + unpack('n', substr($out, 4, 2))[1];
        }
        file_put_contents($dest, substr($out, 0, $at) . $icc . substr($out, $at));
    }

    /** As ThumbService: ~5 bytes per pixel, the limit raised up to MEMORY_CEILING; false = too large. */
    private static function ensureMemory(int $pixels): bool
    {
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit < 0) {
            return true;
        }
        $needed = memory_get_usage() + $pixels * 5 + 16 * 1024 * 1024;
        if ($needed <= $limit) {
            return true;
        }
        return $needed <= self::MEMORY_CEILING && ini_set('memory_limit', (string) $needed) !== false;
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $num = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g'     => $num * 1024 ** 3,
            'm'     => $num * 1024 ** 2,
            'k'     => $num * 1024,
            default => $num,
        };
    }

    private static function size(int $bytes): string
    {
        return \Station0\Support\ByteSize::format($bytes);
    }
}
