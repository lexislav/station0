<?php

declare(strict_types=1);

namespace Station0\Plugin;

use Station0\Service\NavGroups;
use Station0\Service\PageFields;

/**
 * Settings of one placed dashboard box (0.65): the fields come from
 * Registrar::dashboardWidget(), the raw values from the dashboard layout, a
 * request or the edit mode. A value a field does not allow counts as not set.
 *
 * A stream (`options_from: streams`) is a page path; whether that page is there
 * and open to the user is a question of the field's options (DashboardBoxes).
 */
final class WidgetSettings
{
    /**
     * Every field's value, typed.
     *
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    public static function values(array $fields, array $raw): array
    {
        $out = [];
        foreach ($fields as $field) {
            $out[$field['name']] = self::value($field, $raw[$field['name']] ?? null) ?? self::default($field);
        }
        return $out;
    }

    /** Only what differs from the defaults: the form to store. @return array<string, bool|int|float|string> */
    public static function changed(array $fields, array $raw): array
    {
        $out = [];
        foreach (self::values($fields, $raw) as $name => $value) {
            $field = array_find($fields, static fn (array $f): bool => $f['name'] === $name);
            if ($value !== null && $value !== self::default($field)) {
                $out[$name] = $value;
            }
        }
        ksort($out);
        return $out;
    }

    /** Are all chosen streams among the options, i.e. there and open to the user? */
    public static function usable(array $fields, array $raw): bool
    {
        $values = self::values($fields, $raw);
        foreach ($fields as $field) {
            $value = $values[$field['name']];
            if (self::isStream($field) && $value !== '' && !in_array($value, array_column($field['options'], 'value'), true)) {
                return false;
            }
        }
        return true;
    }

    public static function isStream(array $field): bool
    {
        return ($field['options_from'] ?? null) === 'streams';
    }

    public static function default(array $field): mixed
    {
        if (self::isStream($field)) {
            return '';
        }
        return self::value($field, $field['default'] ?? null) ?? match ($field['type']) {
            'boolean' => false,
            'number'  => null,
            'select'  => $field['options'][0]['value'],
            default   => '',
        };
    }

    /** Typed; null = not set, or not allowed. */
    private static function value(array $field, mixed $raw): mixed
    {
        if ($raw === null || !is_scalar($raw)) {
            return null;
        }
        $value = PageFields::typed($field, $raw);
        if (self::isStream($field)) {
            return $value === '' ? '' : (NavGroups::pagePath((string) $value) ?? (string) $value);
        }
        return $value !== null && PluginSettings::fits($field, $value) ? $value : null;
    }
}
