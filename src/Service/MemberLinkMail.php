<?php

declare(strict_types=1);

namespace Station0\Service;

use Slim\Views\Twig;

/**
 * The e-mail carrying a member's one-time sign-in link — shared by the
 * self-service request (`MemberAuthController`) and the links an admin sends
 * (`AccountLinks`), so both use the same texts.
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
        $custom = rtrim($this->templatesPath, '/') . '/emails/login-link.twig';
        if (is_file($custom)) {
            $tpl     = $this->twig->getEnvironment()->load('emails/login-link.twig');
            $subject = trim($tpl->hasBlock('subject') ? $tpl->renderBlock('subject', $vars) : $this->siteName);
            $body    = $tpl->hasBlock('body') ? $tpl->renderBlock('body', $vars) : $tpl->render($vars);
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

    private function t(string $key): string
    {
        return $this->lang[$key] ?? $key;
    }
}
