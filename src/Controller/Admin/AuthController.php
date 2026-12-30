<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Delight\Auth\AmbiguousUsernameException;
use Delight\Auth\AttemptCancelledException;
use Delight\Auth\Auth;
use Delight\Auth\InvalidOneTimePasswordException;
use Delight\Auth\NotLoggedInException;
use Delight\Auth\InvalidPasswordException;
use Delight\Auth\InvalidSelectorTokenPairException;
use Delight\Auth\ResetDisabledException;
use Delight\Auth\SecondFactorRequiredException;
use Delight\Auth\TokenExpiredException;
use Delight\Auth\TooManyRequestsException;
use Delight\Auth\UnknownUsernameException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Station0\Service\PassStore;
use Station0\Service\PasswordReset;
use Station0\Service\RateLimiter;
use Station0\Service\TrustedDevices;
use Station0\Service\TwoFactor;
use Station0\Support\AfterResponse;
use Station0\Service\Members;

final class AuthController
{
    use Responds;

    public function __construct(
        private readonly Auth $auth,
        private readonly Twig $twig,
        private readonly Guard $csrf,
        private readonly PasswordReset $passwordReset,
        private readonly RateLimiter $limiter,
        private readonly AfterResponse $afterResponse,
        private readonly string $adminPath,
        private readonly array $lang = [],
        /** Role bitmasks allowed into the admin (config `admin.roles`); [] = any account. */
        private readonly array $adminRoles = [],
        /** Visitor passes of the account end with a reset (Delight ends its sessions itself). */
        private readonly ?PassStore $passes = null,
        /** Two-factor sign-in (second step after the password); null = not wired (tests). */
        private readonly ?TwoFactor $twoFactor = null,
        /** @var ?\Closure(int): bool  Whether the account is suspended. */
        private readonly ?\Closure $isSuspended = null,
        private readonly ?\Station0\Service\Impersonation $impersonation = null,
    ) {}

    /** Forgot-password limits: per client IP, and per address (any address, known or not). */
    public const FORGOT_IP_MAX     = 5;
    public const FORGOT_IP_WINDOW  = 900;
    public const FORGOT_MAIL_MAX   = 3;
    public const FORGOT_MAIL_WINDOW = 3600;

    private function userMayEnterAdmin(int $userId): bool
    {
        if ($this->adminRoles === []) {
            return true;
        }
        foreach ($this->adminRoles as $role) {
            if ($this->auth->admin()->doesUserHaveRole($userId, $role)) {
                return true;
            }
        }
        return false;
    }

    /** Whether the signed-in account may use the admin (members may not). */
    private function canEnterAdmin(): bool
    {
        if ($this->adminRoles === []) {
            return true;
        }
        foreach ($this->adminRoles as $role) {
            if ($this->auth->hasRole($role)) {
                return true;
            }
        }
        return false;
    }

    private function t(string $key): string
    {
        return $this->lang[$key] ?? $key;
    }

    public function showLogin(Request $request, Response $response): Response
    {
        if ($this->auth->isLoggedIn() && $this->canEnterAdmin()) {
            return $response->withStatus(302)->withHeader('Location', $this->adminPath);
        }
        $params = $request->getQueryParams();
        return $this->twig->render($response, '@admin/login.twig', [
            'error' => null,
            'reset' => isset($params['reset']),
            'csrf' => $this->csrfFields($request),
        ]);
    }

