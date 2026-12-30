<?php

declare(strict_types=1);

namespace Station0\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;
use Station0\Service\AccessPolicy;
use Station0\Service\ActionContext;
use Station0\Service\ActionState;
use Station0\Service\EmailChanges;
use Station0\Service\LoginLinks;
use Station0\Service\MailerService;
use Station0\Service\MemberLinkMail;
use Station0\Service\Members;
use Station0\Service\RateLimiter;
use Station0\Service\UserRepository;
use Station0\Service\Visitor;
use Station0\Support\AfterResponse;

/**
 * Member sign-in on the public site, enabled by `access.loginPath`
 * (e.g. '/login'):
 *
 *   GET  {loginPath}            the sign-in page (site template login.twig)
 *   POST {loginPath}            e-mail + password (+ remember)
 *   POST {loginPath}/link       e-mail a one-time sign-in link
 *   GET  {loginPath}/link       follow that link (?selector=…&token=…)
 *   POST {loginPath}/password   signed-in member sets a new password
 *   POST {loginPath}/logout     sign out
 *   POST {loginPath}/delete     signed-in member deletes their own account
 *   POST {loginPath}/email      signed-in member asks for another e-mail address
 *   GET  {loginPath}/email/confirm  the link mailed to the new address: a page with a button
 *   POST {loginPath}/email/confirm  that button: the address changes
 *
 * Outcomes are flashed as codes into the `login` state, which the page gets
 * as `login` (error, notice, email, retryAfter, next) — the template words them.
 *   errors:  invalid, throttled, link_invalid, password_short,
 *            password_mismatch, not_signed_in, two_factor, delete_password,
 *            delete_unconfirmed, delete_staff, impersonated (an admin signed in
 *            as this member changes no password or address and deletes no
 *            account), email_invalid, email_same, email_password, email_staff,
 *            email_link_invalid
 *
 * Accounts with two-factor sign-in (staff) never sign in here — not with
 * the password (`two_factor`), not with a link (none is sent, an old one is
 * refused): a password alone must not open a session for them. Signed into
 * the admin, they count as signed in on the site anyway (`Visitor` staff).
 *   notices: link_sent, password_set, signed_out, account_deleted, email_link_sent,
 *            email_changed
 */
final class MemberAuthController
{
    public const STATE = 'login';
    private const LINK_TTL = 1200;

    /** After a sign-in this fresh (seconds) an account is deleted, or its address changed, without its password. */
    public const FRESH = 1200;

    /** @param array<string, mixed> $session the session array (by reference) */
    public function __construct(
        private readonly AccessPolicy $policy,
        private readonly Visitor $visitor,
        private readonly Members $members,
        private readonly LoginLinks $links,
        private readonly RateLimiter $limiter,
        private readonly MailerService $mailer,
        private readonly Twig $twig,
        private readonly LoggerInterface $logger,
        private readonly array $lang,
        private readonly string $baseUrl,
        private readonly string $siteName,
        private readonly string $templatesPath,
        private array &$session,
        private readonly ?AfterResponse $afterResponse = null,
        /** @var ?\Closure(int): bool  Whether the account has two-factor sign-in on. */
        private readonly ?\Closure $hasTwoFactor = null,
        /** @var list<string>  Role names that enter the admin: those accounts are not deleted here. */
        private readonly array $adminRoles = [],
        /** @var ?\Closure(int): bool  Deletes an account and everything about it (UserRepository::delete()). */
        private readonly ?\Closure $delete = null,
        private readonly ?EmailChanges $emailChanges = null,
        /** @var ?\Closure(): UserRepository */
        private readonly ?\Closure $users = null,
    ) {}

    private function usesTwoFactor(int $userId): bool
    {
        return $this->hasTwoFactor !== null && ($this->hasTwoFactor)($userId);
    }

    public function show(Request $request, Response $response): Response
    {
        return $this->page($request, $response);
    }

