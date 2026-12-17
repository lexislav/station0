<?php

declare(strict_types=1);

namespace Station0\Service;

use Delight\Auth\Auth;
use Delight\Auth\TokenHash;
use Delight\Auth\UserManager;
use Delight\Otp\Otp;
use Monolog\Logger;
use PDO;
use Station0\Support\Roles;

/**
 * Two-factor sign-in (TOTP, RFC 6238) for admin accounts, on top of
 * Delight\Auth's own 2FA: its tables `users_2fa` (seed, `expires_at` NULL =
 * enabled, a time = setup pending until then) and `users_otps` (recovery
 * codes with `expires_at` NULL, used TOTP values as a short denylist), its
 * pending sign-in state in the session and its "remember me" cookie, which
 * is only set once the second step is done.
 *
 * What this class adds around it:
 *  - a ±1 time step window (Delight checks ±2) — `codeMatches()`;
 *  - `verify()` for actions of a signed-in user (turning 2FA off);
 *  - `disable()` drops the recovery codes too (Delight's own disable keeps
 *    them, and they would come back to life with the next setup);
 *  - status for the profile and the users list, the `admin.require2fa` policy.
 *
 * The seed is stored as Delight stores it (Base32, not encrypted) — see
 * `TODO/auth-2fa-followups.md`.
 */
final class TwoFactor
{
    /** Sign-in codes per pending account and window (on top of Delight's own throttle). */
    public const CODE_MAX    = 5;
    public const CODE_WINDOW = 900;

    /** Time steps accepted before / after the current one (30 s each). */
    public const WINDOW_STEPS = 1;

    private const TOTP = Auth::TWO_FACTOR_MECHANISM_TOTP;

