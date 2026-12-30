<?php

declare(strict_types=1);

namespace Station0\Service;

use Slim\Views\Twig;

/**
 * The e-mail carrying a member's one-time sign-in link — shared by the
 * self-service request (`MemberAuthController`) and the links an admin sends
 * (`AccountLinks`), so both use the same texts — and the two mails of an
 * address change (`sendEmailChange()`, `sendEmailChanged()`).
 *
 * The site's `emails/login-link.twig` (blocks `subject`, `body`) wins when it
 * exists; it gets `url`, `minutes`, `member`, `site` and `invite` (true for an
 * invitation to a new account). Otherwise the admin lang strings
 * `member_link_*` / `member_invite_*`.
 */
final class MemberLinkMail
{
    public function __construct(
        private readonly MailerService $mailer,
        private readonly Twig $twig,
        private readonly array $lang,
        private readonly string $siteName,
        private readonly string $templatesPath,
    ) {}

    /** @param array{email: string} $member  Throws when the mail cannot be sent. */
    public function send(array $member, string $url, int $minutes, bool $invite = false): void
    {
        $vars = ['url' => $url, 'member' => $member, 'minutes' => $minutes, 'site' => $this->siteName, 'invite' => $invite];
        $custom = $this->fromSite('login-link', $vars);
        if ($custom !== null) {
            [$subject, $body] = $custom;
        } elseif ($invite) {
            $subject = sprintf($this->t('member_invite_subject'), $this->siteName);
            $body    = '<p>' . htmlspecialchars(sprintf($this->t('member_invite_intro'), $this->siteName, intdiv($minutes, 60))) . '</p>'
                . '<p><a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($url) . '</a></p>'
                . '<p>' . htmlspecialchars($this->t('member_invite_ignore')) . '</p>';
        } else {
            $subject = sprintf($this->t('member_link_subject'), $this->siteName);
            // Links an admin sends last hours, not minutes.
            $intro   = $minutes >= 120 && $minutes % 60 === 0
                ? sprintf($this->t('member_link_intro_hours'), $this->siteName, intdiv($minutes, 60))
                : sprintf($this->t('member_link_intro'), $this->siteName, $minutes);
            $body    = '<p>' . htmlspecialchars($intro) . '</p>'
                . '<p><a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($url) . '</a></p>'
                . '<p>' . htmlspecialchars($this->t('member_link_ignore')) . '</p>';
        }
        $this->mailer->send((string) $member['email'], $subject, $body);
    }

    /**
     * The link that confirms a member's new address, to that address. The
     * site's `emails/email-change.twig` (`url`, `minutes`, `email`, `member`,
     * `site`) wins.
     *
     * @param array{email: string} $member  Throws when the mail cannot be sent.
     */
    public function sendEmailChange(array $member, string $email, string $url, int $minutes): void
    {
        [$subject, $body] = $this->fromSite('email-change', ['url' => $url, 'minutes' => $minutes, 'email' => $email, 'member' => $member, 'site' => $this->siteName]) ?? [
            sprintf($this->t('member_email_subject'), $this->siteName),
            '<p>' . htmlspecialchars(sprintf($this->t('member_email_intro'), $this->siteName, $minutes)) . '</p>'
                . '<p><a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($url) . '</a></p>'
                . '<p>' . htmlspecialchars($this->t('member_link_ignore')) . '</p>',
        ];
        $this->mailer->send($email, $subject, $body);
    }

    /**
     * Tells the old address that the account has a new one. The site's
     * `emails/email-changed.twig` (`email` = the new one, `member`, `site`) wins.
     *
     * @param array{email: string} $member  The account before the change. Throws when the mail cannot be sent.
     */
    public function sendEmailChanged(array $member, string $email): void
    {
        [$subject, $body] = $this->fromSite('email-changed', ['email' => $email, 'member' => $member, 'site' => $this->siteName]) ?? [
            sprintf($this->t('member_email_changed_subject'), $this->siteName),
            '<p>' . htmlspecialchars(sprintf($this->t('member_email_changed_intro'), $this->siteName, $email)) . '</p>'
                . '<p>' . htmlspecialchars($this->t('member_email_changed_not_you')) . '</p>',
        ];
        $this->mailer->send($member['email'], $subject, $body);
    }

    /** @return array{string, string}|null  Subject and body from the site's `emails/<name>.twig`. */
    private function fromSite(string $name, array $vars): ?array
    {
        if (!is_file(rtrim($this->templatesPath, '/') . "/emails/{$name}.twig")) {
            return null;
        }
        $tpl = $this->twig->getEnvironment()->load("emails/{$name}.twig");
        return [
            trim($tpl->hasBlock('subject') ? $tpl->renderBlock('subject', $vars) : $this->siteName),
            $tpl->hasBlock('body') ? $tpl->renderBlock('body', $vars) : $tpl->render($vars),
        ];
    }

    private function t(string $key): string
    {
        return $this->lang[$key] ?? $key;
    }
}
