<?php

declare(strict_types=1);

namespace Station0\Service;

use PDO;
use Psr\Log\LoggerInterface;

/**
 * The e-mail telling an account owner that two-factor sign-in changed on
 * their account: turned on, turned off (by themselves, an administrator or
 * the console) or new recovery codes. "If this was not you" is the point —
 * someone with the password and a session could otherwise switch it
 * quietly. Texts: admin lang `email_2fa_*`; no codes or secrets in it.
 *
 * Never throws: an unknown account, an invalid sender or a mail failure is
 * logged (`app.log`) and dropped. Web requests send it after the response
 * (`Bootstrap` wires it through `AfterResponse`).
 */
final class TwoFactorNotice
{
    public const EVENTS = ['on', 'off', 'codes'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly MailerService $mailer,
        private readonly ?LoggerInterface $logger = null,
        private readonly array $lang = [],
        private readonly string $siteName = '',
        private readonly string $adminUrl = '',
    ) {}

    /** @param string $how profile | users-reset | console */
    public function send(int $userId, string $event, string $by = '', string $how = ''): void
    {
        if (!in_array($event, self::EVENTS, true)) {
            return;
        }
        try {
            $stmt = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $email = (string) $stmt->fetchColumn();
            if ($email === '') {
                return;
            }
            $site    = $this->siteName !== '' ? $this->siteName : 'Station0';
            $subject = sprintf($this->t('email_2fa_' . $event . '_subject'), $site);
            $what    = match (true) {
                $event === 'off' && $how === 'users-reset' => sprintf($this->t('email_2fa_off_by_admin'), $site, $by),
                $event === 'off' && $how === 'console'     => sprintf($this->t('email_2fa_off_by_console'), $site),
                default                                     => sprintf($this->t('email_2fa_' . $event . '_intro'), $site),
            };
            $body = '<p>' . htmlspecialchars($what) . '</p>'
                . '<p>' . htmlspecialchars(sprintf($this->t('email_2fa_when'), date('Y-m-d H:i T'))) . '</p>'
                . '<p>' . htmlspecialchars($this->t('email_2fa_not_you')) . '</p>'
                . ($this->adminUrl !== ''
                    ? '<p><a href="' . htmlspecialchars($this->adminUrl) . '">' . htmlspecialchars($this->adminUrl) . '</a></p>'
                    : '');
            $this->mailer->send($email, $subject, $body);
            $this->logger?->info('Two-factor notice sent', ['user' => $userId, 'event' => $event]);
        } catch (\Throwable $e) {
            $this->logger?->warning('Two-factor notice not sent: ' . $e->getMessage(), ['user' => $userId, 'event' => $event]);
        }
    }

    private function t(string $key): string
    {
        return (string) ($this->lang[$key] ?? $key);
    }
}
