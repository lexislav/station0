<?php

declare(strict_types=1);

namespace Station0\Service;

use Delight\Auth\TokenHash;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * Links an admin sends to another account (container service,
 * `UserController`): a password-reset link, or an invitation to a new
 * account created without a password.
 *
 * - **Admin accounts** (a role in `admin.roles`): a Delight reset token in
 *   `users_resets` — the same row `Auth::forgotPassword()` writes — so the
 *   link opens the existing `{adminPath}/reset-password` form, and
 *   `Auth::resetPassword()` checks it, ends the account's other sessions and
 *   remember cookies. Written here rather than through `forgotPassword()`:
 *   that one throttles per client IP (4 a week), which would let one admin
 *   helping a few people lock the self-service form for the whole office.
 *   The limit is `UserController`'s own (`RateLimiter`, per target account).
 * - **Members**: a one-time sign-in link (`LoginLinks`) to
 *   `{loginPath}/link`, mailed through `MemberLinkMail` (the site's
 *   `emails/login-link.twig` when present). None without `access.loginPath`.
 *
 * Links work once; a reset expires after `RESET_TTL` (6 h, like the
 * self-service reset), an invitation after `INVITE_TTL` (72 h). The token is
 * never logged. A mail that cannot be sent withdraws its link and throws.
 */
final class AccountLinks
{
    public const RESET_TTL  = 6 * 3600;
    public const INVITE_TTL = 72 * 3600;

    /**
     * @param list<string> $adminRoles  role names that enter the admin (expanded `admin.roles`)
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly LoginLinks $loginLinks,
        private readonly MailerService $mailer,
        private readonly MemberLinkMail $memberMail,
        private readonly LoggerInterface $logger,
        private readonly array $adminRoles,
        private readonly string $baseUrl,
        private readonly string $adminPath,
        private readonly ?string $loginPath,
        private readonly array $lang = [],
    ) {}

    /**
     * Which link the account gets: `admin` (reset form in the admin),
     * `member` (sign-in link on the site) or null (a member while the site
     * has no `access.loginPath`).
     *
     * @param array{roles: list<string>} $user
     */
    public function kindOf(array $user): ?string
    {
        if (array_intersect($user['roles'], $this->adminRoles) !== []) {
            return 'admin';
        }
        return $this->loginPath !== null ? 'member' : null;
    }

    /**
     * Issue a link for $user and mail it.
     *
     * @param array{id: int, email: string, username?: ?string, roles: list<string>} $user
     * @param string $by  who sent it (for the log)
     * @return array{kind: string, expires: int}
     * @throws \RuntimeException when the account gets no link (see kindOf()), resets are disabled for it, or the mail fails
     */
    public function send(array $user, bool $invite = false, string $by = ''): array
    {
        $kind = $this->kindOf($user);
        $ttl  = $invite ? self::INVITE_TTL : self::RESET_TTL;
        $context = ['user' => $user['id'], 'email' => $user['email'], 'kind' => $kind, 'invite' => $invite, 'by' => $by];

        if ($kind === 'admin') {
            [$selector, $token, $expires] = $this->issueReset($user['id'], $ttl);
            $url = rtrim($this->baseUrl, '/') . $this->adminPath . '/reset-password?selector=' . rawurlencode($selector)
                . '&token=' . rawurlencode($token) . ($invite ? '&invite=1' : '');
            $withdraw = fn () => $this->pdo->prepare('DELETE FROM users_resets WHERE selector = ?')->execute([$selector]);
            $mail = fn () => $this->mailer->send($user['email'], ...$this->adminMail($url, $invite));
        } elseif ($kind === 'member') {
            $link    = $this->loginLinks->create($user['id'], $ttl);
            $expires = $link['expires'];
            $url = rtrim($this->baseUrl, '/') . $this->loginPath . '/link?selector=' . rawurlencode($link['selector'])
                . '&token=' . rawurlencode($link['token']);
            $withdraw = fn () => $this->loginLinks->consume($link['selector'], $link['token']);
            $mail = fn () => $this->memberMail->send($user, $url, intdiv($ttl, 60), $invite);
        } else {
            throw new \RuntimeException('No sign-in page for members (access.loginPath).');
        }

        try {
            $mail();
        } catch (\Throwable $e) {
            $withdraw();
            $this->logger->error('Account link e-mail failed: ' . $e->getMessage(), $context);
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
        $this->logger->info($invite ? 'Invitation link sent.' : 'Password reset link sent by an admin.', $context);
        return ['kind' => $kind, 'expires' => $expires];
    }

    /** @return array{string, string, int} selector, token, expiry */
    private function issueReset(int $userId, int $ttl): array
    {
        $stmt = $this->pdo->prepare('SELECT resettable FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $resettable = $stmt->fetchColumn();
        if ($resettable === false) {
            throw new \RuntimeException('Unknown account.');
        }
        if ((int) $resettable !== 1) {
            throw new \RuntimeException('Password reset is disabled for this account.');
        }
        $now = time();
        $this->pdo->prepare('DELETE FROM users_resets WHERE expires < ?')->execute([$now]);
        $selector = self::random();
        $token    = self::random();
        $expires  = $now + $ttl;
        $this->pdo->prepare('INSERT INTO users_resets (user, selector, token, expires) VALUES (?, ?, ?, ?)')
            ->execute([$userId, $selector, TokenHash::from($token), $expires]);
        return [$selector, $token, $expires];
    }

    /** @return array{string, string} subject, HTML body */
    private function adminMail(string $url, bool $invite): array
    {
        $p = $invite ? 'email_invite_' : 'email_admin_reset_';
        return [
            $this->t($p . 'subject'),
            '<p>' . htmlspecialchars($this->t($p . 'intro')) . '</p>'
                . '<p><a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($url) . '</a></p>'
                . '<p>' . htmlspecialchars($this->t($p . 'ignore')) . '</p>',
        ];
    }

    /** 20 URL-safe characters, like Delight's own selector / token. */
    private static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(15)), '+/', '-_'), '=');
    }

    private function t(string $key): string
    {
        return $this->lang[$key] ?? $key;
    }
}
