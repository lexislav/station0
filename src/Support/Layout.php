<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * The column layouts of the Layout block (`type: columns`, 0.60): id ⇒
 * column shares. Three and four columns are equal only (narrower than
 * ~250 px a column stops being readable at a 1040 px content width).
 * A template may narrow the list (`columns: {layouts: [...]}` in its
 * manifest, TemplateBlocks::columns()).
 */
final class Layout
{
    /** @var array<string, list<int>> */
    public const LAYOUTS = [
        '1-1'     => [1, 1],
        '1-2'     => [1, 2],
        '2-1'     => [2, 1],
        '1-1-1'   => [1, 1, 1],
        '1-1-1-1' => [1, 1, 1, 1],
    ];

    /** Layout a new block starts with. */
    public const DEFAULT = '1-1';

    /**
     * A stored layout id, else the equal layout for $count columns (2–4),
     * else 1-1.
     */
    public static function normalize(mixed $id, int $count = 2): string
    {
        $id = is_scalar($id) ? trim((string) $id) : '';
        if (isset(self::LAYOUTS[$id])) {
            return $id;
        }
        return match (true) {
            $count >= 4 => '1-1-1-1',
            $count === 3 => '1-1-1',
            default      => self::DEFAULT,
        };
    }

    /** @return list<int> */
    public static function parts(string $id): array
    {
        return self::LAYOUTS[self::normalize($id)];
    }

    /**
     * What a columns template gets for the layout: `id`, `parts` ([1, 2]),
     * `count`, and per column `fraction` (0.333…) and `span12` (span on a
     * 12-column grid: 4 / 8).
     *
     * @return array{id: string, parts: list<int>, count: int, fractions: list<float>, spans: list<int>}
     */
    public static function describe(string $id): array
    {
        $id    = self::normalize($id);
        $parts = self::LAYOUTS[$id];
        $sum   = array_sum($parts);
        return [
            'id'        => $id,
            'parts'     => $parts,
            'count'     => count($parts),
            'fractions' => array_map(fn (int $p): float => $p / $sum, $parts),
            'spans'     => array_map(fn (int $p): int => intdiv(12 * $p, $sum), $parts),
        ];
    }

    /**
     * Known layout ids of a list (manifest `columns.layouts`), in LAYOUTS
     * order; none valid ⇒ every layout.
     *
     * @return list<string>
     */
    public static function filter(mixed $ids): array
    {
        $want = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_scalar($id)) {
                $want[trim((string) $id)] = true;
            }
        }
        $out = array_values(array_filter(array_keys(self::LAYOUTS), fn (string $id): bool => isset($want[$id])));
        return $out === [] ? array_keys(self::LAYOUTS) : $out;
    }
}
