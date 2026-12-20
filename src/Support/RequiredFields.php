<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * `required: true` (and `min:` on lists) in field schemas — page fields,
 * block `schema.yaml`, `_collection.yaml`. Checked by the admin controllers
 * only when the page / item is saved as published ({@see applies()}): drafts
 * and archived entries may stay incomplete.
 *
 * - Input types: an empty value (whitespace only, no selection, no number)
 *   is missing; a required `boolean` must be checked.
 * - `list`: `required: true` = at least one row, `min: N` = at least N rows;
 *   `required` on an item sub-field is checked in every row.
 * - `select` with `multiple: true`: the same count rule — `required` = at
 *   least one value, `min: N` = at least N.
 * - Display-only fields (`info`) never count.
 *
 * Each problem is a dict for `@admin/_required_missing.twig`:
 * `field`, `label`, optional `item` (1-based row), `sub` (sub-field label),
 * `min` (rows needed), `block` (1-based block index) + `blockLabel`.
 */
final class RequiredFields
{
    /**
     * Status that makes required fields mandatory (scheduled = published +
     * PublishAt); `pending` too — an entry is checked when it is submitted
     * for review, not only when an editor publishes it.
     */
    public static function applies(?string $status): bool
    {
        return $status === 'published' || $status === 'pending';
    }

    /** @param array<string, mixed> $field */
    public static function isRequired(array $field): bool
    {
        return !FieldSchema::isDisplay($field) && self::truthy($field['required'] ?? false);
    }

    /**
     * Rows a list field (values a multiple select) needs: `min`, else 1
     * when `required`, else 0.
     *
     * @param array<string, mixed> $field
     */
    public static function minItems(array $field): int
    {
        $min = $field['min'] ?? null;
        if (is_numeric($min) && (int) $min > 0) {
            return (int) $min;
        }
        return self::truthy($field['required'] ?? false) ? 1 : 0;
    }

    /**
     * Missing required values of $values (field name ⇒ value; a name may
     * also be looked up lower-cased, as front matter stores it).
     *
     * @param list<array<string, mixed>> $fields  Normalized ({@see FieldSchema::normalize()}).
     * @param array<string, mixed>       $values
     * @param bool                       $skipShared  Leave out `translate: false` fields and
     *                                                sub-fields (translation tab: they are
     *                                                checked on the default language).
     * @return list<array<string, mixed>>
     */
    public static function missing(array $fields, array $values, bool $skipShared = false): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (!is_array($field) || FieldSchema::isDisplay($field)) {
                continue;
            }
            if ($skipShared && self::shared($field)) {
                continue;
            }
            $name  = (string) ($field['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $label = self::label($field);
            $value = array_key_exists($name, $values) ? $values[$name] : ($values[strtolower($name)] ?? null);

            if (FieldSchema::isMultiple($field)) {
                $min = self::minItems($field);
                if (count(FieldSchema::multiValues($value)) < $min) {
                    $out[] = ['field' => $name, 'label' => $label, 'min' => $min];
                }
                continue;
            }
            if (($field['type'] ?? 'text') === 'list') {
                $rows = is_array($value) ? array_values($value) : [];
                $min  = self::minItems($field);
                if (count($rows) < $min) {
                    $out[] = ['field' => $name, 'label' => $label, 'min' => $min];
                }
                $subs = is_array($field['item_fields'] ?? null) ? $field['item_fields'] : [];
                foreach ($rows as $i => $row) {
                    $row = is_array($row) ? $row : [];
                    foreach ($subs as $sub) {
                        if (!is_array($sub) || !self::isRequired($sub) || ($skipShared && self::shared($sub))) {
                            continue;
                        }
                        $subName = (string) ($sub['name'] ?? '');
                        if ($subName !== '' && self::isEmpty($sub, $row[$subName] ?? null)) {
                            $out[] = ['field' => $name, 'label' => $label, 'item' => $i + 1, 'sub' => self::label($sub)];
                        }
                    }
                }
                continue;
            }
            if (self::isRequired($field) && self::isEmpty($field, $value)) {
                $out[] = ['field' => $name, 'label' => $label];
            }
        }
        return $out;
    }

    /**
     * Missing required block fields of a page body (blocks as parsed by
     * PageRenderer::parseBlocks()). $schemaOf returns a block type's label
     * and normalized fields, null for an unknown type or the built-in `text`.
     *
     * Blocks in Layout columns (0.60) are checked too — a problem then has
     * `block` = the layout's number, `layoutLabel`, `column` (1-based) and
     * `blockLabel` of the nested block. $columns = the types a column shows
     * (TemplateBlocks::columns()): others are not checked (the site does not
     * show them); null = every type but a layout.
     *
     * @param list<array<string, mixed>>                          $blocks
     * @param callable(string): ?array{label?: string, fields: list<array<string, mixed>>} $schemaOf
     * @param list<string>|null $columns
     * @return list<array<string, mixed>>
     */
    public static function missingInBlocks(array $blocks, callable $schemaOf, bool $skipShared = false, ?array $columns = null, string $layoutLabel = 'Layout'): array
    {
        $out = [];
        foreach (array_values($blocks) as $i => $block) {
            if (!is_array($block)) {
                continue;
            }
            if (BodyBlocks::isContainer($block)) {
                foreach (BodyBlocks::columns($block) as $c => $list) {
                    foreach ($list as $nested) {
                        if ($columns !== null ? !BodyBlocks::supported($nested, $columns) : BodyBlocks::isContainer($nested)) {
                            continue;
                        }
                        [$problems, $label] = self::blockMissing($nested, $schemaOf, $skipShared);
                        foreach ($problems as $problem) {
                            $out[] = $problem + ['block' => $i + 1, 'blockLabel' => $label, 'layoutLabel' => $layoutLabel, 'column' => $c + 1];
                        }
                    }
                }
                continue;
            }
            [$problems, $label] = self::blockMissing($block, $schemaOf, $skipShared);
            foreach ($problems as $problem) {
                $out[] = $problem + ['block' => $i + 1, 'blockLabel' => $label];
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $block
     * @param callable(string): ?array{label?: string, fields: list<array<string, mixed>>} $schemaOf
     * @return array{list<array<string, mixed>>, string} problems, block label
     */
    private static function blockMissing(array $block, callable $schemaOf, bool $skipShared): array
    {
        $type   = (string) ($block['type'] ?? 'text');
        $schema = $schemaOf($type);
        if ($schema === null || ($schema['fields'] ?? []) === []) {
            return [[], $type];
        }
        return [self::missing($schema['fields'], $block, $skipShared), (string) ($schema['label'] ?? $type)];
    }

    /** @param array<string, mixed> $field */
    private static function isEmpty(array $field, mixed $value): bool
    {
        if (($field['type'] ?? 'text') === 'boolean') {
            return !self::truthy($value);
        }
        if (is_array($value)) {
            return $value === [];
        }
        if ($value === null || is_object($value)) {
            return true;
        }
        if (is_bool($value)) {
            return !$value;
        }
        return trim((string) $value) === '';
    }

    /** @param array<string, mixed> $field */
    private static function shared(array $field): bool
    {
        return ($field['translate'] ?? true) === false;
    }

    /** @param array<string, mixed> $field */
    private static function label(array $field): string
    {
        $label = $field['label'] ?? null;
        return is_string($label) && trim($label) !== '' ? trim($label) : (string) ($field['name'] ?? '');
    }

    private static function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return is_scalar($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
