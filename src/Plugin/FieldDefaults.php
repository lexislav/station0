<?php

declare(strict_types=1);

namespace Station0\Plugin;

use Psr\Log\LoggerInterface;
use Station0\Service\Page;
use Station0\Service\PageFields;
use Station0\Support\FieldSchema;

/**
 * Start values of a template's page fields on the new-page form, from plugins
 * (Registrar::fieldDefault()) — for what depends on who is signed in.
 *
 * They only fill the form: a field is asked for while the unsaved page holds no
 * value for it, exactly where the schema's own `default` would apply. A posted
 * field, even an empty one, is the editor's answer and stays.
 */
final class FieldDefaults
{
    /** @param \Closure(): array<string, mixed> $user the signed-in admin user (`admin.user`) */
    public function __construct(
        private readonly Plugins $plugins,
        private readonly \Closure $user,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * Values to lay over PageFields::values(): field name ⇒ typed value, only
     * for fields a plugin has an answer for. Always [] for a stored page.
     *
     * @param list<array<string, mixed>> $fields the template's fields with resolved select options (FieldOptions)
     * @return array<string, mixed>
     */
    public function values(Page $page, array $fields): array
    {
        if ($page->filePath !== '') {
            return [];
        }
        $callbacks = [];
        foreach ($this->plugins->all('fieldDefaults') as [$plugin, $declared]) {
            if (Plugins::targets($declared['target'], 'page', $page)) {
                $callbacks[strtolower($declared['field'])][] = [$plugin, $declared['value']];
            }
        }

        $out  = [];
        $user = null;
        foreach (FieldSchema::stored($fields) as $field) {
            $name = (string) $field['name'];
            $key  = strtolower($name);
            if (array_key_exists($key, $page->extra)) {
                continue;
            }
            foreach ($callbacks[$key] ?? [] as [$plugin, $callback]) {
                try {
                    $value = $callback($user ??= ($this->user)());
                } catch (\Throwable $e) {
                    $this->logger?->error("Plugin '{$plugin}': default of the page field '{$name}' failed: " . $e->getMessage());
                    continue;
                }
                if ($value === null) {
                    continue;
                }
                $typed = self::fit($field, $value);
                if ($typed === null) {
                    $shown = is_scalar($value) ? "'" . mb_strimwidth((string) $value, 0, 80, '…') . "'" : get_debug_type($value);
                    $this->logger?->warning("Plugin '{$plugin}': default of the page field '{$name}' ignored: {$shown} does not fit the field.");
                    continue;
                }
                $out[$name] = $typed;
                break;
            }
        }
        return $out;
    }

    /**
     * $value as the field's typed value; null = the field can't hold it. A
     * select takes only values it offers ('' when it has an empty choice), a
     * multiple one keeps those it offers.
     *
     * @param array<string, mixed> $field
     */
    private static function fit(array $field, mixed $value): mixed
    {
        $typed = PageFields::typed($field, $value);
        if (($field['type'] ?? 'text') === 'select') {
            $offered = array_column($field['options'] ?? [], 'value');
            if (!FieldSchema::isMultiple($field)) {
                $empty = $typed === '' && array_key_exists('placeholder', $field);
                return $empty || in_array($typed, $offered, true) ? $typed : null;
            }
            $typed = array_values(array_intersect($typed, $offered));
        }
        // Nothing left of a value that said something: a word in a number, an array in a text.
        if (in_array($typed, ['', null, []], true)) {
            return in_array($value, ['', []], true) ? ($typed ?? '') : null;
        }
        return $typed;
    }
}
