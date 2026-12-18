<?php

declare(strict_types=1);

namespace Station0\Service;

use Delight\Auth\Auth;
use Delight\Auth\InvalidOneTimePasswordException;
use Delight\Auth\NotLoggedInException;
use Delight\Auth\TokenHash;
use Delight\Auth\TwoFactorMechanismAlreadyEnabledException;
use Delight\Auth\TwoFactorMechanismNotInitializedException;
use Delight\Auth\UserManager;
use Delight\Otp\Otp;
use Monolog\Logger;
use PDO;
use Station0\Support\Roles;
use Station0\Support\SecretBox;

/**
 * Two-factor sign-in (TOTP, RFC 6238) for admin accounts, stored in
 * Delight\Auth's 2FA tables: `users_2fa` (seed, `expires_at` NULL = on, a
 * time = setup pending until then) and `users_otps` (recovery codes with
 * `expires_at` NULL, used TOTP values as a short denylist).
 *
 * Delight still does the password step: an account with a `users_2fa` row
 * gets `SecondFactorRequiredException` and a pending sign-in in the session
 * (`UserManager::SESSION_FIELD_AWAITING_2FA_*`). Everything with the seed
 * happens here, because the seed is stored encrypted (`SecretBox`, prefix
 * `s0e1:`), which Delight cannot read:
 *  - setup (`start()` / `confirm()`) and the recovery codes;
 *  - the code check (`verify()`: ±1 time step, used codes denied, recovery
 *    codes spent) and the end of the sign-in (`completeSignIn()`: Delight's
 *    own `onLoginSuccessful()` + "remember me" cookie, reached through a
 *    bound closure — Delight has no public API for a sign-in after a code
 *    it did not check);
 *  - seeds written before 0.42 (plain Base32) are sealed by `sealStored()`
 *    and on first read;
 *  - "trust this device" (0.44, `TrustedDevices`): `completeTrusted()`
 *    ends a pending sign-in without a code for a trusted browser; turning
 *    2FA off and new recovery codes forget the account's devices.
 *
 * Without a key (no libsodium) seeds stay plain text, as before 0.42.
 * Changes are logged without secrets and reported to the account owner
 * through `$notify` (e-mail, `TwoFactorNotice`).
 */
final class TwoFactor
{
    /** Sign-in codes per pending account and window. */
    public const CODE_MAX    = 5;
    public const CODE_WINDOW = 900;

    /** Time steps accepted before / after the current one (30 s each). */
    public const WINDOW_STEPS = 1;

    /** Recovery codes per setup / renewal; at most this many left ⇒ warning on the profile. */
    public const RECOVERY_CODES = 6;
    public const RECOVERY_LOW   = 2;

    /** A setup not confirmed within this many seconds is dropped. */
    public const SETUP_TTL = 1800;

    /** Used codes stay on the denylist this long (longer than the window). */
    private const DENY_TTL = 900;

    private const TOTP = Auth::TWO_FACTOR_MECHANISM_TOTP;

    private bool $warnedKey = false;

