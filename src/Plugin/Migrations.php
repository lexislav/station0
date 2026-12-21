<?php

declare(strict_types=1);

namespace Station0\Plugin;

use PDO;
use Psr\Log\LoggerInterface;
use Station0\Support\Sqlite;

/**
 * Plugin schema changes (Registrar::migration()), applied once each and
 * tracked in `station0_migrations`. Runs when the database connection is
 * built, only if an enabled plugin declares migrations.
 *
 * Each one runs under the write lock and looks again whether it is still
 * pending: of two first requests after an update one applies it, the other
 * waits and skips it.
 */
final class Migrations
{
    public const TABLE = 'station0_migrations';

    /**
     * @param array<string, string> $migrations "{plugin}.{id}" ⇒ SQL
     * @return list<string> ids applied by this call
     */
    public static function apply(PDO $pdo, array $migrations, ?LoggerInterface $logger = null): array
    {
        if ($migrations === []) {
            return [];
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::TABLE
            . ' (id TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
        $done = array_flip($pdo->query('SELECT id FROM ' . self::TABLE)->fetchAll(PDO::FETCH_COLUMN));

        $applied = [];
        foreach ($migrations as $id => $sql) {
            if (isset($done[$id])) {
                continue;
            }
            try {
                $ran = Sqlite::transaction($pdo, static function (PDO $pdo) use ($id, $sql): bool {
                    $known = $pdo->prepare('SELECT 1 FROM ' . self::TABLE . ' WHERE id = ?');
                    $known->execute([$id]);
                    $exists = $known->fetchColumn() !== false;
                    $known->closeCursor();
                    if ($exists) {
                        return false;   // applied by another request meanwhile
                    }
                    $pdo->exec($sql);
                    $pdo->prepare('INSERT INTO ' . self::TABLE . ' (id, applied_at) VALUES (?, ?)')
                        ->execute([$id, date('c')]);
                    return true;
                });
                if ($ran) {
                    $applied[] = $id;
                }
            } catch (\Throwable $e) {
                $logger?->error(sprintf("Migration '%s' failed: %s", $id, $e->getMessage()));
            }
        }
        return $applied;
    }
}
