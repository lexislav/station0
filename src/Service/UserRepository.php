<?php

declare(strict_types=1);

namespace Station0\Service;

use Delight\Auth\Auth;
use Delight\Auth\PasswordHash;
use PDO;

final class UserRepository
{
    public function __construct(
        private readonly Auth $auth,
        private readonly PDO $pdo,
        private readonly array $rolesMap,
        private readonly ?UserPrefs $prefs = null,
        /** Trusted 2FA devices end with a password change and the account. */
        private readonly ?TrustedDevices $trusted = null,
    ) {}

    /**
     * @return array{id:int, email:string, username:?string, created_at:int, last_login:?int, roles:string[]}[]
     */
    public function all(): array
    {
        $stmt = $this->pdo->query('SELECT id, email, username, registered, last_login, roles_mask FROM users ORDER BY id');
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(fn ($r) => [
            'id' => (int) $r['id'],
            'email' => (string) $r['email'],
            'username' => $r['username'] !== null ? (string) $r['username'] : null,
            'created_at' => (int) $r['registered'],
            'last_login' => $r['last_login'] !== null ? (int) $r['last_login'] : null,
            'roles' => $this->maskToNames((int) $r['roles_mask']),
        ], $rows);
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

    public function delete(int $id): void
    {
        $this->auth->admin()->deleteUserById($id);
        $this->prefs?->forget($id);
        $this->forgetDevices($id, 'account-deleted');
    }

    public function setPassword(int $id, string $newPassword): void
    {
        $this->auth->admin()->changePasswordForUserById($id, $newPassword);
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
     * @return array{id:int, email:string, username:?string, created_at:int, last_login:?int, roles:string[]}|null
     */
    public function find(int $id): ?array
    {
        foreach ($this->all() as $user) {
            if ($user['id'] === $id) {
                return $user;
            }
        }
        return null;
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