    /** @param array{email: string, selector: string, token: string}|null $confirmEmail */
    private function page(Request $request, Response $response, ?array $confirmEmail = null): Response
    {
        $state = $this->state()->pull();
        $next  = ActionContext::localPath((string) ($request->getQueryParams()['next'] ?? '')) ?? ($state['next'] ?? null);
        $template = is_file(rtrim($this->templatesPath, '/') . '/login.twig') ? 'login.twig' : '@admin/member-login.twig';

        return $this->twig->render($response, $template, [
            'login' => [
                'error'      => $state['error'] ?? null,
                'notice'     => $state['notice'] ?? null,
                'email'      => $state['email'] ?? '',
                'retryAfter' => $state['retryAfter'] ?? 0,
                'next'       => $next,
                'paths'      => $this->paths(),
                // May delete the account here, and whether that takes the password.
                'canDelete'           => $this->deletable() !== null,
                'deleteNeedsPassword' => !$this->isFresh(),
                // The same for changing its e-mail address; `confirmEmail` =
                // opened from the mailed link, show the button that confirms.
                'canChangeEmail'      => $this->emailChanges !== null && $this->ownAccount() !== null,
                'emailNeedsPassword'  => !$this->isFresh(),
                'confirmEmail'        => $confirmEmail,
            ],
        ])->withHeader('Cache-Control', 'no-store');
    }