    /**
     * @param \Closure(): Auth $auth
     * @param list<string>|bool $require  Config `admin.require2fa`: false, true (every admin account) or role names.
     * @param array<string, int> $rolesMap
     * @param ?\Closure(int, string, string, string): void $notify  (user id, event on | off | codes, by, how)
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly \Closure $auth,
        private readonly ?Logger $logger = null,
        private readonly array|bool $require = false,
        private readonly array $rolesMap = [],
        private readonly ?SecretBox $box = null,
        private readonly ?\Closure $notify = null,
        /** "Trust this device" (0.44); null = not offered. */
        private readonly ?TrustedDevices $trusted = null,
    ) {}

    public function trusted(): ?TrustedDevices
    {
        return $this->trusted?->enabled() ? $this->trusted : null;
    }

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

    /** Whether seeds are stored encrypted (a key and libsodium). */
    public function encrypts(): bool
    {
        return $this->box !== null;
    }

    /**
     * The setup in progress (secret not confirmed yet, `SETUP_TTL` from the
     * start), or null.
     *
     * @return array{secret: string, uri: string, expiresAt: int}|null
     */
    public function pending(int $userId, string $issuer, string $account): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, seed, expires_at FROM users_2fa WHERE user_id = ? AND mechanism = ? AND expires_at IS NOT NULL AND expires_at > ?');
        $stmt->execute([$userId, self::TOTP, time()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $secret = $row ? $this->readSeed((int) $row['id'], (string) $row['seed']) : null;
        if ($secret === null) {
            return null;
        }
        return [
            'secret'    => $secret,
            'uri'       => Otp::createTotpKeyUriForQrCode($issuer, $account, $secret),
            'expiresAt' => (int) $row['expires_at'],
        ];
    }

    /**
     * Start (or restart) the setup for an account: a new secret, stored
     * sealed, valid `SETUP_TTL` seconds.
     *
     * @throws TwoFactorMechanismAlreadyEnabledException
     */
    public function start(int $userId): void
    {
        if ($this->enabled($userId)) {
            throw new TwoFactorMechanismAlreadyEnabledException();
        }
        $this->cancel($userId);
        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$userId, self::TOTP, $this->storeSeed(Otp::createSecret(Otp::SHARED_SECRET_STRENGTH_HIGH)), time(), time() + self::SETUP_TTL]);
    }

    /** Drop a setup in progress of the account. */
    public function cancel(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM users_2fa WHERE user_id = ? AND mechanism = ? AND expires_at IS NOT NULL')
            ->execute([$userId, self::TOTP]);
    }

    /**
     * Confirm the setup of the signed-in account with a code from the app:
     * 2FA is on, new recovery codes (shown once; those of an earlier setup
     * are dropped), every other session and "remember me" cookie of the
     * account ends.
     *
     * @return list<string>
     * @throws InvalidOneTimePasswordException | TwoFactorMechanismNotInitializedException | TwoFactorMechanismAlreadyEnabledException
     */
    public function confirm(int $userId, string $code, ?int $now = null): array
    {
        if ($this->enabled($userId)) {
            throw new TwoFactorMechanismAlreadyEnabledException();
        }
        $pending = $this->pending($userId, 'x', 'x');
        if ($pending === null) {
            throw new TwoFactorMechanismNotInitializedException();
        }
        if (!self::codeMatches($pending['secret'], $code, $now)) {
            throw new InvalidOneTimePasswordException();
        }
        $codes = $this->transaction(function () use ($userId): array {
            $this->pdo->prepare('DELETE FROM users_otps WHERE user_id = ? AND mechanism = ?')->execute([$userId, self::TOTP]);
            $this->pdo->prepare('UPDATE users_2fa SET expires_at = NULL, created_at = ? WHERE user_id = ? AND mechanism = ?')
                ->execute([time(), $userId, self::TOTP]);
            return $this->insertRecoveryCodes($userId);
        });
        try {
            $auth = ($this->auth)();
            if ($auth->isLoggedIn() && $auth->getUserId() === $userId) {
                $auth->logOutEverywhereElse();
            }
        } catch (\Throwable) {
        }
        $this->logger?->info('Two-factor sign-in turned on', ['user' => $userId]);
        $this->notify($userId, 'on', '', 'profile');
        return $codes;
    }

    /**
     * New recovery codes for an account with 2FA on (the old ones stop
     * working). Ask for the password and a code first.
     *
     * @return list<string>
     */
    public function renewRecoveryCodes(int $userId, string $by = ''): array
    {
        if (!$this->enabled($userId)) {
            return [];
        }
        $codes = $this->transaction(function () use ($userId): array {
            $this->pdo->prepare('DELETE FROM users_otps WHERE user_id = ? AND mechanism = ? AND expires_at IS NULL')->execute([$userId, self::TOTP]);
            return $this->insertRecoveryCodes($userId);
        });
        $this->forgetDevices($userId, 'recovery-codes', $by);
        $this->logger?->info('Two-factor recovery codes renewed', ['user' => $userId, 'by' => $by]);
        $this->notify($userId, 'codes', $by, 'profile');
        return $codes;
    }

    /**
     * Whether $code is the account's current TOTP code (±1 step, not used
     * before) or one of its recovery codes. A match is spent: the TOTP value
     * goes on the denylist, a recovery code is deleted.
     */
    public function verify(int $userId, string $code, ?int $now = null): bool
    {
        $now ??= time();
        $code = self::normalize($code);
        if ($code === '') {
            return false;
        }
        $this->pdo->prepare('DELETE FROM users_otps WHERE user_id = ? AND mechanism = ? AND expires_at IS NOT NULL AND expires_at < ?')
            ->execute([$userId, self::TOTP, $now - self::DENY_TTL]);
        $stmt = $this->pdo->prepare('SELECT id, token, expires_at FROM users_otps WHERE selector = ? AND user_id = ?');
        $stmt->execute([self::selector($code, $userId), $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (preg_match('/^\d{6}$/', $code) === 1) {
            foreach ($rows as $row) {
                if ($row['expires_at'] !== null && TokenHash::verify($code, (string) $row['token'])) {
                    return false;   // used a moment ago
                }
            }
            $seed = $this->seed($userId);
            if ($seed === null || !self::codeMatches($seed, $code, $now)) {
                return false;
            }
            $this->deny($userId, $code, $now);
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
     * Finish a pending sign-in (the password step passed, Delight keeps the
     * account in the session) with a code: `verify()`, then Delight's own
     * sign-in bookkeeping (`Auth::onLoginSuccessful()`: new session id, last
     * login, the account's `force_logout` counter) and, when "remember me"
     * was ticked, its cookie (`createRememberDirective()`). Returns the
     * account id.
     *
     * @throws InvalidOneTimePasswordException | NotLoggedInException
     */
    public function completeSignIn(string $code, ?int $now = null): int
    {
        $userId = $this->pendingUserId();
        if ($userId === null) {
            throw new NotLoggedInException();
        }
        $auth = $this->signInAuth();
        if (!$this->verify($userId, $code, $now)) {
            throw new InvalidOneTimePasswordException();
        }
        return $this->finishSignIn($auth, $userId);
    }

    /**
     * Finish a pending sign-in without a code when $cookie trusts this
     * browser for the pending account (`TrustedDevices::check()`): the
     * password step passed, the device passed the code step within
     * `admin.trustDays`. Returns the account id, or null (ask for the code).
     */
    public function completeTrusted(?string $cookie): ?int
    {
        $userId = $this->pendingUserId();
        if ($userId === null || $this->trusted() === null || $cookie === null) {
            return null;
        }
        $auth = $this->signInAuth();
        if (!$this->trusted->check($cookie, $userId)) {
            return null;
        }
        $this->finishSignIn($auth, $userId);
        $this->logger?->info('Two-factor sign-in skipped on a trusted device', ['user' => $userId]);
        return $userId;
    }

    /**
     * Delight's own (non-public) sign-in method, checked before a code is
     * spent: a Delight update without it fails here, signed out.
     */
    private function signInAuth(): Auth
    {
        $auth = ($this->auth)();
        if (!method_exists($auth, 'onLoginSuccessful')) {
            $this->logger?->error('Two-factor sign-in: Delight\Auth has no onLoginSuccessful() — check the delight-im/auth version');
            throw new \RuntimeException('Two-factor sign-in cannot finish with this delight-im/auth version.');
        }
        return $auth;
    }

    /** Delight's sign-in bookkeeping + "remember me" for the pending account $userId. */
    private function finishSignIn(Auth $auth, int $userId): int
    {
        // Read before onLoginSuccessful(), which clears it.
        $duration = $_SESSION[UserManager::SESSION_FIELD_AWAITING_2FA_REMEMBER_DURATION] ?? null;
        $stmt = $this->pdo->prepare('SELECT email, username, status, roles_mask, force_logout FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            self::abandonPending();
            throw new NotLoggedInException();
        }
        (fn () => $this->onLoginSuccessful(
            $userId, $user['email'], $user['username'], $user['status'], $user['roles_mask'], $user['force_logout'], false,
        ))->call($auth);
        if (is_int($duration) && $duration > 0) {
            // "Remember me" is a convenience: when Delight's private method
            // is gone or fails, the account stays signed in without the cookie.
            try {
                if (!method_exists($auth, 'createRememberDirective')) {
                    throw new \RuntimeException('no createRememberDirective()');
                }
                (fn () => $this->createRememberDirective($userId, $duration))->call($auth);
            } catch (\Throwable $e) {
                $this->logger?->warning('Two-factor sign-in: no "remember me" cookie (' . $e->getMessage() . ')', ['user' => $userId]);
            }
        }
        return $userId;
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
     * console): the secret, a setup in progress and every recovery / used
     * code. The owner gets an e-mail when it was on.
     */
    public function disable(int $userId, string $by, string $how): bool
    {
        $was = $this->enabled($userId);
        $this->pdo->prepare('DELETE FROM users_2fa WHERE user_id = ?')->execute([$userId]);
        $this->pdo->prepare('DELETE FROM users_otps WHERE user_id = ?')->execute([$userId]);
        $this->forgetDevices($userId, '2fa-off:' . $how, $by);
        if ($was) {
            $this->logger?->warning('Two-factor sign-in turned off', ['user' => $userId, 'by' => $by, 'how' => $how]);
            $this->notify($userId, 'off', $by, $how);
        }
        return $was;
    }

    /**
     * Encrypt seeds stored as plain text (written before 0.42, or while no
     * key was available). Cheap when there is nothing to do; returns the
     * number of rows sealed.
     */
    public function sealStored(): int
    {
        if ($this->box === null) {
            return 0;
        }
        $stmt = $this->pdo->prepare("SELECT id, seed FROM users_2fa WHERE mechanism = ? AND seed IS NOT NULL AND seed <> '' AND seed NOT LIKE 's0e1:%'");
        $stmt->execute([self::TOTP]);
        $n = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $this->reseal((int) $row['id'], (string) $row['seed']);
            $n++;
        }
        if ($n > 0) {
            $this->logger?->info('Two-factor secrets encrypted', ['rows' => $n]);
        }
        return $n;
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
        $stmt = $this->pdo->prepare('SELECT id, seed FROM users_2fa WHERE user_id = ? AND mechanism = ? AND expires_at IS NULL');
        $stmt->execute([$userId, self::TOTP]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->readSeed((int) $row['id'], (string) $row['seed']) : null;
    }

    /** The plain seed of a row: opened, or (plain text from before) sealed on the way. */
    private function readSeed(int $rowId, string $stored): ?string
    {
        if ($stored === '') {
            return null;
        }
        if (!SecretBox::isSealed($stored)) {
            if ($this->box !== null) {
                $this->reseal($rowId, $stored);
            }
            return $stored;
        }
        $plain = $this->box?->open($stored);
        if ($plain === null && !$this->warnedKey) {
            $this->warnedKey = true;
            $this->logger?->error('Two-factor secret cannot be decrypted (key changed or missing: TWO_FACTOR_KEY / writable/2fa.key); the account signs in with a recovery code or needs a 2FA reset', ['row' => $rowId]);
        }
        return $plain;
    }

    private function storeSeed(string $plain): string
    {
        return $this->box?->seal($plain) ?? $plain;
    }

    private function reseal(int $rowId, string $plain): void
    {
        $this->pdo->prepare('UPDATE users_2fa SET seed = ? WHERE id = ? AND seed = ?')
            ->execute([$this->storeSeed($plain), $rowId, $plain]);
    }

    /** A used TOTP value: on the denylist for `DENY_TTL` (as Delight stores it). */
    private function deny(int $userId, string $code, int $now): void
    {
        $this->pdo->prepare('INSERT INTO users_otps (user_id, mechanism, single_factor, selector, token, expires_at) VALUES (?, ?, 0, ?, ?, ?)')
            ->execute([$userId, self::TOTP, self::selector($code, $userId), TokenHash::from($code), $now - 5]);
    }

    /** @return list<string> */
    private function insertRecoveryCodes(int $userId): array
    {
        $insert = $this->pdo->prepare('INSERT INTO users_otps (user_id, mechanism, single_factor, selector, token, expires_at) VALUES (?, ?, 0, ?, ?, NULL)');
        $codes  = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            // Same form as Delight's: 16 Base32 characters.
            $code = strtoupper((string) Otp::createSecret(Otp::SHARED_SECRET_STRENGTH_LOW));
            $insert->execute([$userId, self::TOTP, self::selector($code, $userId), TokenHash::from($code)]);
            $codes[] = $code;
        }
        return $codes;
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $work();
        }
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Revoke the account's trusted devices; never fails the change that asked for it. */
    public function forgetDevices(int $userId, string $reason, string $by = ''): void
    {
        if ($this->trusted === null) {
            return;
        }
        try {
            $this->trusted->forget($userId, $reason, $by);
        } catch (\Throwable $e) {
            $this->logger?->warning('Trusted devices not forgotten', ['user' => $userId, 'reason' => $reason, 'error' => $e->getMessage()]);
        }
    }

    private function notify(int $userId, string $event, string $by, string $how): void
    {
        if ($this->notify === null) {
            return;
        }
        try {
            ($this->notify)($userId, $event, $by, $how);
        } catch (\Throwable $e) {
            $this->logger?->warning('Two-factor notice not sent', ['user' => $userId, 'event' => $event, 'error' => $e->getMessage()]);
        }
    }

    /** Delight's lookup key of a one-time code (`Auth::createSelectorForOneTimePassword()`, private there). */
    private static function selector(string $code, int $userId): string
    {
        return substr(sha1($userId . '#' . $code), 0, 24);
    }
}
