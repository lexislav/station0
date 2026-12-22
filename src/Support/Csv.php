<?php

declare(strict_types=1);

namespace Station0\Support;

use Psr\Http\Message\ResponseInterface;

/** CSV downloads of the admin (UTF-8, comma, `"` quoting without an escape character). */
final class Csv
{
    /**
     * Exported text may come from visitors (referrers, campaign names,
     * paths): keep spreadsheet apps from running it as a formula.
     */
    public static function cell(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    /**
     * @param resource $stream
     * @param iterable<array<int|string, string|int|float|null>> $rows  the header row included
     */
    public static function write($stream, iterable $rows): void
    {
        foreach ($rows as $row) {
            fputcsv($stream, array_map(self::cell(...), $row), ',', '"', '');
        }
    }

    /**
     * $rows as a private file download.
     *
     * @param iterable<array<int|string, string|int|float|null>> $rows
     */
    public static function response(ResponseInterface $response, string $filename, iterable $rows): ResponseInterface
    {
        $out = fopen('php://temp', 'r+');
        self::write($out, $rows);
        rewind($out);
        $response->getBody()->write((string) stream_get_contents($out));
        fclose($out);
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