    /**
     * @param \Closure(): Auth $auth
     * @param list<string>|bool $require  Config `admin.require2fa`: false, true (every admin account) or role names.
     * @param array<string, int> $rolesMap
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly \Closure $auth,
        private readonly ?Logger $logger = null,
        private readonly array|bool $require = false,
        private readonly array $rolesMap = [],
    ) {}

    public function enabled(int $userId): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM users_2fa WHERE user_id = ? AND mechanism = ? AND expires_at IS NULL');
        $stmt->execute([$userId, self::TOTP]);
        return (int) $stmt->fetchColumn() > 0;
    }

    /** @return array<int, true> Ids of the accounts with 2FA on. */
    public function enabledIds(): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT user_id FROM users_2fa WHERE mechanism = ? AND expires_at IS NULL');
        $stmt->execute([self::TOTP]);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** Unused recovery codes of the account. */
    public function recoveryLeft(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM users_otps WHERE user_id = ? AND mechanism = ? AND expires_at IS NULL');
        $stmt->execute([$userId, self::TOTP]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * The setup in progress (secret not confirmed yet, 30 minutes from the
     * start), or null.
     *
     * @return array{secret: string, uri: string, expiresAt: int}|null
     */
    public function pending(int $userId, string $issuer, string $account): ?array
    {
        $stmt = $this->pdo->prepare('SELECT seed, expires_at FROM users_2fa WHERE user_id = ? AND mechanism = ? AND expires_at IS NOT NULL AND expires_at > ?');
        $stmt->execute([$userId, self::TOTP, time()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $secret = (string) $row['seed'];
        return [
            'secret'    => $secret,
            'uri'       => Otp::createTotpKeyUriForQrCode($issuer, $account, $secret),
            'expiresAt' => (int) $row['expires_at'],
        ];
    }

    /**
     * Start (or restart) the setup for the signed-in account: a new secret.
     * Delight throttles this per account (a few per hour).
     *
     * @return array{secret: string, uri: string}
     */
    public function start(string $issuer): array
    {
        [$uri, $secret] = ($this->auth)()->prepareTwoFactorViaTotp($issuer);
        return ['secret' => (string) $secret, 'uri' => (string) $uri];
    }

    /** Drop a setup in progress of the account. */
    public function cancel(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM users_2fa WHERE user_id = ? AND mechanism = ? AND expires_at IS NOT NULL')
            ->execute([$userId, self::TOTP]);
    }

    /**
     * Confirm the setup of the signed-in account with a code from the app:
     * 2FA is on, the recovery codes come back (shown once), every other
     * session and "remember me" cookie of the account ends.
     *
     * @return list<string>
     * @throws \Delight\Auth\InvalidOneTimePasswordException | \Delight\Auth\TwoFactorMechanismNotInitializedException | \Delight\Auth\TooManyRequestsException
     */
    public function confirm(int $userId, string $code): array
    {
        $pending = $this->pending($userId, 'x', 'x');
        // Same ±1 window as at sign-in; Delight itself would accept ±2.
        if ($pending !== null && !self::codeMatches($pending['secret'], $code)) {
            throw new \Delight\Auth\InvalidOneTimePasswordException();
        }
        $auth = ($this->auth)();
        // Recovery codes of an earlier setup must not come back to life.
        $this->pdo->prepare('DELETE FROM users_otps WHERE user_id = ? AND mechanism = ?')->execute([$userId, self::TOTP]);
        $codes = $auth->enableTwoFactorViaTotp($code);
        try {
            $auth->logOutEverywhereElse();
        } catch (\Throwable) {
        }
        $this->logger?->info('Two-factor sign-in turned on', ['user' => $userId]);
        return array_values(array_map('strval', $codes));
    }

    /**
     * Whether $code is the account's current TOTP code (±1 step, not used
     * before) or one of its recovery codes. A match is spent: the TOTP value
     * goes on Delight's denylist, a recovery code is deleted.
     */
    public function verify(int $userId, string $code, ?int $now = null): bool
    {
        $now ??= time();
        $code = self::normalize($code);
        if ($code === '') {
            return false;
        }
        $selector = self::selector($code, $userId);
        $stmt = $this->pdo->prepare('SELECT id, token, expires_at FROM users_otps WHERE selector = ? AND user_id = ?');
        $stmt->execute([$selector, $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (preg_match('/^\d{6}$/', $code) === 1) {
            foreach ($rows as $row) {
                if ($row['expires_at'] !== null && TokenHash::verify($code, (string) $row['token'])) {
                    return false;   // used a moment ago (denylist, like Delight's sign-in)
                }
            }
            $seed = $this->seed($userId);
            if ($seed === null || !self::codeMatches($seed, $code, $now)) {
                return false;
            }
            $this->pdo->prepare('INSERT INTO users_otps (user_id, mechanism, single_factor, selector, token, expires_at) VALUES (?, ?, 0, ?, ?, ?)')
                ->execute([$userId, self::TOTP, $selector, TokenHash::from($code), $now - 5]);
            return true;
        }

        foreach ($rows as $row) {
            if ($row['expires_at'] === null && TokenHash::verify($code, (string) $row['token'])) {
                $this->pdo->prepare('DELETE FROM users_otps WHERE id = ?')->execute([(int) $row['id']]);
                return true;
            }
        }
        return false;
    }

    /**
     * The second step of a pending sign-in, before Delight sees the code: a
     * six-digit code must match within ±1 step. Recovery codes (16
     * characters) pass through to Delight. False when nothing is pending.
     */
    public function precheck(string $code, ?int $now = null): bool
    {
        $userId = $this->pendingUserId();
        if ($userId === null) {
            return false;
        }
        $code = self::normalize($code);
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return $code !== '';
        }
        $seed = $this->seed($userId);
        return $seed !== null && self::codeMatches($seed, $code, $now);
    }

    /**
     * Finish a pending sign-in with $code (Delight checks it, spends it and
     * signs in). Delight 9.0.0 clears the pending "remember me" duration in
     * `onLoginSuccessful()` before it would use it, so the cookie is never
     * set after the second step; when Delight did not create one, it is
     * created here through Delight's own (private) method — same token
     * format, same cookie.
     *
     * @throws \Delight\Auth\InvalidOneTimePasswordException | \Delight\Auth\NotLoggedInException | \Delight\Auth\TooManyRequestsException
     */
    public function completeSignIn(string $code): void
    {
        $userId   = $this->pendingUserId();
        $duration = $_SESSION[UserManager::SESSION_FIELD_AWAITING_2FA_REMEMBER_DURATION] ?? null;
        $before   = $userId !== null ? $this->rememberedCount($userId) : 0;

        $auth = ($this->auth)();
        $auth->provideOneTimePasswordAsSecondFactor($code);

        if ($userId !== null && is_int($duration) && $duration > 0 && $this->rememberedCount($userId) === $before) {
            (fn (int $id, int $seconds) => $this->createRememberDirective($id, $seconds))->call($auth, $userId, $duration);
        }
    }

    private function rememberedCount(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM users_remembered WHERE "user" = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /** The account that passed the password step and waits for its code. */
    public function pendingUserId(): ?int
    {
        $until = (int) ($_SESSION[UserManager::SESSION_FIELD_AWAITING_2FA_UNTIL] ?? 0);
        $id    = (int) ($_SESSION[UserManager::SESSION_FIELD_AWAITING_2FA_USER_ID] ?? 0);
        return $until >= time() && $id > 0 ? $id : null;
    }

    /** Forget a pending sign-in (back to the password form). */
    public static function abandonPending(): void
    {
        unset(
            $_SESSION[UserManager::SESSION_FIELD_AWAITING_2FA_UNTIL],
            $_SESSION[UserManager::SESSION_FIELD_AWAITING_2FA_USER_ID],
            $_SESSION[UserManager::SESSION_FIELD_AWAITING_2FA_REMEMBER_DURATION],
        );
    }

    /**
     * Turn 2FA off for an account (its own choice, an admin's reset, the
     * console): the secret, a setup in progress and every recovery / used code.
     */
    public function disable(int $userId, string $by, string $how): bool
    {
        $was = $this->enabled($userId);
        $this->pdo->prepare('DELETE FROM users_2fa WHERE user_id = ?')->execute([$userId]);
        $this->pdo->prepare('DELETE FROM users_otps WHERE user_id = ?')->execute([$userId]);
        if ($was) {
            $this->logger?->warning('Two-factor sign-in turned off', ['user' => $userId, 'by' => $by, 'how' => $how]);
        }
        return $was;
    }

    /**
     * Whether the site's policy (`admin.require2fa`) asks this account to use
     * 2FA: true = every account entering the admin, a list = accounts with
     * one of those roles or a role above it.
     *
     * @param list<string> $held role names of the account
     */
    public function required(array $held): bool
    {
        if ($this->require === true) {
            return true;
        }
        if ($this->require === false || $this->require === []) {
            return false;
        }
        foreach ($this->require as $role) {
            if (isset($this->rolesMap[$role]) && Roles::allows($held, (string) $role, $this->rolesMap)) {
                return true;
            }
        }
        return false;
    }

    /** Whether any policy is configured (cheap check before the role lookup). */
    public function hasPolicy(): bool
    {
        return $this->require === true || (is_array($this->require) && $this->require !== []);
    }

    /** TOTP code check, ±WINDOW_STEPS steps of 30 s, SHA-1, six digits (RFC 6238 defaults). */
    public static function codeMatches(string $secret, string $code, ?int $now = null): bool
    {
        $code = self::normalize($code);
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }
        try {
            return Otp::verifyTotp($secret, $code, self::WINDOW_STEPS, self::WINDOW_STEPS, $now ?? time());
        } catch (\Throwable) {
            return false;
        }
    }

    /** As Delight reads a code: letters and digits only, upper case. */
    public static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($code)));
    }

    /** Recovery code for display: 16 characters in groups of four. */
    public static function format(string $code): string
    {
        return implode('-', str_split($code, 4));
    }

    private function seed(int $userId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT seed FROM users_2fa WHERE user_id = ? AND mechanism = ? AND expires_at IS NULL');
        $stmt->execute([$userId, self::TOTP]);
        $seed = $stmt->fetchColumn();
        return is_string($seed) && $seed !== '' ? $seed : null;
    }

    /** Delight's lookup key of a one-time code (`Auth::createSelectorForOneTimePassword()`, private there). */
    private static function selector(string $code, int $userId): string
    {
        return substr(sha1($userId . '#' . $code), 0, 24);
    }
}
