<?php

declare(strict_types=1);

namespace Station0\Service;

use Delight\Auth\Auth;
use Delight\Auth\PasswordHash;
use Delight\Auth\Status;
use PDO;
use Station0\Support\Sqlite;

/**
 * Accounts (Delight's `users` table), admins and members alike.
 *
 * Suspended = `users.status` other than `Status::NORMAL` (the admin sets
 * `Status::SUSPENDED`): the account and everything it made stays, but it
 * cannot sign in anywhere and what was signed in ends (`setSuspended()`).
 * Checked by `AuthController::login()`, `TwoFactor`, `PasswordReset`,
 * `Members` / `Visitor`; a running admin session ends with its next request
 * (`force_logout`, read on every request — Bootstrap's Auth).
 *
 * `delete()` is the one way an account goes (admin and member self-delete):
 * every row about it, then the `user.deleted` event.
 */
final class UserRepository
{
    public const USERNAME_MAX = 100;

    public function __construct(
        private readonly Auth $auth,
        private readonly PDO $pdo,
        private readonly array $rolesMap,
        private readonly ?UserPrefs $prefs = null,
        /** Trusted 2FA devices end with a password change and the account. */
        private readonly ?TrustedDevices $trusted = null,
        private readonly ?PassStore $passes = null,
        private readonly ?LoginLinks $links = null,
        private readonly ?RateLimiter $limiter = null,
        /** @var ?\Closure(array): void  Called after an account was deleted (event `user.deleted`). */
        private readonly ?\Closure $onDeleted = null,
        private readonly ?EmailChanges $emailChanges = null,
    ) {}

    private const COLUMNS = 'id, email, username, registered, last_login, roles_mask, status';

