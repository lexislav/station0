<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Delight\Auth\AmbiguousUsernameException;
use Delight\Auth\AttemptCancelledException;
use Delight\Auth\Auth;
use Delight\Auth\InvalidEmailException;
use Delight\Auth\InvalidPasswordException;
use Delight\Auth\InvalidSelectorTokenPairException;
use Delight\Auth\ResetDisabledException;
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
use Station0\Support\AfterResponse;

final class AuthController
{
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

        // Refuse accounts without an admin role (members) before the sign-in
        // completes — no session and no remember cookie for them.
        $gate = fn ($userId) => $this->userMayEnterAdmin((int) $userId);

        try {
            $this->auth->loginWithUsername($username, $password, 60 * 60 * 24 * 14, $gate);
        } catch (UnknownUsernameException) {
            try {
                $this->auth->login($username, $password, 60 * 60 * 24 * 14, $gate);
            } catch (AttemptCancelledException) {
                $error = $this->t('err_no_admin_access');
            } catch (\Throwable) {
                $error = $this->t('err_invalid_credentials');
            }
        } catch (AttemptCancelledException) {
            $error = $this->t('err_no_admin_access');
        } catch (AmbiguousUsernameException | InvalidPasswordException | InvalidEmailException) {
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

    private function csrfFields(Request $request): array
    {
        return [
            'nameKey' => $this->csrf->getTokenNameKey(),
            'valueKey' => $this->csrf->getTokenValueKey(),
            'name' => $request->getAttribute($this->csrf->getTokenNameKey()),
            'value' => $request->getAttribute($this->csrf->getTokenValueKey()),
        ];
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

        $ip   = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $byIp = $this->limiter->hit('admin-forgot:ip:' . $ip, self::FORGOT_IP_MAX, self::FORGOT_IP_WINDOW);
        $byMail = $this->limiter->hit('admin-forgot:mail:' . sha1(mb_strtolower($email)), self::FORGOT_MAIL_MAX, self::FORGOT_MAIL_WINDOW);
        if (!$byIp['allowed'] || !$byMail['allowed']) {
            $wait = max($byIp['retryAfter'], $byMail['retryAfter']);
            return $this->forgotError($request, $response->withHeader('Retry-After', (string) $wait), 429, 'err_too_many_attempts');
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

        try {
            $done = $this->auth->resetPassword($selector, $token, $password);
            $this->passes?->deleteForUser((int) ($done['id'] ?? 0));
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
            $this->auth->logOut();
        } catch (\Throwable) {
        }
        return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/login');
    }
}
