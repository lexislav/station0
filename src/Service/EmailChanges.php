<?php

declare(strict_types=1);

namespace Station0\Service;

use PDO;

/**
 * Address changes a member asked for and has not confirmed yet, in the
 * SQLite table `station0_email_changes`: one per account, a new request
 * replaces the older one. The link mailed to the new address carries a
 * selector and a secret token (only its SHA-256 hash is stored); opening it
 * only reads (`find()`), the button on that page spends it (`consume()`) —
 * mail scanners open links, they don't press buttons.
 */
final class EmailChanges
{
    public const TTL = 3600;

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS station0_email_changes (
            user_id    INTEGER PRIMARY KEY,
            selector   TEXT    NOT NULL UNIQUE,
            token_hash TEXT    NOT NULL,
            email      TEXT    NOT NULL,
            expires    INTEGER NOT NULL
        );
        SQL;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    public function __construct(private readonly PDO $pdo, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
        $this->pdo->exec(self::SCHEMA);
    }

    /** @return array{selector: string, token: string} */
    public function create(int $userId, string $email): array
    {
        $now = ($this->clock)();
        $this->pdo->prepare('DELETE FROM station0_email_changes WHERE expires <= ?')->execute([$now]);

        $selector = bin2hex(random_bytes(12));
        $token    = bin2hex(random_bytes(24));
        $this->pdo->prepare(
            'INSERT OR REPLACE INTO station0_email_changes (user_id, selector, token_hash, email, expires) VALUES (?, ?, ?, ?, ?)'
        )->execute([$userId, $selector, hash('sha256', $token), $email, $now + self::TTL]);

        return ['selector' => $selector, 'token' => $token];
    }

    /**
     * The change a link stands for, or null (unknown, expired, used, replaced).
     *
     * @return array{userId: int, email: string}|null
     */
    public function find(string $selector, string $token): ?array
    {
        if ($selector === '' || $token === '' || strlen($selector) > 64 || strlen($token) > 128) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT user_id, token_hash, email, expires FROM station0_email_changes WHERE selector = ?');
        $stmt->execute([$selector]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !hash_equals((string) $row['token_hash'], hash('sha256', $token)) || (int) $row['expires'] <= ($this->clock)()) {
            return null;
        }
        return ['userId' => (int) $row['user_id'], 'email' => (string) $row['email']];
    }

    /**
     * find(), once: of two requests at the same time only one gets it.
     *
     * @return array{userId: int, email: string}|null
     */
    public function consume(string $selector, string $token): ?array
    {
        $change = $this->find($selector, $token);
        if ($change === null) {
            return null;
        }
        $spend = $this->pdo->prepare('DELETE FROM station0_email_changes WHERE selector = ?');
        $spend->execute([$selector]);
        return $spend->rowCount() === 1 ? $change : null;
    }

    /** The account's unconfirmed change is off (suspended, deleted, new e-mail or password). */
    public function deleteForUser(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM station0_email_changes WHERE user_id = ?')->execute([$userId]);
    }
}
