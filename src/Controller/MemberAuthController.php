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
use Station0\Service\LoginLinks;
use Station0\Service\MailerService;
use Station0\Service\MemberLinkMail;
use Station0\Service\Members;
use Station0\Service\RateLimiter;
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
 *
 * Outcomes are flashed as codes into the `login` state, which the page gets
 * as `login` (error, notice, email, retryAfter, next) — the template words them.
 *   errors:  invalid, throttled, link_invalid, password_short,
 *            password_mismatch, not_signed_in, two_factor
 *
 * Accounts with two-factor sign-in (staff) never sign in here — not with
 * the password (`two_factor`), not with a link (none is sent, an old one is
 * refused): a password alone must not open a session for them. Signed into
 * the admin, they count as signed in on the site anyway (`Visitor` staff).
 *   notices: link_sent, password_set, signed_out
 */
final class MemberAuthController
{
    public const STATE = 'login';
    private const LINK_TTL = 1200;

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
    ) {}

    private function usesTwoFactor(int $userId): bool
    {
        return $this->hasTwoFactor !== null && ($this->hasTwoFactor)($userId);
    }

    public function show(Request $request, Response $response): Response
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
        $job = fn () => $this->sendLinkTo($email);
        if ($this->afterResponse !== null) {
            $this->afterResponse->defer($job);
        } else {
            $job();
        }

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
        if (mb_strlen($password) < Members::MIN_PASSWORD) {
            $this->state()->flash('error', 'password_short');
            return $this->redirect($back);
        }
        if (!hash_equals($password, $confirm)) {
            $this->state()->flash('error', 'password_mismatch');
            return $this->redirect($back);
        }

        $this->members->setPassword($current['userId'], $password);
        $this->visitor->signOutElsewhere($current['userId']);
        $this->state()->flash('notice', 'password_set');
        return $this->redirect($back);
    }

    public function logout(Request $request, Response $response): Response
    {
        $this->visitor->signOut();
        $this->state()->flash('notice', 'signed_out');
        return $this->redirect($this->policy->redirect());
    }

    /** @return array{login: string, link: string, password: string, logout: string} */
    public function paths(): array
    {
        $base = (string) $this->policy->loginPath();
        return [
            'login'    => $base,
            'link'     => $base . '/link',
            'password' => $base . '/password',
            'logout'   => $base . '/logout',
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
            $this->sendLink($member, $url);
        } catch (\Throwable $e) {
            // Same answer as for an unknown address — log for the admin.
            $this->logger->error('Member sign-in link e-mail failed: ' . $e->getMessage(), ['email' => $member['email']]);
        }
    }

    private function sendLink(array $member, string $url): void
    {
        (new MemberLinkMail($this->mailer, $this->twig, $this->lang, $this->siteName, $this->templatesPath))
            ->send($member, $url, intdiv(self::LINK_TTL, 60));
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

    private function t(string $key): string
    {
        return $this->lang[$key] ?? $key;
    }
}
