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
     * from the plugin without saved settings are stored. The plugin checks
     * the result (its configure()) before anything is written.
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
            $raw = $input[$path] ?? null;
            if (is_array($raw) || is_object($raw)) {
                return $this->t((string) ($field['label'] ?? $path)) . ': ' . $this->t('plugin_settings_invalid');
            }
            $value = PageFields::typed($field, $raw);
            if ($field['type'] === 'select' && $value !== ''
                && !in_array($value, array_column($field['options'], 'value'), true)) {
                return $this->t((string) ($field['label'] ?? $path)) . ': ' . $this->t('plugin_settings_invalid');
            }
            if ($value === null) {
                continue;   // an empty number: back to the default
            }
            [$known, $current] = self::lookup($baseCfg, $path);
            $default = PageFields::typed($field, $known && (is_scalar($current) || $current === null) ? $current : ($field['default'] ?? null));
            if (!self::same($value, $default)) {
                $values[$path] = $value;
            }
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
