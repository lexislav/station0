<?php

declare(strict_types=1);

namespace Station0\Service;

use Monolog\Logger;
use PDO;

/**
 * "Trust this device" for the admin two-factor sign-in: a browser that
 * passed the code step once may skip it for `days` (config
 * `admin.trustDays`, default 30, 0 = off). The password is always asked
 * for — only the code is skipped, and only for the account that trusted
 * the device.
 *
 * Cookie `station0_trusted` = `<selector>.<token>` (random, 12 + 32 bytes,
 * hex), `Path` = the admin path, HttpOnly, `SameSite=Strict`, `Secure` per
 * `session.secure`; one account per browser (trusting it for another
 * account replaces the cookie and drops the earlier row). Table
 * `station0_trusted_devices` (created on first use) keeps the selector,
 * SHA-256 of the token, the account, a short browser label, created / last
 * used / expiry, and `stamp` = hash of the account's password hash and its
 * 2FA setup: a password change or a new 2FA setup made in any way (console,
 * Delight's reset) invalidates the row even when nothing called `forget()`.
 *
 * Revoked (`forget()`): password change / reset, 2FA off / reset, new
 * recovery codes, account deleted, the profile's "Forget". Logged without
 * tokens.
 */
final class TrustedDevices
{
    public const COOKIE       = 'station0_trusted';
    public const DEFAULT_DAYS = 30;

    /** Rows per account; the oldest goes when a new device is trusted. */
    public const MAX_PER_USER = 10;

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS station0_trusted_devices (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id      INTEGER NOT NULL,
            selector     TEXT    NOT NULL UNIQUE,
            token        TEXT    NOT NULL,
            stamp        TEXT    NOT NULL,
            agent        TEXT    NOT NULL DEFAULT '',
            created_at   INTEGER NOT NULL,
            last_used_at INTEGER,
            expires_at   INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS station0_trusted_devices_user ON station0_trusted_devices (user_id);
        SQL;

    private bool $ready = false;

    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $days = self::DEFAULT_DAYS,
        private readonly string $path = '/admin',
        private readonly bool $secure = false,
        private readonly ?Logger $logger = null,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** Whether the option is offered (`admin.trustDays` > 0). */
    public function enabled(): bool
    {
        return $this->days > 0;
    }

    public function days(): int
    {
        return max(0, $this->days);
    }

    /**
     * Trust the browser for $userId: a new row, and the Set-Cookie value to
     * send. $previous = the cookie the browser holds now (its row goes).
     */
    public function issue(int $userId, string $userAgent = '', ?string $previous = null): ?string
    {
        if (!$this->enabled()) {
            return null;
        }
        $this->ensure();
        $now = ($this->clock)();
        $this->pdo->prepare('DELETE FROM station0_trusted_devices WHERE expires_at <= ?')->execute([$now]);
        [$oldSelector] = self::split($previous);
        if ($oldSelector !== null) {
            $this->pdo->prepare('DELETE FROM station0_trusted_devices WHERE selector = ?')->execute([$oldSelector]);
        }
        $selector = bin2hex(random_bytes(12));
        $token    = bin2hex(random_bytes(32));
        $expires  = $now + $this->days * 86400;
        $this->pdo->prepare('INSERT INTO station0_trusted_devices (user_id, selector, token, stamp, agent, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$userId, $selector, hash('sha256', $token), $this->stamp($userId), self::label($userAgent), $now, $expires]);
        // Keep the newest MAX_PER_USER.
        $this->pdo->prepare('DELETE FROM station0_trusted_devices WHERE user_id = ? AND id NOT IN (
                SELECT id FROM station0_trusted_devices WHERE user_id = ? ORDER BY id DESC LIMIT ' . self::MAX_PER_USER . ')')
            ->execute([$userId, $userId]);
        $this->logger?->info('Trusted device added', ['user' => $userId, 'days' => $this->days]);
        return $this->cookie($selector . '.' . $token, $expires);
    }

    /**
     * Whether $cookie trusts this browser for $userId (right account, token,
     * not expired, password and 2FA setup unchanged). A match is marked used.
     */
    public function check(?string $cookie, int $userId): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        [$selector, $token] = self::split($cookie);
        if ($selector === null) {
            return false;
        }
        $this->ensure();
        $stmt = $this->pdo->prepare('SELECT id, user_id, token, stamp, expires_at FROM station0_trusted_devices WHERE selector = ?');
        $stmt->execute([$selector]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $now = ($this->clock)();
        if (!$row || (int) $row['user_id'] !== $userId || !hash_equals((string) $row['token'], hash('sha256', $token))) {
            return false;
        }
        if ((int) $row['expires_at'] <= $now || !hash_equals((string) $row['stamp'], $this->stamp($userId))) {
            $this->pdo->prepare('DELETE FROM station0_trusted_devices WHERE id = ?')->execute([(int) $row['id']]);
            return false;
        }
        $this->pdo->prepare('UPDATE station0_trusted_devices SET last_used_at = ? WHERE id = ?')->execute([$now, (int) $row['id']]);
        return true;
    }

    /**
     * The account's trusted browsers, newest first; `current` = the one
     * holding $cookie.
     *
     * @return list<array{id: int, agent: string, createdAt: int, lastUsedAt: ?int, expiresAt: int, current: bool}>
     */
    public function list(int $userId, ?string $cookie = null): array
    {
        $this->ensure();
        $stmt = $this->pdo->prepare('SELECT id, selector, agent, created_at, last_used_at, expires_at FROM station0_trusted_devices WHERE user_id = ? AND expires_at > ? ORDER BY id DESC');
        $stmt->execute([$userId, ($this->clock)()]);
        [$selector] = self::split($cookie);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'id'         => (int) $row['id'],
                'agent'      => (string) $row['agent'],
                'createdAt'  => (int) $row['created_at'],
                'lastUsedAt' => $row['last_used_at'] !== null ? (int) $row['last_used_at'] : null,
                'expiresAt'  => (int) $row['expires_at'],
                'current'    => $selector !== null && hash_equals((string) $row['selector'], $selector),
            ];
        }
        return $out;
    }

