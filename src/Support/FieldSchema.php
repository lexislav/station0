<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Schema field-definition helpers shared by blocks, page fields and renderers.
 */
final class FieldSchema
{
    /**
     * Field types that only display something in the admin form and never
     * hold a value: `info` (Markdown instructions for editors). They are
     * left out of stored content, defaults and template values.
     */
    public const DISPLAY_TYPES = ['info'];

    /** @param array<string, mixed> $field */
    public static function isDisplay(array $field): bool
    {
        return in_array($field['type'] ?? 'text', self::DISPLAY_TYPES, true);
    }

    /**
     * A `select` with `multiple: true`: the editor picks any number of
     * options (chips), the value is a list of option values.
     *
     * @param array<string, mixed> $field
     */
    public static function isMultiple(array $field): bool
    {
        if (($field['type'] ?? 'text') !== 'select') {
            return false;
        }
        $m = $field['multiple'] ?? false;
        return $m === true || (is_scalar($m) && filter_var($m, FILTER_VALIDATE_BOOLEAN));
    }

    /**
     * The values of a multiple select: trimmed, non-empty, unique strings in
     * stored order. Also reads what the field may have stored before it became
     * multiple — a single value (`Rubrika: beh`) or the rows of a list whose
     * item had one select (`- rubrika: beh`), so switching a manifest to
     * `multiple: true` keeps the content.
     *
     * @return list<string>
     */
    public static function multiValues(mixed $value): array
    {
        $items = is_array($value) ? array_values($value) : [$value];
        $out   = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $scalars = array_values(array_filter($item, static fn ($v): bool => is_scalar($v) && trim((string) $v) !== ''));
                $item    = count($scalars) === 1 ? $scalars[0] : null;
            }
            if (!is_scalar($item) || is_bool($item)) {
                continue;
            }
            $item = trim(str_replace(["\r", "\n"], ' ', (string) $item));
            if ($item !== '' && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * $fields without the display-only ones ({@see DISPLAY_TYPES}).
     *
     * @param list<array<string, mixed>> $fields
     * @return list<array<string, mixed>>
     */
    public static function stored(array $fields): array
    {
        return array_values(array_filter($fields, static fn (array $f): bool => !self::isDisplay($f)));
    }

    /**
     * Schema fields as a list, each with its `name`. Takes both written forms:
     * the dict (`subtitle: {type: text}`, the key is injected as `name`) and
     * the list (`- {name: subtitle, type: text}`; an entry without a `name`
     * gets ''). `item:` of list fields, in either form, becomes `item_fields:`.
     *
     * @param array<int|string, mixed> $raw `fields:` / `item:` / `params` as written
     * @return list<array<string, mixed>>
     */
    public static function normalize(array $raw): array
    {
        $out = [];
        foreach ($raw as $name => $def) {
            $field         = is_array($def) ? $def : [];
            $field['name'] = is_string($name) ? $name : (string) ($field['name'] ?? '');
            if (isset($field['item']) && is_array($field['item'])) {
                $field['item_fields'] = self::normalize($field['item']);
                unset($field['item']);
            }
            $out[] = $field;
        }
        return $out;
    }
}
