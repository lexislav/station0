<?php

declare(strict_types=1);

namespace Station0\Service;

use PDO;

/**
 * Per-account admin preferences in the SQLite table `station0_user_prefs`
 * (`user_id`, `key`, `value`). Kept apart from Delight's `users` table so a
 * library update never collides with an extra column, and so new
 * preferences need no schema change. Created on first use, like
 * `station0_throttle`.
 *
 * Today: `theme` — the admin colour scheme (System | Dark | Light),
 * `recent` — the entries saved last (RecentEntries) — and `dashboard` — an own
 * dashboard layout (UserDashboard).
 */
final class UserPrefs
{
    public const THEME_SYSTEM = 'system';
    public const THEMES       = [self::THEME_SYSTEM, 'dark', 'light'];

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS station0_user_prefs (
            user_id INTEGER NOT NULL,
            key     TEXT    NOT NULL,
            value   TEXT    NOT NULL,
            PRIMARY KEY (user_id, key)
        );
        SQL;

    /** @var array<int, array<string, string>> */
    private array $loaded = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->exec(self::SCHEMA);
    }

    public function get(int $userId, string $key): ?string
    {
        if (!isset($this->loaded[$userId])) {
            $stmt = $this->pdo->prepare('SELECT key, value FROM station0_user_prefs WHERE user_id = ?');
            $stmt->execute([$userId]);
            $this->loaded[$userId] = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        }
        return $this->loaded[$userId][$key] ?? null;
    }

    /** Store $value; null removes the key. */
    public function set(int $userId, string $key, ?string $value): void
    {
        if ($value === null) {
            $this->pdo->prepare('DELETE FROM station0_user_prefs WHERE user_id = ? AND key = ?')->execute([$userId, $key]);
        } else {
            $this->pdo->prepare('INSERT INTO station0_user_prefs (user_id, key, value) VALUES (?, ?, ?)
                ON CONFLICT (user_id, key) DO UPDATE SET value = excluded.value')->execute([$userId, $key, $value]);
        }
        unset($this->loaded[$userId]);
    }

    /**
     * $key of every account that has it.
     *
     * @return array<int, string> user id ⇒ value
     */
    public function all(string $key): array
    {
        $stmt = $this->pdo->prepare('SELECT user_id, value FROM station0_user_prefs WHERE key = ?');
        $stmt->execute([$key]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    }

    /** Drop every preference of a deleted account. */
    public function forget(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM station0_user_prefs WHERE user_id = ?')->execute([$userId]);
        unset($this->loaded[$userId]);
    }

    /** `system` (no stored choice, or an unknown value), `dark` or `light`. */
    public function theme(int $userId): string
    {
        $theme = $this->get($userId, 'theme');
        return in_array($theme, self::THEMES, true) ? $theme : self::THEME_SYSTEM;
    }

    /** @throws \InvalidArgumentException for a value outside THEMES */
    public function setTheme(int $userId, string $theme): void
    {
        if (!in_array($theme, self::THEMES, true)) {
            throw new \InvalidArgumentException('Unknown theme: ' . $theme);
        }
        // System is the default: nothing to store.
        $this->set($userId, 'theme', $theme === self::THEME_SYSTEM ? null : $theme);
    }
}