    /**
     * @return array{id:int, email:string, username:?string, created_at:int, last_login:?int, roles:string[], suspended:bool}[]
     */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT ' . self::COLUMNS . ' FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map($this->row(...), $rows);
    }

    private function row(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'email' => (string) $r['email'],
            'username' => $r['username'] !== null ? (string) $r['username'] : null,
            'created_at' => (int) $r['registered'],
            'last_login' => $r['last_login'] !== null ? (int) $r['last_login'] : null,
            'roles' => $this->maskToNames((int) $r['roles_mask']),
            'suspended' => (int) $r['status'] !== Status::NORMAL,
        ];
    }

    public function hasAny(): bool
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
    }

    public function create(string $email, string $password, string $roleName, string $username): int
    {
        if (!isset($this->rolesMap[$roleName])) {
            throw new \InvalidArgumentException("Unknown role: {$roleName}");
        }
        $userId = $this->auth->admin()->createUser($email, $password, $username);
        $this->auth->admin()->addRoleForUserById($userId, $this->rolesMap[$roleName]);
        return $userId;
    }

    /**
     * Delete the account and every row about it: Delight's tables (audit log
     * included), visitor passes, sign-in links, preferences, trusted devices
     * and the rate limits kept under its e-mail or id. Content it wrote
     * stays (`CreatedBy:` holds only the id; ids are never reused). Then the
     * event `user.deleted` — `$by` = `admin` | `self`. False = no such account.
     */
    public function delete(int $id, string $by = 'admin'): bool
    {
        $user = $this->find($id);
        if ($user === null) {
            return false;
        }
        Sqlite::transaction($this->pdo, function () use ($id): void {
            $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
            foreach (['users_remembered' => 'user', 'users_resets' => 'user', 'users_confirmations' => 'user_id',
                      'users_2fa' => 'user_id', 'users_otps' => 'user_id', 'users_audit_log' => 'user_id'] as $table => $column) {
                if ($this->hasTable($table)) {
                    $this->pdo->prepare("DELETE FROM {$table} WHERE {$column} = ?")->execute([$id]);
                }
            }
            $this->passes?->deleteForUser($id);
            $this->links?->deleteForUser($id);
            $this->emailChanges?->deleteForUser($id);
            $this->prefs?->forget($id);
        });
        $this->forgetDevices($id, 'account-deleted');
        $mail = mb_strtolower($user['email']);
        foreach ([
            'member-login:email:' . $mail, 'member-link:email:' . sha1($mail), 'admin-forgot:mail:' . sha1($mail),
            'member-delete:' . $id, 'member-email:' . $id, 'member-email:to:' . sha1($mail), 'admin-reset:' . $id, 'admin-password:' . $id, 'admin-2fa:' . $id,
            'admin-2fa-start:' . $id, 'admin-2fa-setup:' . $id, 'admin-2fa-off:' . $id, 'admin-2fa-codes:' . $id,
            'admin-mail-test:' . $id,
        ] as $key) {
            $this->limiter?->reset($key);
        }
        if ($this->onDeleted !== null) {
            ($this->onDeleted)([
                'user_id'  => $id,
                'email'    => $user['email'],
                'username' => $user['username'],
                'roles'    => $user['roles'],
                'by'       => $by,
            ]);
        }
        return true;
    }

    /** Tables of a database made by an older delight-im/auth may be missing. */
    private function hasTable(string $table): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Suspend an account, or let it in again. Suspending ends everything it
     * has open: admin sessions and remember cookies, visitor passes, unused
     * reset / sign-in links, trusted devices.
     */
    public function setSuspended(int $id, bool $suspended): void
    {
        Sqlite::transaction($this->pdo, function () use ($id, $suspended): void {
            $this->pdo->prepare('UPDATE users SET status = ? WHERE id = ?')
                ->execute([$suspended ? Status::SUSPENDED : Status::NORMAL, $id]);
            if ($suspended) {
                $this->pdo->prepare('UPDATE users SET force_logout = force_logout + 1 WHERE id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE FROM users_remembered WHERE user = ?')->execute([$id]);
                $this->passes?->deleteForUser($id);
                $this->dropLinks($id);
            }
        });
        if ($suspended) {
            $this->forgetDevices($id, 'account-suspended');
        }
    }

    public function isSuspended(int $id): bool
    {
        return $this->find($id)['suspended'] ?? false;
    }

    /**
     * Change user name, e-mail and (unless null) the role. The caller checks
     * the values (`usernameTaken()`, `emailTaken()`) and who may do it. Links
     * mailed to an old address stop working.
     */
    public function update(int $id, ?string $username, string $email, ?string $role = null): void
    {
        if ($role !== null && !isset($this->rolesMap[$role])) {
            throw new \InvalidArgumentException("Unknown role: {$role}");
        }
        Sqlite::transaction($this->pdo, function () use ($id, $username, $email, $role): void {
            $stmt = $this->pdo->prepare('SELECT email, roles_mask FROM users WHERE id = ?');
            $stmt->execute([$id]);
            $before = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new \RuntimeException('Unknown account.');
            }
            $mask = (int) $before['roles_mask'];
            if ($role !== null) {
                $known = array_reduce($this->rolesMap, static fn (int $all, int $bit): int => $all | $bit, 0);
                $mask  = ($mask & ~$known) | $this->rolesMap[$role];
            }
            $this->pdo->prepare('UPDATE users SET username = ?, email = ?, roles_mask = ? WHERE id = ?')
                ->execute([$username, $email, $mask, $id]);
            if (mb_strtolower($email) !== mb_strtolower((string) $before['email'])) {
                $this->dropLinks($id);
            }
        });
    }

    public function emailTaken(string $email, int $exceptId = 0): bool
    {
        return $this->taken('email', $email, $exceptId);
    }

    public function usernameTaken(string $username, int $exceptId = 0): bool
    {
        return $this->taken('username', $username, $exceptId);
    }

    private function taken(string $column, string $value, int $exceptId): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM users WHERE {$column} = ? AND id <> ?");
        $stmt->execute([$value, $exceptId]);
        return $stmt->fetchColumn() !== false;
    }

    /** Unused password-reset, sign-in and new-address links of the account stop working. */
    private function dropLinks(int $id): void
    {
        $this->pdo->prepare('DELETE FROM users_resets WHERE user = ?')->execute([$id]);
        $this->links?->deleteForUser($id);
        $this->emailChanges?->deleteForUser($id);
    }

    public function setPassword(int $id, string $newPassword): void
    {
        $this->auth->admin()->changePasswordForUserById($id, $newPassword);
        $this->emailChanges?->deleteForUser($id);
        $this->forgetDevices($id, 'password');
    }

    /** Revoke the account's trusted 2FA devices (never fails the caller). */
    public function forgetDevices(int $id, string $reason, string $by = ''): void
    {
        try {
            $this->trusted?->forget($id, $reason, $by);
        } catch (\Throwable) {
        }
    }

    /**
     * One account by id (same shape as all()), null when missing.
     *
     * @return array{id:int, email:string, username:?string, created_at:int, last_login:?int, roles:string[], suspended:bool}|null
     */
    public function find(int $id): ?array
    {
        return $this->findBy('id', $id);
    }

    public function findByEmail(string $email): ?array
    {
        return $this->findBy('email', $email);
    }

    private function findBy(string $column, int|string $value): ?array
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM users WHERE {$column} = ?");
        $stmt->execute([$value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->row($row) : null;
    }

    /**
     * Whether $password is the account's current password. Delight\Auth
     * stores `$pa01`-prefixed (HMAC-SHA-512 prehash) bcrypt hashes;
     * `PasswordHash::verify()` reads those and plain `password_hash()` rows.
     */
    public function verifyPassword(int $id, string $password): bool
    {
        $stmt = $this->pdo->prepare('SELECT password FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $hash = $stmt->fetchColumn();
        return is_string($hash) && $hash !== '' && PasswordHash::verify($password, $hash);
    }

    /**
     * Set the account's password (the profile page — the user proved the
     * old one). Hashed the way Delight\Auth does (`PasswordHash::from()`).
     */
    public function updatePassword(int $id, string $newPassword): void
    {
        $this->pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
            ->execute([PasswordHash::from($newPassword), $id]);
        $this->emailChanges?->deleteForUser($id);
        $this->forgetDevices($id, 'password');
    }

    /**
     * End every other session and "remember me" cookie of the signed-in
     * account $id (after a password change): Delight's
     * `logOutEverywhereElse()` — the account's `force_logout` counter goes
     * up, its remember tokens are deleted, this session keeps going with a
     * new id (and a new cookie when it had one). No-op for another account.
     */
    public function endOtherSessions(int $id): bool
    {
        try {
            if ($this->auth->isLoggedIn() && (int) $this->auth->getUserId() === $id) {
                $this->auth->logOutEverywhereElse();
                return true;
            }
        } catch (\Throwable) {
            // The password is changed either way; never fail the request here.
        }
        return false;
    }

    /** @return string[] */
    private function maskToNames(int $mask): array
    {
        $out = [];
        foreach ($this->rolesMap as $name => $value) {
            if (($mask & $value) === $value) {
                $out[] = $name;
            }
        }
        return $out;
    }
}
