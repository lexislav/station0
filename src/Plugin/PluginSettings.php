<?php

declare(strict_types=1);

namespace Station0\Plugin;

use Station0\Service\FileCache;
use Station0\Service\PageFields;

/**
 * Plugin options editable in the admin (Registrar::settings()).
 *
 * Effective options = the plugin's defaults() ← saved settings ← the
 * plugin's entry in site/config.php: a key set there wins and is shown
 * read-only. Saved settings live in SettingsStore
 * (site/content/_plugins/{name}.yaml) and only hold values that differ from
 * what the plugin would use without them; Plugins::load() merges them in
 * before the plugin is constructed.
 */
final class PluginSettings
{
    /**
     * @param ?\Closure(string $role): bool $can current admin user has the role (null = no checks)
     * @param ?\Closure(string $key): ?string $translate admin string for a label / help key
     */
    public function __construct(
        private readonly Plugins $plugins,
        private readonly ?FileCache $cache = null,
        private readonly ?\Closure $can = null,
        private readonly ?\Closure $translate = null,
    ) {}

    // ── Dot paths ────────────────────────────────────────────────────────

    /** @return array{bool, mixed} [found, value] of `a.b.c` in $data */
    public static function lookup(array $data, string $path): array
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return [false, null];
            }
            $data = $data[$key];
        }
        return [true, $data];
    }

    /** $data with `a.b.c` set to $value (non-array steps are replaced). */
    public static function assign(array $data, string $path, mixed $value): array
    {
        $keys = explode('.', $path);
        $key  = array_shift($keys);
        if ($keys === []) {
            $data[$key] = $value;
            return $data;
        }
        $data[$key] = self::assign(is_array($data[$key] ?? null) ? $data[$key] : [], implode('.', $keys), $value);
        return $data;
    }

    /** Config options with the saved settings filled in (config keys win). */
    public static function merge(array $options, array $stored): array
    {
        foreach ($stored as $path => $value) {
            if (!self::lookup($options, (string) $path)[0]) {
                $options = self::assign($options, (string) $path, $value);
            }
        }
        return $options;
    }

    /**
     * The saved values that apply: declared settings not set in config,
     * typed by their field.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed>       $stored dot path ⇒ value
     * @return array<string, mixed>
     */
    public static function applicable(array $fields, array $options, array $stored): array
    {
        $out = [];
        foreach ($fields as $field) {
            $path = (string) $field['name'];
            if (!array_key_exists($path, $stored) || self::lookup($options, $path)[0]) {
                continue;
            }
            $value = PageFields::typed($field, $stored[$path]);
            if ($value !== null) {
                $out[$path] = $value;
            }
        }
        return $out;
    }

    // ── Admin ────────────────────────────────────────────────────────────

    /** Plugins with settings the current user may edit: name ⇒ label. */
    public function editable(): array
    {
        $out = [];
        foreach ($this->plugins->names() as $name) {
            if ($this->may($name)) {
                $out[$name] = $this->label($name);
            }
        }
        return $out;
    }

    /** Does $name declare settings that the current user may edit (and can they be saved)? */
    public function may(string $name): bool
    {
        $declared = $this->plugins->settingsOf($name);
        return $declared !== null && $this->plugins->settingsStore() !== null
            && ($this->can === null || ($this->can)($declared['role']));
    }

    public function label(string $name): string
    {
        $label = $this->plugins->settingsOf($name)['label'] ?? null;
        return $label !== null ? $this->t($label) : $name;
    }

    /**
     * The form: each declared field (labels translated) with its `value`
     * (posted, else effective), `locked` (set in site/config.php) and
     * `saved` (a saved setting is in effect).
     *
     * @param ?array<string, mixed> $posted values to show instead (a refused save)
     * @return list<array<string, mixed>>
     */
    public function form(string $name, ?array $posted = null): array
    {
        $declared  = $this->plugins->settingsOf($name) ?? ['fields' => []];
        $options   = $this->plugins->options($name);
        $stored    = $this->plugins->storedSettings($name);
        $plugin    = $this->plugins->get($name);
        $effective = $plugin instanceof BasePlugin ? $plugin->config() : null;

        $out = [];
        foreach ($declared['fields'] as $field) {
            $path = (string) $field['name'];
            [$locked, $configured] = self::lookup($options, $path);
            [$known, $current]     = $effective !== null ? self::lookup($effective, $path) : [false, null];
            $value = match (true) {
                $posted !== null && !$locked && array_key_exists($path, $posted) => $posted[$path],
                $known                              => $current,
                $locked                             => $configured,
                array_key_exists($path, $stored)    => $stored[$path],
                default                             => $field['default'] ?? null,
            };
            $field['value']  = is_scalar($value) || $value === null ? PageFields::typed($field, $value) : null;
            $field['locked'] = $locked;
            $field['saved']  = !$locked && array_key_exists($path, $stored);
            $field['label']  = $this->t((string) ($field['label'] ?? $path));
            if (isset($field['help']) && is_string($field['help'])) {
                $field['help'] = $this->t($field['help']);
            }
            if (isset($field['options'])) {
                $field['options'] = array_map(fn (array $o): array => ['value' => $o['value'], 'label' => $this->t($o['label'])], $field['options']);
            }
            $out[] = $field;
        }
        return $out;
    }

    /**
     * Save posted values (dot path ⇒ raw value). Only values that differ
     * from the plugin without saved settings are stored. Each of those must
     * fit its field (a select's options, a number's min / max / step, a
     * #rrggbb color); then the plugin checks the result (its configure())
     * before anything is written.
     *
     * @param array<string, mixed> $input
     * @return ?string null on success, else the reason it was refused
     */
    public function save(string $name, array $input): ?string
    {
        $declared = $this->plugins->settingsOf($name);
        $store    = $this->plugins->settingsStore();
        $class    = $this->plugins->className($name);
        if ($declared === null || $store === null || $class === null) {
            return 'This plugin has no settings.';
        }
        $options = $this->plugins->options($name);
        $base    = $this->plugins->base($name);
        $baseCfg = $base instanceof BasePlugin ? $base->config() : [];

        $values = [];
        foreach ($declared['fields'] as $field) {
            $path = (string) $field['name'];
            if (self::lookup($options, $path)[0]) {
                continue;   // set in site/config.php
            }
            $raw     = $input[$path] ?? null;
            $invalid = $this->t((string) ($field['label'] ?? $path)) . ': ' . $this->t('plugin_settings_invalid');
            if (is_array($raw) || is_object($raw)) {
                return $invalid;
            }
            $value = PageFields::typed($field, $raw);
            if ($value === null) {
                if (trim((string) $raw) !== '') {
                    return $invalid;   // not a number
                }
                continue;   // an empty number: back to the default
            }
            [$known, $current] = self::lookup($baseCfg, $path);
            $default = PageFields::typed($field, $known && (is_scalar($current) || $current === null) ? $current : ($field['default'] ?? null));
            if (self::same($value, $default)) {
                continue;
            }
            if (!self::fits($field, $value)) {
                return $invalid . self::limits($field);
            }
            $values[$path] = $value;
        }

        try {
            new $class(self::merge($options, $values));   // the plugin's configure() decides
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        $store->write($name, $values);
        $this->cache?->flush();
        return null;
    }

    /** Is a typed value one the field allows? Text and booleans always are. */
    private static function fits(array $field, mixed $value): bool
    {
        switch ($field['type']) {
            case 'select':
                return in_array($value, array_column($field['options'], 'value'), true);
            case 'color':
                return $value === '' || preg_match('/^#[0-9a-f]{6}$/Di', (string) $value) === 1;
            case 'number':
                $min  = self::limit($field, 'min');
                $max  = self::limit($field, 'max');
                $step = self::limit($field, 'step');
                if (($min !== null && $value < $min) || ($max !== null && $value > $max)) {
                    return false;
                }
                if ($step === null || $step <= 0) {
                    return true;
                }
                // Steps count from `min`, like the browser's input.
                $steps = ($value - ($min ?? 0)) / $step;
                return abs($steps - round($steps)) < 1e-6;
        }
        return true;
    }

    /** A numeric schema key (`min`, `max`, `step`; `step: any` = null). */
    private static function limit(array $field, string $key): int|float|null
    {
        return is_numeric($field[$key] ?? null) ? $field[$key] + 0 : null;
    }

    /** What a refused number may be, for the message: ` (min 1, max 100)`. */
    private static function limits(array $field): string
    {
        if ($field['type'] !== 'number') {
            return '';
        }
        $out = [];
        foreach (['min', 'max', 'step'] as $key) {
            $limit = self::limit($field, $key);
            if ($limit !== null) {
                $out[] = $key . ' ' . $limit;
            }
        }
        return $out === [] ? '' : ' (' . implode(', ', $out) . ')';
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }
        return $a === $b;
    }

    private function t(string $key): string
    {
        return $this->translate !== null ? (($this->translate)($key) ?? $key) : $key;
    }
}
