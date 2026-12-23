<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Station0\Support\LocalFormat;

/** Admin dates, numbers and sizes (`_` below = a non-breaking space). */
final class LocalFormatTest extends TestCase
{
    private string $zone;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Prague');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    private static function format(string $locale): LocalFormat
    {
        return new LocalFormat(require dirname(__DIR__, 2) . "/admin/lang/{$locale}.php");
    }

    /** @return iterable<array{string, string, string, string, string, string, string}> */
    public static function languages(): iterable
    {
        yield 'en' => ['en', 'Dec_23,_2026', 'Dec_23,_2026_19:42', '1,234', '2.5', '1,234,567.0', '2.5_MB'];
        yield 'cs' => ['cs', '23._12._2026', '23._12._2026_19:42', '1_234', '2,5', '1_234_567,0', '2,5_MB'];
    }

    #[DataProvider('languages')]
    public function testFormats(string $locale, string $day, string $time, string $int, string $dec, string $fixed, string $size): void
    {
        $f = self::format($locale);
        $show = static fn (string $s): string => str_replace("\u{A0}", '_', $s);

        self::assertSame($day, $show($f->date('2026-12-23')));
        self::assertSame($time, $show($f->dateTime('2026-12-23 19:42:10')));
        self::assertSame($int, $show($f->number(1234)));
        self::assertSame($dec, $show($f->number(2.5)));
        self::assertSame($fixed, $show($f->number(1234567, 1)));
        self::assertSame($size, $show($f->size((int) (2.5 * 1048576))));
    }

    public function testEveryKindOfDateValueInTheSiteTimezone(): void
    {
        $f = self::format('cs');
        $expected = "23.\u{A0}12.\u{A0}2026\u{A0}19:42";
        $ts = strtotime('2026-12-23 19:42');
        self::assertSame($expected, $f->dateTime($ts));
        self::assertSame($expected, $f->dateTime((string) $ts));
        self::assertSame($expected, $f->dateTime('2026-12-23T18:42:00+00:00'), 'another zone is converted');
        self::assertSame($expected, $f->dateTime(new \DateTime('2026-12-23 18:42', new \DateTimeZone('UTC'))));
        self::assertSame('', $f->date(null));
        self::assertSame('', $f->date(''));
        self::assertSame('', $f->date('not a date'));
    }

    public function testNumbersKeepTheirOwnDecimals(): void
    {
        $f = self::format('en');
        self::assertSame('1,200', $f->number(1200));
        self::assertSame('0', $f->number(0));
        self::assertSame('-1,234.25', $f->number('-1234.25'));
        self::assertSame('1.234', $f->number(1.234));
        self::assertSame('67', $f->number(66.7, 0));
        self::assertSame('', $f->number(null));
        self::assertSame('n/a', $f->number('n/a'));
        self::assertSame("1\u{A0}kB", $f->size(10));
        self::assertSame("1,000\u{A0}MB", $f->size(1000 * 1048576));
    }

    public function testALanguageWithoutFormatsGetsTheEnglishOnes(): void
    {
        self::assertSame("Dec\u{A0}23,\u{A0}2026", (new LocalFormat(['login' => 'Anmelden']))->date('2026-12-23'));
        self::assertSame('1,234.5', (new LocalFormat())->number(1234.5));
    }

    /**
     * Guard: admin screens print dates and numbers through the shared
     * filters. `|date()` stays for machine formats only: `'c'` and the
     * `datetime-local` / date input value (`dt`).
     */
    public function testTemplatesUseTheSharedFormats(): void
    {
        $root  = dirname(__DIR__, 2);
        $files = [...glob($root . '/src/Plugin/*/templates/*.twig')];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/admin/templates', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = (string) $file;
        }
        self::assertGreaterThan(40, count($files));
        $found = [];
        foreach ($files as $file) {
            foreach (file($file) as $n => $line) {
                if (preg_match('/\|\s*date\b(?!\(\'c\'\)|\(dt\))|\|\s*(number_format|format_(date|datetime|time|number))\b|j\. n\./', $line)) {
                    $found[] = substr($file, strlen($root) + 1) . ':' . ($n + 1) . ' ' . trim($line);
                }
            }
        }
        self::assertSame([], $found, 'use |admin_date, |admin_datetime, |admin_number or |admin_size');
        self::assertStringContainsString("{% set dt = 'Y-m-d\\\\TH:i' %}", (string) file_get_contents($root . '/admin/templates/_visibility_fields.twig'));
    }
}
