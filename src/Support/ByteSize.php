<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * File sizes as editors and site builders write them: `45MB`, `512 KB`,
 * `1.5GB`, `20000000` (bytes). Units are binary (1 MB = 1024 × 1024 bytes,
 * like PHP's `upload_max_filesize` and the admin's own 8 MB image cap);
 * `M` / `K` / `G` (php.ini style) and `MiB` … are accepted too.
 */
final class ByteSize
{
    private const UNITS = ['' => 1, 'b' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824];

    /** Bytes, or null for an empty / unreadable value (≤ 0 counts as unreadable). */
    public static function parse(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_float($value)) {
            return $value >= 1 ? (int) $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        if (!preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*([kmg]?)(?:i?b)?\s*$/i', $value, $m)) {
            return null;
        }
        $bytes = (int) round((float) str_replace(',', '.', $m[1]) * self::UNITS[strtolower($m[2])]);
        return $bytes > 0 ? $bytes : null;
    }

    /** `45 MB`, `1.5 GB`, `800 kB` — whole numbers without decimals. */
    public static function format(int $bytes): string
    {
        foreach (['GB' => 1073741824, 'MB' => 1048576] as $unit => $size) {
            if ($bytes >= $size) {
                $n = $bytes / $size;
                return (fmod($n, 1.0) === 0.0 ? (string) (int) $n : rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.')) . ' ' . $unit;
            }
        }
        return max(1, (int) round($bytes / 1024)) . ' kB';
    }

    /**
     * What one request may carry to PHP: the lower of `upload_max_filesize`
     * and `post_max_size` (0 / unset = unlimited ⇒ null).
     */
    public static function phpUploadLimit(): ?int
    {
        $limits = array_filter([
            self::parseIni((string) ini_get('upload_max_filesize')),
            self::parseIni((string) ini_get('post_max_size')),
        ]);
        return $limits === [] ? null : min($limits);
    }

    private static function parseIni(string $value): ?int
    {
        $value = trim($value);
        if ($value === '' || $value === '0' || $value === '-1') {
            return null;
        }
        return self::parse($value);
    }
}