    public function login(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $username = trim((string) ($data['username'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $error = null;
        if ($this->impersonation?->inAdmin() !== null) {
            // Signing in over it would leave the way back to the admin's account open.
            return $response->withStatus(302)->withHeader('Location', $this->adminPath);
        }

        // Refuse accounts without an admin role (members) before the sign-in
        // completes — no session and no remember cookie for them. A suspended
        // account gets the answer of a wrong password: nothing to learn here.
        $refused = 'err_no_admin_access';
        $gate = function ($userId) use (&$refused): bool {
            if ($this->isSuspended !== null && ($this->isSuspended)((int) $userId)) {
                $refused = 'err_invalid_credentials';
                return false;
            }
            return $this->userMayEnterAdmin((int) $userId);
        };

        try {
            $this->auth->loginWithUsername($username, $password, 60 * 60 * 24 * 14, $gate);
        } catch (UnknownUsernameException) {
            try {
                $this->auth->login($username, $password, 60 * 60 * 24 * 14, $gate);
            } catch (SecondFactorRequiredException) {
                return $this->toSecondStep($request, $response);
            } catch (AttemptCancelledException) {
                $error = $this->t($refused);
            } catch (\Throwable) {
                $error = $this->t('err_invalid_credentials');
            }
        } catch (SecondFactorRequiredException) {
            return $this->toSecondStep($request, $response);
        } catch (AttemptCancelledException) {
            $error = $this->t($refused);
        } catch (AmbiguousUsernameException | InvalidPasswordException) {
            $error = $this->t('err_invalid_credentials');
        } catch (TooManyRequestsException) {
            $error = $this->t('err_too_many_attempts');
        } catch (\Throwable) {
            $error = $this->t('err_login_failed');
        }

        if ($error === null) {
            return $response->withStatus(302)->withHeader('Location', $this->adminPath);
        }

        return $this->twig->render($response->withStatus(401), '@admin/login.twig', [
            'error' => $error,
            'csrf' => $this->csrfFields($request),
        ]);
    }

    /**
     * GET /login/status — who is signed in and the session's CSRF token, for
     * an edit form that is about to save (admin/assets/unsaved.js). Runs
     * behind AuthMiddleware, which answers `{"signedIn": false}` for everyone
     * a save would be turned away from.
     */
    public function status(Request $request, Response $response): Response
    {
        $csrf = $this->csrfFields($request);
        return $this->json($response, [
            'signedIn' => true,
            'user'     => (int) $this->auth->getUserId(),
            'email'    => (string) $this->auth->getEmail(),
            'csrf'     => ['name' => $csrf['name'], 'value' => $csrf['value']],
        ]);
    }

    /**
     * The password was right and the account uses 2FA: Delight keeps the
     * sign-in pending in the session (5 minutes, "remember me" included) —
     * not signed in until the code step (`secondFactor()`), unless this
     * browser was trusted for the account (`TrustedDevices`, cookie set by
     * the code step): then the sign-in ends here, without a code.
     */
    private function toSecondStep(Request $request, Response $response): Response
    {
        $cookie  = TrustedDevices::fromRequest($request);
        $trusted = $this->twoFactor?->trusted();
        if ($cookie !== null && $trusted !== null) {
            try {
                if ($this->twoFactor->completeTrusted($cookie) !== null) {
                    return $response->withStatus(302)->withHeader('Location', $this->adminPath)->withHeader('Cache-Control', 'no-store');
                }
            } catch (\Throwable) {
                // Fall back to the code.
            }
            // A cookie that no longer trusts this account (expired, revoked):
            // removed, unless it belongs to another account on this browser.
            $userId = $this->twoFactor->pendingUserId();
            if ($userId !== null && $trusted->belongsTo($cookie, $userId)) {
                $response = $response->withAddedHeader('Set-Cookie', $trusted->clearCookie());
            }
        }
        return $response->withStatus(303)
            ->withHeader('Location', $this->adminPath . '/login/2fa')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function showSecondFactor(Request $request, Response $response): Response
    {
        if ($this->twoFactor?->pendingUserId() === null) {
            return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/login');
        }
        return $this->renderSecondFactor($request, $response, null);
    }

    /**
     * Second step: a code from the authenticator app (±1 time step, each
     * code once) or a recovery code, checked by `TwoFactor` (the seed is
     * encrypted, Delight does not see it). `TwoFactor::CODE_MAX` attempts
     * per account and window.
     */
    public function secondFactor(Request $request, Response $response): Response
    {
        $userId = $this->twoFactor?->pendingUserId();
        $data   = (array) $request->getParsedBody();
        if ($userId === null || ($data['cancel'] ?? '') === '1') {
            TwoFactor::abandonPending();
            return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/login');
        }
        $code = (string) ($data['code'] ?? '');
        $key  = 'admin-2fa:' . $userId;
        $hit  = $this->limiter->hit($key, TwoFactor::CODE_MAX, TwoFactor::CODE_WINDOW);
        if (!$hit['allowed']) {
            return $this->renderSecondFactor($request, $this->tooMany($response, $hit['retryAfter']), 'err_too_many_attempts');
        }
        try {
            $userId = $this->twoFactor->completeSignIn($code);
        } catch (InvalidOneTimePasswordException) {
            return $this->renderSecondFactor($request, $response->withStatus(422), 'err_2fa_invalid');
        } catch (NotLoggedInException) {
            return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/login');
        } catch (\Throwable) {
            return $this->renderSecondFactor($request, $response->withStatus(500), 'err_login_failed');
        }
        $this->limiter->reset($key);
        // "Trust this device": the next sign-in of this account here asks for the password only.
        $trusted = $this->twoFactor->trusted();
        if ($trusted !== null && ($data['trust'] ?? '') === '1') {
            $cookie = $trusted->issue($userId, $request->getHeaderLine('User-Agent'), TrustedDevices::fromRequest($request));
            if ($cookie !== null) {
                $response = $response->withAddedHeader('Set-Cookie', $cookie);
            }
        }
        // A recovery code (not six digits) was spent: the profile says how many are left.
        $target = preg_match('/^\d{6}$/', TwoFactor::normalize($code)) === 1
            ? $this->adminPath
            : $this->adminPath . '/profile?saved=recovery#two-factor';
        return $response->withStatus(302)->withHeader('Location', $target);
    }

    private function renderSecondFactor(Request $request, Response $response, ?string $errorKey): Response
    {
        return $this->twig->render($response->withHeader('Cache-Control', 'no-store'), '@admin/login-2fa.twig', [
            'error'     => $errorKey !== null ? $this->t($errorKey) : null,
            'csrf'      => $this->csrfFields($request),
            'trustDays' => $this->twoFactor?->trusted()?->days(),
            'trust'     => (((array) $request->getParsedBody())['trust'] ?? '') === '1',
        ]);
    }

    public function showForgotPassword(Request $request, Response $response): Response
    {
        return $this->twig->render($response, '@admin/forgot-password.twig', [
            'csrf' => $this->csrfFields($request),
            'sent' => ($request->getQueryParams()['sent'] ?? '') === '1',
            'error' => null,
        ]);
    }

    /**
     * Never reveals whether an address has an account: every well-formed,
     * not throttled request gets the same 303 to `?sent=1`, and the work
     * (Delight's token, the e-mail) runs after the response
     * (`PasswordReset::send()` via `AfterResponse`), so the answer takes the
     * same time too. Only malformed input (422) and the rate limit (429)
     * answer differently — for every address alike.
     */
    public function forgotPassword(Request $request, Response $response): Response
    {
        $data  = (array) $request->getParsedBody();
        $email = trim((string) ($data['email'] ?? ''));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->forgotError($request, $response, 422, 'err_invalid_email');
        }

        $ip   = \Station0\Support\ClientIp::fromRequest($request);
        $byIp = $this->limiter->hit('admin-forgot:ip:' . $ip, self::FORGOT_IP_MAX, self::FORGOT_IP_WINDOW);
        $byMail = $this->limiter->hit('admin-forgot:mail:' . sha1(mb_strtolower($email)), self::FORGOT_MAIL_MAX, self::FORGOT_MAIL_WINDOW);
        if (!$byIp['allowed'] || !$byMail['allowed']) {
            $wait = max($byIp['retryAfter'], $byMail['retryAfter']);
            return $this->forgotError($request, $this->tooMany($response, $wait), 429, 'err_too_many_attempts');
        }

        $reset = $this->passwordReset;
        $this->afterResponse->defer(static fn () => $reset->send($email));

        return $response->withStatus(303)
            ->withHeader('Location', $this->adminPath . '/forgot-password?sent=1')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Length', '0');   // complete before the deferred work runs
    }

    private function forgotError(Request $request, Response $response, int $status, string $key): Response
    {
        return $this->twig->render($response->withStatus($status), '@admin/forgot-password.twig', [
            'csrf' => $this->csrfFields($request),
            'sent' => false,
            'error' => $this->t($key),
        ]);
    }

    public function showResetPassword(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $selector = (string) ($params['selector'] ?? '');
        $token    = (string) ($params['token'] ?? '');

        if ($selector === '' || $token === '') {
            return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/forgot-password');
        }

        $error = null;
        try {
            $this->auth->canResetPasswordOrThrow($selector, $token);
        } catch (InvalidSelectorTokenPairException | TokenExpiredException) {
            $error = $this->t('err_reset_link_invalid');
        } catch (\Throwable) {
            $error = $this->t('err_reset_verify_error');
        }

        return $this->twig->render($response, '@admin/reset-password.twig', [
            'csrf'     => $this->csrfFields($request),
            'selector' => $selector,
            'token'    => $token,
            'error'    => $error,
            'invite'   => ($params['invite'] ?? '') === '1',
        ]);
    }

    public function resetPassword(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $selector = (string) ($data['selector'] ?? '');
        $token    = (string) ($data['token'] ?? '');
        $password = (string) ($data['password'] ?? '');
        $error    = null;

        // Delight refuses only an empty password; the form's minlength is no check.
        if (mb_strlen($password) < Members::MIN_PASSWORD) {
            return $this->twig->render($response->withStatus(422), '@admin/reset-password.twig', [
                'csrf'     => $this->csrfFields($request),
                'selector' => $selector,
                'token'    => $token,
                'error'    => $this->t('err_password_min'),
                'invite'   => ($data['invite'] ?? '') === '1',
            ]);
        }

        try {
            $done = $this->auth->resetPassword($selector, $token, $password);
            $this->passes?->deleteForUser((int) ($done['id'] ?? 0));
            $this->twoFactor?->forgetDevices((int) ($done['id'] ?? 0), 'password-reset');
            return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/login?reset=1');
        } catch (InvalidSelectorTokenPairException | TokenExpiredException) {
            $error = $this->t('err_reset_link_invalid');
        } catch (ResetDisabledException) {
            $error = $this->t('err_reset_disabled');
        } catch (InvalidPasswordException) {
            $error = $this->t('err_password_min');
        } catch (TooManyRequestsException) {
            $error = $this->t('err_too_many_attempts');
        } catch (\Throwable) {
            $error = $this->t('err_reset_failed');
        }

        return $this->twig->render($response->withStatus(422), '@admin/reset-password.twig', [
            'csrf'     => $this->csrfFields($request),
            'selector' => $selector,
            'token'    => $token,
            'error'    => $error,
            'invite'   => ($data['invite'] ?? '') === '1',
        ]);
    }

    public function logout(Request $request, Response $response): Response
    {
        try {
            // Signed in as someone else: out of the admin's own account too.
            $this->impersonation?->stop();
            $this->auth->logOut();
        } catch (\Throwable) {
        }
        return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/login');
    }
}
