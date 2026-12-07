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
     * Convert dict-form schema fields ({name: {...}}) to list form with `name`
     * injected, recursing `item:` into `item_fields:` for list fields.
     *
     * @param array<string, mixed> $raw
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
