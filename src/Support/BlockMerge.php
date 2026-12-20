<?php

declare(strict_types=1);

namespace Station0\Support;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Shared block fields across languages (`translate: false` in a block's
 * schema.yaml). A translated body keeps its own block list; each of its
 * blocks is matched to the default body's block at the same index, and only
 * when both have the same type:
 *
 *   - a top-level field with `translate: false` comes from the default block;
 *   - a `list` field whose item has `translate: false` subfields follows the
 *     default list: same length and order, shared subfields from the default
 *     item, the rest from the translated item at that index (or the default
 *     item when the translation has none — a photo added later shows up with
 *     its default caption).
 *
 * A translated block whose type differs at that index (or that has no
 * default counterpart) is used as it is. strip() is the inverse for saving:
 * shared values are not written into the translation file, so a change in
 * the default language reaches every translation.
 *
 * Both work on YAML block-list bodies only; a markdown body is left alone.
 */
final class BlockMerge
{
    /**
     * Parse a body into a block list; null for markdown / anything else.
     *
     * @return list<array<string, mixed>>|null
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
        if (!is_array($data) || $data === [] || !array_is_list($data)) {
            return null;
        }
        foreach ($data as $block) {
            if (!is_array($block) || !isset($block['type'])) {
                return null;
            }
        }
        return $data;
    }

    public static function dump(array $blocks): string
    {
        $yaml = Yaml::dump($blocks, 10, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        // Symfony writes a map inside a list as "-\n  key: …"; the admin (and
        // people) write "- key: …". Same YAML, compacted.
        return (string) preg_replace('/^( *)-\n\1  (?=\S)/m', '$1- ', $yaml);
    }

    /**
     * Translated body with the default body's shared block fields.
     * Returns $translated unchanged when there is nothing to merge.
     *
     * @param \Closure(string): list<array<string, mixed>> $fieldsOf normalized schema fields of a block type
     */
    public static function mergeBody(string $default, string $translated, \Closure $fieldsOf): string
    {
        [$blocks, $changed] = self::apply($default, $translated, $fieldsOf, true);
        return $changed ? self::dump($blocks) : $translated;
    }

    /**
     * Translated body without the shared block fields (what a translation file stores).
     *
     * @param \Closure(string): list<array<string, mixed>> $fieldsOf
     */
    public static function stripBody(string $default, string $translated, \Closure $fieldsOf): string
    {
        [$blocks, $changed] = self::apply($default, $translated, $fieldsOf, false);
        return $changed ? self::dump($blocks) : $translated;
    }

    /**
     * Index => true for the translated blocks that have a default counterpart
     * of the same type and shared fields (the admin locks those fields);
     * blocks in Layout columns as "<layout>.<column>.<block>".
     *
     * @param \Closure(string): list<array<string, mixed>> $fieldsOf
     * @return array<int, true>
     */
    public static function matched(string $default, string $translated, \Closure $fieldsOf): array
    {
        $d = self::parse($default);
        $t = self::parse($translated);
        $out = [];
        if ($d === null || $t === null) {
            return $out;
        }
        foreach ($t as $i => $block) {
            if (!isset($d[$i]) || ($d[$i]['type'] ?? null) !== ($block['type'] ?? null)) {
                continue;
            }
            if (BodyBlocks::isContainer($block)) {
                // Blocks in Layout columns (0.60): key "<layout>.<column>.<block>".
                $dCols = BodyBlocks::nested($d[$i]);
                foreach (BodyBlocks::nested($block) as $c => $list) {
                    foreach ($list as $j => $nested) {
                        $dn = $dCols[$c][$j] ?? null;
                        if ($dn !== null && ($dn['type'] ?? null) === ($nested['type'] ?? null)
                            && !BodyBlocks::isContainer($nested)
                            && self::hasShared($fieldsOf((string) $nested['type']))) {
                            $out[$i . '.' . $c . '.' . $j] = true;
                        }
                    }
                }
                continue;
            }
            if (self::hasShared($fieldsOf((string) $block['type']))) {
                $out[$i] = true;
            }
        }
        return $out;
    }