    /**
     * Revoke the account's trusted browsers (one by $deviceId, else all).
     * Returns the number of rows removed; logged with the reason, never the
     * token.
     */
    public function forget(int $userId, string $reason, string $by = '', ?int $deviceId = null): int
    {
        $this->ensure();
        if ($deviceId !== null) {
            $stmt = $this->pdo->prepare('DELETE FROM station0_trusted_devices WHERE user_id = ? AND id = ?');
            $stmt->execute([$userId, $deviceId]);
        } else {
            $stmt = $this->pdo->prepare('DELETE FROM station0_trusted_devices WHERE user_id = ?');
            $stmt->execute([$userId]);
        }
        $n = $stmt->rowCount();
        if ($n > 0) {
            $this->logger?->info('Trusted devices forgotten', ['user' => $userId, 'count' => $n, 'reason' => $reason, 'by' => $by]);
        }
        return $n;
    }

    /** Whether $cookie names one of $userId's rows (to clear the cookie after "Forget"). */
    public function belongsTo(?string $cookie, int $userId): bool
    {
        [$selector] = self::split($cookie);
        if ($selector === null) {
            return false;
        }
        $this->ensure();
        $stmt = $this->pdo->prepare('SELECT user_id FROM station0_trusted_devices WHERE selector = ?');
        $stmt->execute([$selector]);
        $owner = $stmt->fetchColumn();
        return $owner === false || (int) $owner === $userId;
    }

    /** Set-Cookie value that removes the cookie. */
    public function clearCookie(): string
    {
        return $this->cookie('', 1);
    }

    /** The trust cookie of a request (cookie params, else the Cookie header). */
    public static function fromRequest(\Psr\Http\Message\ServerRequestInterface $request): ?string
    {
        $value = $request->getCookieParams()[self::COOKIE] ?? null;
        if (is_string($value) && $value !== '') {
            return $value;
        }
        foreach (explode(';', $request->getHeaderLine('Cookie')) as $part) {
            [$name, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === self::COOKIE && $v !== '') {
                return rawurldecode($v);
            }
        }
        return null;
    }

    /** Short browser · system label of a User-Agent for the profile list (no version numbers). */
    public static function label(string $ua): string
    {
        if ($ua === '') {
            return '';
        }
        $browser = match (true) {
            str_contains($ua, 'Edg/')                                   => 'Edge',
            str_contains($ua, 'OPR/')                                   => 'Opera',
            str_contains($ua, 'Firefox/')                               => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => 'Chrome',
            str_contains($ua, 'Safari/')                                => 'Safari',
            default                                                     => '',
        };
        $system = match (true) {
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Android')                             => 'Android',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'Windows')                             => 'Windows',
            str_contains($ua, 'CrOS')                                => 'ChromeOS',
            str_contains($ua, 'Linux')                               => 'Linux',
            default                                                  => '',
        };
        $label = implode(' · ', array_filter([$browser, $system]));
        return $label !== '' ? $label : mb_substr(preg_replace('/[^\x20-\x7E]/', '', $ua) ?? '', 0, 60);
    }

    /** Hash of what must not change while the trust lasts: the password hash and the 2FA setup. */
    private function stamp(int $userId): string
    {
        $stmt = $this->pdo->prepare('SELECT password FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $password = (string) $stmt->fetchColumn();
        $stmt = $this->pdo->prepare('SELECT id, created_at FROM users_2fa WHERE user_id = ? AND expires_at IS NULL ORDER BY id');
        $stmt->execute([$userId]);
        $setup = json_encode($stmt->fetchAll(PDO::FETCH_NUM));
        return hash('sha256', $userId . '|' . $password . '|' . $setup);
    }

    /** @return array{0: ?string, 1: string} selector (null = malformed) and token */
    private static function split(?string $cookie): array
    {
        if ($cookie === null || preg_match('/^([0-9a-f]{24})\.([0-9a-f]{64})$/', $cookie, $m) !== 1) {
            return [null, ''];
        }
        return [$m[1], $m[2]];
    }

    /** $expires: unix time, 1 = delete. */
    private function cookie(string $value, int $expires): string
    {
        $parts = [self::COOKIE . '=' . $value, 'Path=' . ($this->path !== '' ? $this->path : '/'), 'HttpOnly'];
        if ($expires === 1) {
            $parts[] = 'Expires=Thu, 01 Jan 1970 00:00:01 GMT';
            $parts[] = 'Max-Age=0';
        } else {
            $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT';
            $parts[] = 'Max-Age=' . max(0, $expires - ($this->clock)());
        }
        if ($this->secure) {
            $parts[] = 'Secure';
        }
        $parts[] = 'SameSite=Strict';
        return implode('; ', $parts);
    }

    private function ensure(): void
    {
        if (!$this->ready) {
            $this->pdo->exec(self::SCHEMA);
            $this->ready = true;
        }
    }
}