    public function login(Request $request, Response $response): Response
    {
        $data     = (array) $request->getParsedBody();
        $email    = trim((string) ($data['email'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $remember = !empty($data['remember']);
        $next     = ActionContext::localPath((string) ($data['next'] ?? ''));
        $ipKey    = 'member-login:ip:' . $this->ip($request);
        $mailKey  = 'member-login:email:' . mb_strtolower($email);

        // Counted before the (slow) password check, so parallel guesses
        // cannot all pass a "not blocked yet"; a right password gives it back.
        $byIp   = $this->limiter->hit($ipKey, 20, 900);
        $byMail = $this->limiter->hit($mailKey, 5, 900);
        if (!$byIp['allowed'] || !$byMail['allowed']) {
            $wait = max($byIp['retryAfter'], $byMail['retryAfter']);
            return $this->fail('throttled', ['email' => $email, 'retryAfter' => $wait, 'next' => $next]);
        }

        $member = $email !== '' && $password !== '' ? $this->members->verify($email, $password) : null;
        if ($member === null) {
            return $this->fail('invalid', ['email' => $email, 'next' => $next]);
        }

        $this->limiter->release($ipKey);
        $this->limiter->reset($mailKey);
        if ($this->usesTwoFactor($member['id'])) {
            return $this->fail('two_factor', ['email' => $email, 'next' => $next]);
        }
        $this->visitor->signInMember($member['id'], $remember);
        return $this->redirect($next ?? $this->policy->redirect());
    }

    public function requestLink(Request $request, Response $response): Response
    {
        $data  = (array) $request->getParsedBody();
        $email = trim((string) ($data['email'] ?? ''));
        $next  = ActionContext::localPath((string) ($data['next'] ?? ''));

        $ip   = $this->limiter->hit('member-link:ip:' . $this->ip($request), 10, 3600);
        $mail = $this->limiter->hit('member-link:email:' . sha1(mb_strtolower($email)), 3, 3600);
        if (!$ip['allowed'] || !$mail['allowed']) {
            return $this->fail('throttled', ['email' => $email, 'retryAfter' => max($ip['retryAfter'], $mail['retryAfter']), 'next' => $next]);
        }

        // Lookup, link and e-mail after the response: a known address must
        // not answer slower than an unknown one.
        $this->later(fn () => $this->sendLinkTo($email));

        // Never reveal whether the address has an account.
        $this->state()->flash('notice', 'link_sent');
        $this->state()->flash('email', $email);
        if ($next !== null) {
            $this->state()->flash('next', $next);
        }
        return $this->redirect($this->paths()['login']);
    }

    public function followLink(Request $request, Response $response): Response
    {
        $q      = $request->getQueryParams();
        $userId = $this->links->consume((string) ($q['selector'] ?? ''), (string) ($q['token'] ?? ''));
        $member = $userId !== null ? $this->members->findById($userId) : null;
        if ($member === null || !$member['active']) {
            return $this->fail('link_invalid');
        }
        if ($this->usesTwoFactor($member['id'])) {
            return $this->fail('two_factor');
        }
        $this->visitor->signInMember($member['id'], true);
        return $this->redirect($this->policy->redirect());
    }

    public function setPassword(Request $request, Response $response): Response
    {
        $data     = (array) $request->getParsedBody();
        $password = (string) ($data['password'] ?? '');
        $confirm  = (string) ($data['password_confirm'] ?? $password);
        $current  = $this->visitor->current();
        $back     = ActionContext::localPath((string) ($data['back'] ?? '')) ?? $this->paths()['login'];

        if ($current === null || $current['kind'] !== 'member' || $current['userId'] === null) {
            return $this->fail('not_signed_in');
        }
        if ($this->visitor->isImpersonated()) {
            $this->state()->flash('error', 'impersonated');
            return $this->redirect($back);
        }
        if (mb_strlen($password) < Members::MIN_PASSWORD) {
            $this->state()->flash('error', 'password_short');
            return $this->redirect($back);
        }
        if (!hash_equals($password, $confirm)) {
            $this->state()->flash('error', 'password_mismatch');
            return $this->redirect($back);
        }

        $this->members->setPassword($current['userId'], $password);
        $this->emailChanges?->deleteForUser($current['userId']);
        $this->visitor->signOutElsewhere($current['userId']);
        $this->state()->flash('notice', 'password_set');
        return $this->redirect($back);
    }

    /**
     * A member deletes their own account: `confirm=1` and the password, or
     * no password within FRESH seconds of signing in (members who only use
     * sign-in links have none they know: a new link makes the sign-in fresh).
     * Accounts that enter the admin are deleted there, by someone else.
     */
    public function deleteAccount(Request $request, Response $response): Response
    {
        $data    = (array) $request->getParsedBody();
        $current = $this->visitor->current();
        if ($current === null || $current['kind'] !== 'member' || $current['userId'] === null) {
            return $this->fail('not_signed_in');
        }
        if ($this->visitor->isImpersonated()) {
            return $this->fail('impersonated');
        }
        $member = $this->deletable();
        if ($member === null) {
            return $this->fail('delete_staff');
        }
        if (($data['confirm'] ?? '') !== '1') {
            return $this->fail('delete_unconfirmed');
        }
        if (!$this->isFresh()) {
            $key = 'member-delete:' . $member['id'];
            $hit = $this->limiter->hit($key, 5, 900);
            if (!$hit['allowed']) {
                return $this->fail('throttled', ['retryAfter' => $hit['retryAfter']]);
            }
            if ($this->members->verify($member['email'], (string) ($data['password'] ?? '')) === null) {
                return $this->fail('delete_password');
            }
        }

        ($this->delete)($member['id']);
        $this->visitor->signOut();
        // The id only: the address goes with the account.
        $this->logger->info('Member deleted their own account', ['user' => $member['id']]);
        $this->state()->flash('notice', 'account_deleted');
        return $this->redirect($this->paths()['login']);
    }

    /**
     * A member asks for another address: `email`, and the password unless the
     * sign-in is fresh (as deleteAccount()). Nothing changes yet — the new
     * address gets a link. An address that has an account gets none, and the
     * answer is the same.
     */
    public function requestEmail(Request $request, Response $response): Response
    {
        $data    = (array) $request->getParsedBody();
        $email   = trim((string) ($data['email'] ?? ''));
        $current = $this->visitor->current();
        if ($current === null || $current['kind'] !== 'member' || $current['userId'] === null) {
            return $this->fail('not_signed_in');
        }
        if ($this->visitor->isImpersonated()) {
            return $this->fail('impersonated');
        }
        $member = $this->ownAccount();
        if ($member === null || $this->emailChanges === null || $this->users === null) {
            return $this->fail('email_staff');
        }
        // 249: the column's limit.
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 249) {
            return $this->fail('email_invalid');
        }
        if (mb_strtolower($email) === mb_strtolower($member['email'])) {
            return $this->fail('email_same');
        }
        // Counted before the password check; also the limit of mails one member sends.
        $hit = $this->limiter->hit('member-email:' . $member['id'], 5, 3600);
        if (!$hit['allowed']) {
            return $this->fail('throttled', ['retryAfter' => $hit['retryAfter']]);
        }
        if (!$this->isFresh() && $this->members->verify($member['email'], (string) ($data['password'] ?? '')) === null) {
            return $this->fail('email_password');
        }
        $hit = $this->limiter->hit('member-email:to:' . sha1(mb_strtolower($email)), 3, 3600);
        if (!$hit['allowed']) {
            return $this->fail('throttled', ['retryAfter' => $hit['retryAfter']]);
        }

        // After the response, so a taken address answers no faster.
        $this->later(function () use ($member, $email): void {
            $this->emailChanges->deleteForUser($member['id']);
            if (($this->users)()->emailTaken($email, $member['id'])) {
                return;
            }
            $link = $this->emailChanges->create($member['id'], $email);
            $url  = rtrim($this->baseUrl, '/') . $this->paths()['emailConfirm']
                . '?selector=' . rawurlencode($link['selector']) . '&token=' . rawurlencode($link['token']);
            try {
                $this->mail()->sendEmailChange($member, $email, $url, intdiv(EmailChanges::TTL, 60));
            } catch (\Throwable $e) {
                $this->logger->error('Member new-address e-mail failed: ' . $e->getMessage(), ['user' => $member['id']]);
            }
        });
        $this->state()->flash('notice', 'email_link_sent');
        return $this->redirect($this->paths()['login']);
    }

    /**
     * The link from the mail, on any device, signed in or not. It changes
     * nothing: mail scanners open links too.
     */
    public function showEmailLink(Request $request, Response $response): Response
    {
        $q        = $request->getQueryParams();
        $selector = is_string($q['selector'] ?? null) ? $q['selector'] : '';
        $token    = is_string($q['token'] ?? null) ? $q['token'] : '';
        $change   = $this->emailChanges?->find($selector, $token);
        if ($change === null) {
            return $this->fail('email_link_invalid');
        }
        return $this->page($request, $response, ['email' => $change['email'], 'selector' => $selector, 'token' => $token])
            // The address of this page is the secret.
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    public function confirmEmail(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        if ($this->visitor->isImpersonated()) {
            return $this->fail('impersonated');
        }
        $selector = is_string($data['selector'] ?? null) ? $data['selector'] : '';
        $token    = is_string($data['token'] ?? null) ? $data['token'] : '';
        $change   = $this->emailChanges?->consume($selector, $token);
        $member   = $change !== null ? $this->members->findById($change['userId']) : null;
        // Since the request: suspended, let into the admin, or the address was taken.
        if ($member === null || $this->users === null || !$member['active'] || $this->entersAdmin($member)
            || ($this->users)()->emailTaken($change['email'], $member['id'])) {
            return $this->fail('email_link_invalid');
        }
        try {
            ($this->users)()->update($member['id'], $member['username'], $change['email']);
        } catch (\PDOException $e) {
            // Taken between the check and the write: the column is unique.
            if (!str_contains($e->getMessage(), 'UNIQUE')) {
                throw $e;
            }
            return $this->fail('email_link_invalid');
        }
        $this->logger->info('Member changed their e-mail address', ['user' => $member['id']]);
        $this->later(function () use ($member, $change): void {
            try {
                $this->mail()->sendEmailChanged($member, $change['email']);
            } catch (\Throwable $e) {
                $this->logger->error('Notice to a member\'s old address failed: ' . $e->getMessage(), ['user' => $member['id']]);
            }
        });
        $this->state()->flash('notice', 'email_changed');
        $this->state()->flash('email', $change['email']);
        return $this->redirect($this->paths()['login']);
    }

    /** The signed-in member when they may delete their account here, else null. */
    private function deletable(): ?array
    {
        return $this->delete !== null ? $this->ownAccount() : null;
    }

    private function entersAdmin(array $member): bool
    {
        return array_intersect($member['roles'], $this->adminRoles) !== [];
    }

    /** The signed-in member's account; null for staff (managed in the admin) and an admin looking as a member. */
    private function ownAccount(): ?array
    {
        $current = $this->visitor->current();
        if ($current === null || $current['staff'] || $current['userId'] === null || $this->visitor->isImpersonated()) {
            return null;
        }
        $member = $this->members->findById($current['userId']);
        return $member !== null && !$this->entersAdmin($member) ? $member : null;
    }

    private function isFresh(): bool
    {
        $at = $this->visitor->signedInAt();
        return $at !== null && time() - $at <= self::FRESH;
    }

    public function logout(Request $request, Response $response): Response
    {
        $this->visitor->signOut();
        $this->state()->flash('notice', 'signed_out');
        return $this->redirect($this->policy->redirect());
    }

    /** @return array{login: string, link: string, password: string, logout: string, delete: string, email: string, emailConfirm: string} */
    public function paths(): array
    {
        $base = (string) $this->policy->loginPath();
        return [
            'login'    => $base,
            'link'     => $base . '/link',
            'password' => $base . '/password',
            'logout'   => $base . '/logout',
            'delete'   => $base . '/delete',
            'email'    => $base . '/email',
            'emailConfirm' => $base . '/email/confirm',
        ];
    }

    /** Create and mail a sign-in link when $email belongs to an active member; else nothing. */
    private function sendLinkTo(string $email): void
    {
        $member = $email !== '' ? $this->members->findByEmail($email) : null;
        if ($member === null || !$member['active'] || $this->usesTwoFactor($member['id'])) {
            return;
        }
        $link = $this->links->create($member['id'], self::LINK_TTL);
        $url  = rtrim($this->baseUrl, '/') . $this->paths()['link']
            . '?selector=' . rawurlencode($link['selector']) . '&token=' . rawurlencode($link['token']);
        try {
            $this->mail()->send($member, $url, intdiv(self::LINK_TTL, 60));
        } catch (\Throwable $e) {
            // Same answer as for an unknown address — log for the admin.
            $this->logger->error('Member sign-in link e-mail failed: ' . $e->getMessage(), ['email' => $member['email']]);
        }
    }

    private function mail(): MemberLinkMail
    {
        return new MemberLinkMail($this->mailer, $this->twig, $this->lang, $this->siteName, $this->templatesPath);
    }

    /** Run $job once the response is out. */
    private function later(\Closure $job): void
    {
        if ($this->afterResponse !== null) {
            $this->afterResponse->defer($job);
        } else {
            $job();
        }
    }

    private function fail(string $error, array $extra = []): Response
    {
        $this->state()->flash('error', $error);
        foreach ($extra as $k => $v) {
            if ($v !== null && $v !== '') {
                $this->state()->flash($k, $v);
            }
        }
        return $this->redirect($this->paths()['login']);
    }

    private function state(): ActionState
    {
        return new ActionState($this->session, self::STATE);
    }

    private function redirect(string $path): Response
    {
        return (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(303)
            ->withHeader('Location', $path)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Length', '0');
    }

    private function ip(Request $request): string
    {
        return \Station0\Support\ClientIp::fromRequest($request);
    }
}
