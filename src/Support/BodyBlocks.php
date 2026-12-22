<?php

declare(strict_types=1);

namespace Station0\Support;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads a body as blocks (parse(): the one rule for "is this body a block
 * list?") and walks the blocks including the blocks nested in a Layout block
 * (`type: columns`, 0.60). One level only: a layout inside a layout is not
 * a container (it is an unsupported block, see supported()).
 *
 *   - type: columns
 *     layout: 1-2
 *     columns:
 *       - blocks: [ {type: image, …} ]
 *       - blocks: [ {type: text, …}, {type: quote, …} ]
 *
 * Paths: `[3]` for a top-level block, `[3, 'columns', 1, 'blocks', 0]` for
 * the first block of the second column of block 3.
 */
final class BodyBlocks
{
    public const COLUMNS = 'columns';

    /**
     * The blocks of a page / item body, null = a Markdown body (empty,
     * broken YAML, a YAML list that is not a block list). An empty list
     * (`[]`) is a block list with no blocks: an empty page.
     *
     * The first element decides: a YAML list whose first element has a
     * `type` is a block list. Later elements are returned as stored, also
     * those that are no block (see typeOf()) — a caller that writes the
     * list back must keep them.
     *
     * @return list<mixed>|null
     */
    public static function parse(string $body): ?array
    {
        $body = trim($body);
        if ($body === '') {
            return null;
        }
        try {
            $data = Yaml::parse($body);
        } catch (ParseException) {
            return null;
        }
        if ($data === []) {
            return $body[0] === '[' ? [] : null; // `{}` is no list
        }
        return is_array($data) && array_is_list($data) && isset($data[0]['type']) ? $data : null;
    }

    /**
     * The type a top-level element of a block list renders as: a map
     * without `type` is a `text` block; null = nothing to render (a scalar,
     * a `type` that is not a scalar).
     */
    public static function typeOf(mixed $block): ?string
    {
        if (!is_array($block)) {
            return null;
        }
        $type = $block['type'] ?? 'text';
        return is_scalar($type) ? (string) $type : null;
    }

    /** @param array<string, mixed>|mixed $block */
    public static function isContainer(mixed $block): bool
    {
        return is_array($block) && ($block['type'] ?? null) === self::COLUMNS;
    }

    /**
     * The block lists of a layout's columns (as stored, extra columns
     * included; entries that are not blocks skipped). [] for other blocks.
     *
     * @param array<string, mixed> $block
     * @return list<list<array<string, mixed>>>
     */
    public static function nested(array $block): array
    {
        if (!self::isContainer($block)) {
            return [];
        }
        $out = [];
        foreach (is_array($block['columns'] ?? null) ? array_values($block['columns']) : [] as $col) {
            $list = [];
            $blocks = is_array($col) && is_array($col['blocks'] ?? null) ? $col['blocks'] : [];
            foreach (array_values($blocks) as $b) {
                if (is_array($b) && isset($b['type']) && is_scalar($b['type'])) {
                    $list[] = $b;
                }
            }
            $out[] = $list;
        }
        return $out;
    }

    /**
     * Columns as the layout shows them: the layout's count of columns, the
     * blocks of extra stored columns appended to the last one.
     *
     * @param array<string, mixed> $block
     * @return list<list<array<string, mixed>>>
     */
    public static function columns(array $block): array
    {
        $nested = self::nested($block);
        $count  = count(Layout::parts(Layout::normalize($block['layout'] ?? null, count($nested))));
        $out    = array_slice(array_pad($nested, $count, []), 0, $count);
        foreach (array_slice($nested, $count) as $extra) {
            array_push($out[$count - 1], ...$extra);
        }
        return $out;
    }

    /**
     * Calls $fn($block, $path, $column) for every block, top level first,
     * then (right after a layout) the blocks in its columns. $column = null
     * at top level, else ['block' => the layout, 'index' => column index].
     *
     * @param list<array<string, mixed>> $blocks
     * @param callable(array<string, mixed>, list<int|string>, ?array{block: array<string, mixed>, index: int}): void $fn
     */
    public static function each(array $blocks, callable $fn): void
    {
        foreach (array_values($blocks) as $i => $block) {
            if (!is_array($block)) {
                continue;
            }
            $fn($block, [$i], null);
            foreach (self::nested($block) as $c => $list) {
                foreach ($list as $j => $nested) {
                    $fn($nested, [$i, 'columns', $c, 'blocks', $j], ['block' => $block, 'index' => $c]);
                }
            }
        }
    }

    /**
     * The content blocks in reading order (a layout replaced by its blocks,
     * column after column). With $allowed (types a template allows in
     * columns) nested blocks that are not supported() are left out —
     * what the site does not show.
     *
     * @param list<array<string, mixed>> $blocks
     * @param list<string>|null $allowed
     * @return list<array<string, mixed>>
     */
    public static function flatten(array $blocks, ?array $allowed = null): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (!self::isContainer($block)) {
                $out[] = $block;
                continue;
            }
            foreach (self::columns($block) as $list) {
                foreach ($list as $nested) {
                    if ($allowed === null || self::supported($nested, $allowed)) {
                        $out[] = $nested;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Whether a block in a column is shown: its type is allowed in columns
     * and it is not a layout (one level only). Others are kept in the file
     * as they are, but not rendered, indexed or checked.
     *
     * @param array<string, mixed> $block
     * @param list<string> $allowed
     */
    public static function supported(array $block, array $allowed): bool
    {
        $type = (string) ($block['type'] ?? '');
        return $type !== self::COLUMNS && in_array($type, $allowed, true);
    }
}