    /**
     * Whether a translation's block structure must follow $default: the
     * default body is a block list with at least one block whose type has
     * shared fields (blocks in Layout columns included). Matching is by index, so then every block counts — an
     * extra or moved block anywhere shifts the shared ones.
     *
     * @param \Closure(string): list<array<string, mixed>> $fieldsOf
     */
    public static function locksStructure(string $default, \Closure $fieldsOf): bool
    {
        $locks = false;
        BodyBlocks::each(self::parse($default) ?? [], function (array $block) use ($fieldsOf, &$locks): void {
            if (!$locks && !BodyBlocks::isContainer($block) && self::hasShared($fieldsOf((string) $block['type']))) {
                $locks = true;
            }
        });
        return $locks;
    }

    /**
     * Translated body with the default body's block structure (only when
     * {@see locksStructure()}; else $translated unchanged): for each default
     * block, in order, the first unused translated block of the same type, or
     * a copy of the default block (default text, like a new translation).
     * Translated blocks left over are dropped. A markdown translation counts
     * as one text block; an empty one stays empty (it follows the default).
     * Returns $translated unchanged when it already has that structure.
     *
     * @param \Closure(string): list<array<string, mixed>> $fieldsOf
     */
    public static function align(string $default, string $translated, \Closure $fieldsOf): string
    {
        if (trim($translated) === '' || !self::locksStructure($default, $fieldsOf)) {
            return $translated;
        }
        $d = (array) self::parse($default);
        $t = self::parse($translated) ?? [['type' => 'text', 'body' => trim($translated)]];
        $out = self::alignList($d, $t);
        return $out === $t ? $translated : self::dump($out);
    }

