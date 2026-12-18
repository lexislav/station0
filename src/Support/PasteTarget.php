<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * "Paste as blocks": which fields of a block type take the images of a
 * pasted article (`PasteMarkdown::segments()`). A block declares itself a
 * target in its `schema.yaml`:
 *
 * ```yaml
 * paste: images            # short form, mapped by field type
 * paste:                   # long form, field names
 *   images: images         #   a list field (its item has the image field) or an image field
 *   src: src               #   the image field inside the list item
 *   alt: alt               #   optional text fields
 *   caption: caption
 * ```
 *
 * Short form: the first `list` whose item has an `image` field (that field
 * = `src`), else the first top-level `image` field; `alt` / `caption` = the
 * text fields of that name beside it. A long form naming fields that do not
 * exist (or have the wrong type) makes no target.
 */
final class PasteTarget
{
    private const TEXT_TYPES = ['text', 'textarea'];

    /**
     * @param mixed $paste  the schema's `paste:` value
     * @param list<array<string, mixed>> $fields normalized schema fields (FieldSchema::normalize())
     * @return array{list: ?string, src: string, alt: ?string, caption: ?string}|null
     *         list = the list field (one row per image), null = one image field per block
     */
    public static function of(mixed $paste, array $fields): ?array
    {
        if ($paste === 'images' || $paste === true) {
            return self::byType($fields);
        }
        if (!is_array($paste) || !is_string($paste['images'] ?? null)) {
            return null;
        }
        $main = self::field($fields, $paste['images']);
        if ($main === null) {
            return null;
        }
        if (($main['type'] ?? '') === 'image') {
            return self::target(null, $main['name'], $fields, $paste);
        }
        if (($main['type'] ?? '') !== 'list') {
            return null;
        }
        $items = (array) ($main['item_fields'] ?? []);
        $src   = is_string($paste['src'] ?? null) ? self::field($items, $paste['src']) : self::firstImage($items);
        if ($src === null || ($src['type'] ?? '') !== 'image') {
            return null;
        }
        return self::target($main['name'], $src['name'], $items, $paste);
    }

    /** @param list<array<string, mixed>> $fields */
    private static function byType(array $fields): ?array
    {
        foreach ($fields as $f) {
            if (($f['type'] ?? '') === 'list' && ($src = self::firstImage((array) ($f['item_fields'] ?? []))) !== null) {
                return self::target($f['name'], $src['name'], (array) $f['item_fields'], []);
            }
        }
        $src = self::firstImage($fields);
        return $src === null ? null : self::target(null, $src['name'], $fields, []);
    }

    /**
     * @param list<array<string, mixed>> $beside fields next to the image (list item / block)
     * @param array<string, mixed> $names long form (alt / caption names)
     */
    private static function target(?string $list, string $src, array $beside, array $names): ?array
    {
        $out = ['list' => $list, 'src' => $src, 'alt' => null, 'caption' => null];
        foreach (['alt', 'caption'] as $key) {
            $name = $names[$key] ?? $key;
            if (!is_string($name)) {
                continue;
            }
            $f = self::field($beside, $name);
            if ($f !== null && in_array($f['type'] ?? 'text', self::TEXT_TYPES, true)) {
                $out[$key] = $f['name'];
            } elseif (isset($names[$key])) {
                return null;            // named, but not a text field here
            }
        }
        return $out;
    }

    /** @param list<array<string, mixed>> $fields */
    private static function firstImage(array $fields): ?array
    {
        foreach ($fields as $f) {
            if (($f['type'] ?? '') === 'image') {
                return $f;
            }
        }
        return null;
    }

    /** @param list<array<string, mixed>> $fields */
    private static function field(array $fields, string $name): ?array
    {
        foreach ($fields as $f) {
            if (is_string($f['name'] ?? null) && strcasecmp($f['name'], $name) === 0) {
                return $f;
            }
        }
        return null;
    }
}
