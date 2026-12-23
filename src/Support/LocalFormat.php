<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Dates, numbers and file sizes as the admin shows them, in the admin's
 * language (`admin_locale`). The formats are the core strings `date_day`,
 * `date_time`, `number_decimal` and `number_thousands` in
 * `admin/lang/<locale>.php`; a language without them gets the English ones.
 *
 * In templates (core and plugins): `|admin_date`, `|admin_datetime`,
 * `|admin_number`, `|admin_size`. In PHP: the container service of this
 * class. Every space in the output is a non-breaking one, so a date, a
 * number or a size never breaks across two lines.
 *
 * For display only: stored values, form inputs, `<time datetime>`, CSV and
 * the public site keep their own formats.
 */
final class LocalFormat
{
    private const NBSP = "\u{A0}";

    private const DEFAULTS = [
        'date_day'         => 'M j, Y',
        'date_time'        => 'M j, Y H:i',
        'number_decimal'   => '.',
        'number_thousands' => ',',
    ];

    /** Most decimals number() keeps when it is not told how many. */
    private const MAX_DECIMALS = 3;

    /** @var array<string, string> */
    private readonly array $formats;

    /** @param array<string, mixed> $lang admin strings (container id `lang`) */
    public function __construct(array $lang = [])
    {
        $formats = [];
        foreach (self::DEFAULTS as $key => $default) {
            $formats[$key] = is_string($lang[$key] ?? null) ? $lang[$key] : $default;
        }
        $this->formats = $formats;
    }

    /** `Dec 23, 2026` / `23. 12. 2026`; '' for null, '' and text that is no date. */
    public function date(\DateTimeInterface|int|float|string|null $value): string
    {
        return $this->at($value, 'date_day');
    }

    /** `Dec 23, 2026 19:42` / `23. 12. 2026 19:42`. */
    public function dateTime(\DateTimeInterface|int|float|string|null $value): string
    {
        return $this->at($value, 'date_time');
    }

    /**
     * `1,234.5` / `1 234,5`. $decimals = exactly that many; null = the
     * value's own, at most three. '' for null and ''; other text unchanged.
     */
    public function number(int|float|string|null $value, ?int $decimals = null): string
    {
        if (!is_numeric($value)) {
            return (string) $value;
        }
        $out = number_format((float) $value, $decimals ?? self::MAX_DECIMALS, '.', ',');
        if ($decimals === null) {
            $out = rtrim(rtrim($out, '0'), '.');
        }
        return self::glue(strtr($out, [
            '.' => $this->formats['number_decimal'],
            ',' => $this->formats['number_thousands'],
        ]));
    }

    /** A file size: `2.5 MB` / `2,5 MB`, units and rounding of ByteSize::format(). */
    public function size(int|float|null $bytes): string
    {
        if ($bytes === null) {
            return '';
        }
        [$n, $unit] = explode(' ', ByteSize::format((int) $bytes), 2);
        return $this->number($n) . self::NBSP . $unit;
    }

    /**
     * The separators for scripts (admin/assets/upload.js formatSize()).
     *
     * @return array{decimal: string, thousands: string}
     */
    public function separators(): array
    {
        return [
            'decimal'   => self::glue($this->formats['number_decimal']),
            'thousands' => self::glue($this->formats['number_thousands']),
        ];
    }

    /** Same reading of a value as Twig's `date` filter: timestamps, date text, site timezone. */
    private function at(\DateTimeInterface|int|float|string|null $value, string $format): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (!$value instanceof \DateTimeInterface) {
            try {
                $value = is_numeric($value)
                    ? new \DateTimeImmutable('@' . (int) $value)
                    : new \DateTimeImmutable($value);
            } catch (\Exception) {
                return '';
            }
        }
        $local = \DateTimeImmutable::createFromInterface($value)
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        return self::glue($local->format($this->formats[$format]));
    }

    private static function glue(string $text): string
    {
        return str_replace(' ', self::NBSP, $text);
    }
}