    /**
     * $t in the structure of $d: per default block the first unused
     * translated block of the type, else the default block. A Layout block
     * (0.60) gets the default's layout / stack and its columns aligned the
     * same way, column by column.
     *
     * @param list<array<string, mixed>> $d
     * @param list<array<string, mixed>> $t
     * @return list<array<string, mixed>>
     */
    private static function alignList(array $d, array $t, bool $nested = false): array
    {
        $out  = [];
        $used = [];
        foreach ($d as $dBlock) {
            $match = null;
            foreach ($t as $j => $tBlock) {
                if (!isset($used[$j]) && ($tBlock['type'] ?? null) === $dBlock['type']) {
                    $match = $j;
                    break;
                }
            }
            if ($match === null) {
                $out[] = $dBlock;
                continue;
            }
            $used[$match] = true;
            $block = $t[$match];
            if (!$nested && BodyBlocks::isContainer($block)) {
                $block = self::alignColumns($dBlock, $block);
            }
            $out[] = $block;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $d
     * @param array<string, mixed> $t
     * @return array<string, mixed>
     */
    private static function alignColumns(array $d, array $t): array
    {
        $t = self::shareLayout($d, $t);
        $tCols = BodyBlocks::nested($t);
        $cols  = [];
        foreach (BodyBlocks::nested($d) as $c => $dList) {
            $cols[] = ['blocks' => self::alignList($dList, $tCols[$c] ?? [], true)];
        }
        if (BodyBlocks::nested($t) === array_column($cols, 'blocks')) {
            return $t;
        }
        $t['columns'] = $cols;
        return $t;
    }

    /**
     * The Layout block's structure keys (`layout`, `stack`) from the default.
     *
     * @param array<string, mixed> $d
     * @param array<string, mixed> $t
     * @return array<string, mixed>
     */
    private static function shareLayout(array $d, array $t): array
    {
        foreach (self::LAYOUT_KEYS as $key) {
            if (array_key_exists($key, $d)) {
                $t[$key] = $d[$key];
            } else {
                unset($t[$key]);
            }
        }
        return $t;
    }

    /** Keys of a Layout block that are structure (always the default's). */
    private const LAYOUT_KEYS = ['layout', 'stack'];

    /** @param list<array<string, mixed>> $fields */
    public static function hasShared(array $fields): bool
    {
        foreach ($fields as $field) {
            if (($field['translate'] ?? true) === false) {
                return true;
            }
            if (($field['type'] ?? '') === 'list' && self::hasShared((array) ($field['item_fields'] ?? []))) {
                return true;
            }
        }
        return false;
    }

    /** @return array{list<array<string, mixed>>, bool} */
    private static function apply(string $default, string $translated, \Closure $fieldsOf, bool $merge): array
    {
        $d = self::parse($default);
        $t = self::parse($translated);
        if ($d === null || $t === null) {
            return [[], false];
        }
        return self::applyList($d, $t, $fieldsOf, $merge, false);
    }

    /**
     * Shared fields of each translated block from / without the default's
     * block at the same index and of the same type; a Layout block (0.60)
     * also takes `layout` / `stack` from the default on merge (kept on
     * strip) and its columns go the same way, column i against column i.
     *
     * @param list<array<string, mixed>> $d
     * @param list<array<string, mixed>> $t
     * @return array{list<array<string, mixed>>, bool}
     */
    private static function applyList(array $d, array $t, \Closure $fieldsOf, bool $merge, bool $nested): array
    {
        $changed = false;
        foreach ($t as $i => $block) {
            if (!is_array($block) || !is_scalar($block['type'] ?? null)) {
                continue;
            }
            $type = (string) $block['type'];
            if (!is_array($d[$i] ?? null) || ($d[$i]['type'] ?? null) !== $type) {
                continue;
            }
            if (BodyBlocks::isContainer($block)) {
                if ($nested) {
                    continue;
                }
                $new = $merge ? self::shareLayout($d[$i], $block) : $block;
                if (is_array($new['columns'] ?? null)) {
                    $dCols = is_array($d[$i]['columns'] ?? null) ? array_values($d[$i]['columns']) : [];
                    foreach (array_values($new['columns']) as $c => $col) {
                        if (!is_array($col) || !is_array($col['blocks'] ?? null)) {
                            continue;
                        }
                        $dList = is_array($dCols[$c]['blocks'] ?? null) ? array_values($dCols[$c]['blocks']) : [];
                        [$list, $colChanged] = self::applyList($dList, array_values($col['blocks']), $fieldsOf, $merge, true);
                        if ($colChanged) {
                            $new['columns'][$c]['blocks'] = $list;
                        }
                    }
                }
                if ($new !== $block) {
                    $t[$i]   = $new;
                    $changed = true;
                }
                continue;
            }
            $fields = $fieldsOf($type);
            if (!self::hasShared($fields)) {
                continue;
            }
            $new = $merge ? self::mergeData($d[$i], $block, $fields) : self::stripData($block, $fields);
            if ($new !== $block) {
                $t[$i]   = $new;
                $changed = true;
            }
        }
        return [$t, $changed];
    }

    /**
     * @param array<string, mixed>       $default
     * @param array<string, mixed>       $translated
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private static function mergeData(array $default, array $translated, array $fields): array
    {
        foreach ($fields as $field) {
            $name = (string) ($field['name'] ?? '');
            if ($name === '') {
                continue;
            }
            if (($field['translate'] ?? true) === false) {
                if (array_key_exists($name, $default)) {
                    $translated[$name] = $default[$name];
                } else {
                    unset($translated[$name]);
                }
                continue;
            }
            $itemFields = (array) ($field['item_fields'] ?? []);
            if (($field['type'] ?? '') === 'list' && self::hasShared($itemFields)) {
                $dItems = is_array($default[$name] ?? null) ? array_values($default[$name]) : [];
                $tItems = is_array($translated[$name] ?? null) ? array_values($translated[$name]) : [];
                $out    = [];
                foreach ($dItems as $k => $dItem) {
                    $dItem = is_array($dItem) ? $dItem : [];
                    $out[] = isset($tItems[$k]) && is_array($tItems[$k])
                        ? self::mergeData($dItem, array_replace($dItem, $tItems[$k]), $itemFields)
                        : $dItem;
                }
                $translated[$name] = $out;
            }
        }
        return $translated;
    }

    /**
     * @param array<string, mixed>       $data
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private static function stripData(array $data, array $fields): array
    {
        foreach ($fields as $field) {
            $name = (string) ($field['name'] ?? '');
            if ($name === '' || !array_key_exists($name, $data)) {
                continue;
            }
            if (($field['translate'] ?? true) === false) {
                unset($data[$name]);
                continue;
            }
            $itemFields = (array) ($field['item_fields'] ?? []);
            if (($field['type'] ?? '') === 'list' && is_array($data[$name]) && self::hasShared($itemFields)) {
                $data[$name] = array_map(
                    fn ($item) => is_array($item) ? self::stripData($item, $itemFields) : $item,
                    array_values($data[$name]),
                );
            }
        }
        return $data;
    }
}
