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
     * of the same type and shared fields (the admin locks those fields).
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
            if (isset($d[$i]) && ($d[$i]['type'] ?? null) === ($block['type'] ?? null)
                && self::hasShared($fieldsOf((string) $block['type']))) {
                $out[$i] = true;
            }
        }
        return $out;
    }

    /**
     * Whether a translation's block structure must follow $default: the
     * default body is a block list with at least one block whose type has
     * shared fields. Matching is by index, so then every block counts — an
     * extra or moved block anywhere shifts the shared ones.
     *
     * @param \Closure(string): list<array<string, mixed>> $fieldsOf
     */
    public static function locksStructure(string $default, \Closure $fieldsOf): bool
    {
        foreach (self::parse($default) ?? [] as $block) {
            if (self::hasShared($fieldsOf((string) $block['type']))) {
                return true;
            }
        }
        return false;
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
            $out[]        = $t[$match];
        }
        return $out === $t ? $translated : self::dump($out);
    }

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
        $changed = false;
        foreach ($t as $i => $block) {
            $type = (string) $block['type'];
            if (!isset($d[$i]) || ($d[$i]['type'] ?? null) !== $type) {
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
