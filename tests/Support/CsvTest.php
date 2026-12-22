<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Response;
use Station0\Support\Csv;

final class CsvTest extends TestCase
{
    public function testCellDefusesFormulas(): void
    {
        foreach (['=x', '+x', '-x', '@x', "\tx", "\rx"] as $value) {
            self::assertSame("'" . $value, Csv::cell($value));
        }
        self::assertSame('x=1', Csv::cell('x=1'));
        self::assertSame(-5, Csv::cell(-5));
        self::assertNull(Csv::cell(null));
    }

    public function testResponse(): void
    {
        $rows = (function () {
            yield ['path', 'hits'];
            yield ['=HYPERLINK("x")', 3];
            yield ['a,b \\"c"', null];
        })();
        $res = Csv::response(new Response(), 'log.csv', $rows);
        self::assertSame("path,hits\n\"'=HYPERLINK(\"\"x\"\")\",3\n\"a,b \\\"\"c\"\"\",\n", (string) $res->getBody());
        self::assertSame('text/csv; charset=utf-8', $res->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="log.csv"', $res->getHeaderLine('Content-Disposition'));
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
    }
}
