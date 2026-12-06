<?php

declare(strict_types=1);

namespace Station0\Plugin;

use Symfony\Component\Yaml\Yaml;

/**
 * Plugin settings saved in the admin: one flat YAML map per plugin,
 * `site/content/_plugins/{name}.yaml`, keyed by the settings' dot paths:
 *
 *   ai.training: false
 *
 * Writes take a lock and replace the file (tmp + rename); no overrides left
 * ⇒ the file is removed.
 */
final class SettingsStore
{
    private const HEADER = "# Plugin settings saved in the admin (Site Settings → Plugins).\n"
        . "# Keys set in site/config.php win over these.\n";

    public function __construct(private readonly string $dir) {}

    public function dir(): string
    {
        return $this->dir;
    }

    public function file(string $plugin): string
    {
        return $this->dir . '/' . $plugin . '.yaml';
    }

    /**
     * Stored values: dot path ⇒ scalar. Missing file ⇒ [].
     *
     * @return array<string, scalar|null>
     * @throws \RuntimeException when the file is not a YAML map
     */
    public function read(string $plugin): array
    {
        $file = $this->file($plugin);
        if (!is_file($file)) {
            return [];
        }
        try {
            $data = Yaml::parse((string) file_get_contents($file));
        } catch (\Throwable $e) {
            throw new \RuntimeException(basename($file) . ' is not valid YAML: ' . $e->getMessage(), 0, $e);
        }
        if ($data === null) {
            return [];
        }
        if (!is_array($data)) {
            throw new \RuntimeException(basename($file) . ' must be a map of settings.');
        }
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && (is_scalar($value) || $value === null)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /** @param array<string, scalar|null> $values dot path ⇒ value; [] removes the file */
    public function write(string $plugin, array $values): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("Cannot create {$this->dir}.");
        }
        $file = $this->file($plugin);
        // The lock lives outside the content dir, so no stray file ends up in git.
        $lock = fopen(sys_get_temp_dir() . '/station0-settings-' . sha1($file) . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException("Cannot lock {$file}.");
        }
        flock($lock, LOCK_EX);
        try {
            if ($values === []) {
                @unlink($file);
                return;
            }
            ksort($values);
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($tmp, self::HEADER . Yaml::dump($values, 1)) === false || !rename($tmp, $file)) {
                @unlink($tmp);
                throw new \RuntimeException("Cannot write {$file}.");
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
