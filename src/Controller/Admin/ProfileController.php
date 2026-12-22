<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Station0\Service\Members;
use Delight\Auth\InvalidOneTimePasswordException;
use Delight\Auth\TwoFactorMechanismAlreadyEnabledException;
use Delight\Auth\TwoFactorMechanismNotInitializedException;
use Station0\Service\RateLimiter;
use Station0\Service\TrustedDevices;
use Station0\Service\TwoFactor;
use Station0\Service\UserPrefs;
use Station0\Service\UserRepository;
use Station0\Support\QrSvg;

/**
 * The signed-in user's own page (`{adminPath}/profile`): e-mail, user name,
 * role, the admin colour scheme (System | Dark | Light, `UserPrefs`), and a
 * password change that asks for the current password.
 * Wrong current passwords are throttled (5 per 15 minutes per account).
 *
 * Two-factor sign-in (`#two-factor`, `TwoFactor`): start → QR code + secret
 * (30 minutes) → confirm with a code → the recovery codes, shown once in
 * that response. Turning it off and new recovery codes ask for the
 * password and a code (or a recovery code); off not while
 * `admin.require2fa` applies to the account. A password change ends the
 * account's other sessions, "remember me" cookies and trusted devices.
 * Trusted devices (`TrustedDevices`, "Trust this device" on the code step)
 * are listed with their last use and can be forgotten one by one or all.
 */
final class ProfileController
{
    use Responds;

    private const MAX_ATTEMPTS = 5;
    private const WINDOW       = 900;

    /** New setups (secrets) per account and window. */
    public const START_MAX    = 5;
    public const START_WINDOW = 3600;

    /** @param \Closure(): array<string, mixed> $currentUser  The `admin.user` closure. */
    public function __construct(
        private readonly UserRepository $users,
        private readonly Twig $twig,
        private readonly Guard $csrf,
        private readonly RateLimiter $throttle,
        private readonly \Closure $currentUser,
        private readonly string $adminPath,
        private readonly UserPrefs $prefs,
        private readonly ?TwoFactor $twoFactor = null,
        /** Issuer shown in the authenticator app (site name, else host). */
        private readonly string $issuer = 'station0',
        /** Public sign-ins (passes) of the account end with a password change. */
        private readonly ?\Station0\Service\Visitor $visitor = null,
    ) {}

    public function show(Request $request, Response $response): Response
    {
        $query  = $request->getQueryParams();
        $saved  = $query['saved'] ?? '';
        $notice = match ($saved) {
            '1'          => 'profile_password_changed',
            'appearance' => 'profile_appearance_saved',
            default      => null,
        };
        $tfNotice = match (true) {
            $saved === '2fa-off'                 => 'profile_2fa_off_done',
            $saved === 'recovery'                => 'profile_2fa_recovery_used',
            $saved === 'trusted'                 => 'profile_trusted_forgotten',
            ($query['2fa'] ?? '') === 'required' => 'profile_2fa_required_notice',
            default                              => null,
        };
        return $this->render($request, $response, null, $notice, null, ['notice' => $tfNotice, 'noticeArg' => $saved === 'trusted' ? (int) ($query['n'] ?? 0) : null]);
    }

    /**
     * POST /profile/2fa/trusted/forget — revoke one trusted browser
     * (`device`) or all of the account's; they ask for a code at the next
     * sign-in. No password needed: it only takes access away.
     */
    public function forgetTrusted(Request $request, Response $response): Response
    {
        $me      = ($this->currentUser)();
        $id      = (int) ($me['id'] ?? 0);
        $trusted = $this->twoFactor?->trusted();
        if ($trusted === null) {
            return $this->toTwoFactor($response, '');
        }
        $device = (string) (((array) $request->getParsedBody())['device'] ?? '');
        $deviceId = ctype_digit($device) ? (int) $device : null;
        $cookie  = TrustedDevices::fromRequest($request);
        $current = null;
        foreach ($trusted->list($id, $cookie) as $row) {
            if ($row['current']) {
                $current = $row['id'];
            }
        }
        $n = $trusted->forget($id, $deviceId === null ? 'profile-all' : 'profile', (string) ($me['email'] ?? ''), $deviceId);
        if ($current !== null && ($deviceId === null || $deviceId === $current)) {
            $response = $response->withAddedHeader('Set-Cookie', $trusted->clearCookie());
        }
        return $response->withStatus(303)
            ->withHeader('Location', $this->adminPath . '/profile?saved=trusted&n=' . $n . '#trusted-devices')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** POST /profile/2fa/start — a new secret (or the one in progress) for the authenticator app. */
    public function startTwoFactor(Request $request, Response $response): Response
    {
        $me = ($this->currentUser)();
        $id = (int) ($me['id'] ?? 0);
        if ($this->twoFactor === null) {
            return $response->withStatus(404);
        }
        if (!$this->twoFactor->enabled($id) && $this->twoFactor->pending($id, $this->issuer, (string) ($me['email'] ?? '')) === null) {
            $hit = $this->throttle->hit('admin-2fa-start:' . $id, self::START_MAX, self::START_WINDOW);
            if (!$hit['allowed']) {
                return $this->render($request, $this->tooMany($response, $hit['retryAfter']), null, null, null, ['error' => 'err_too_many_attempts']);
            }
            try {
                $this->twoFactor->start($id);
            } catch (TwoFactorMechanismAlreadyEnabledException) {
            }
        }
        return $this->toTwoFactor($response, '');
    }

    /**
     * POST /profile/2fa/confirm — the current password and the first code
     * from the app turn 2FA on; the recovery codes are shown once. The
     * password (0.42.1): a stolen session alone must not be able to put the
     * attacker's app on the account and lock its owner out.
     */
    public function confirmTwoFactor(Request $request, Response $response): Response
    {
        $id = (int) ((($this->currentUser)())['id'] ?? 0);
        if ($this->twoFactor === null) {
            return $response->withStatus(404);
        }
        $data = (array) $request->getParsedBody();
        $code = (string) ($data['code'] ?? '');
        $key  = 'admin-2fa-setup:' . $id;
        // Counted before the check (see RateLimiter), taken back when it passes.
        $hit = $this->throttle->hit($key, TwoFactor::CODE_MAX, TwoFactor::CODE_WINDOW);
        if (!$hit['allowed']) {
            return $this->render($request, $this->tooMany($response, $hit['retryAfter']), null, null, null, ['error' => 'err_too_many_attempts']);
        }
        if (!$this->users->verifyPassword($id, (string) ($data['current_password'] ?? ''))) {
            return $this->render($request, $response->withStatus(422), null, null, null, ['error' => 'profile_err_current']);
        }
        try {
            $codes = $this->twoFactor->confirm($id, $code);
        } catch (InvalidOneTimePasswordException) {
            return $this->render($request, $response->withStatus(422), null, null, null, ['error' => 'profile_2fa_err_code']);
        } catch (TwoFactorMechanismNotInitializedException) {
            $this->throttle->release($key);
            return $this->render($request, $response->withStatus(422), null, null, null, ['error' => 'profile_2fa_err_expired']);
        } catch (TwoFactorMechanismAlreadyEnabledException) {
            $this->throttle->release($key);
            return $this->toTwoFactor($response, '');
        }
        $this->throttle->reset($key);
        return $this->render($request, $response, null, null, null, [
            'notice' => 'profile_2fa_on_done',
            'codes'  => array_map([TwoFactor::class, 'format'], $codes),
        ]);
    }

    /** POST /profile/2fa/cancel — drop the setup in progress. */
    public function cancelTwoFactor(Request $request, Response $response): Response
    {
        $this->twoFactor?->cancel((int) ((($this->currentUser)())['id'] ?? 0));
        return $this->toTwoFactor($response, '');
    }

    /**
     * POST /profile/2fa/recovery — new recovery codes (the old ones stop
     * working), shown once. The current password and a code (or a recovery
     * code), like turning 2FA off; same limit.
     */
    public function renewRecoveryCodes(Request $request, Response $response): Response
    {
        $me = ($this->currentUser)();
        $id = (int) ($me['id'] ?? 0);
        if ($this->twoFactor === null || !$this->twoFactor->enabled($id)) {
            return $this->toTwoFactor($response, '');
        }
        $key   = 'admin-2fa-codes:' . $id;
        $error = $this->reconfirm($id, (array) $request->getParsedBody(), $key);
        if ($error !== null) {
            return $this->reconfirmFailed($request, $response, $key, $error, 'codes');
        }
        $codes = $this->twoFactor->renewRecoveryCodes($id, (string) ($me['email'] ?? ''));
        return $this->render($request, $response, null, null, null, [
            'notice' => 'profile_2fa_codes_renewed',
            'codes'  => array_map([TwoFactor::class, 'format'], $codes),
        ]);
    }

    /**
     * Password + code check before a 2FA change of the signed-in account:
     * null = passed (the code is spent), else the error key. Every attempt
     * counts against `$key` (`MAX_ATTEMPTS` per `WINDOW`) before it is
     * checked; passing clears the count.
     */
    private function reconfirm(int $id, array $data, string $key): ?string
    {
        if (!$this->throttle->hit($key, self::MAX_ATTEMPTS, self::WINDOW)['allowed']) {
            return 'err_too_many_attempts';
        }
        $passwordOk = $this->users->verifyPassword($id, (string) ($data['current_password'] ?? ''));
        if (!$passwordOk || !$this->twoFactor?->verify($id, (string) ($data['code'] ?? ''))) {
            return $passwordOk ? 'profile_2fa_err_code' : 'profile_err_current';
        }
        $this->throttle->reset($key);
        return null;
    }

    /** The profile again with reconfirm()'s error, the form $open unfolded: 429 while $key is locked, else 422. */
    private function reconfirmFailed(Request $request, Response $response, string $key, string $error, string $open): Response
    {
        $response = $error === 'err_too_many_attempts'
            ? $this->tooMany($response, $this->throttle->blocked($key))
            : $response->withStatus(422);
        return $this->render($request, $response, null, null, null, ['error' => $error, 'open' => $open]);
    }

    /** POST /profile/2fa/disable — the current password and a code (or a recovery code). */
    public function disableTwoFactor(Request $request, Response $response): Response
    {
        $me   = ($this->currentUser)();
        $id   = (int) ($me['id'] ?? 0);
        $data = (array) $request->getParsedBody();
        $key  = 'admin-2fa-off:' . $id;
        if ($this->twoFactor === null || !$this->twoFactor->enabled($id)) {
            return $this->toTwoFactor($response, '');
        }
        if ($this->twoFactor->required((array) ($me['roles'] ?? []))) {
            return $this->render($request, $response->withStatus(422), null, null, null, ['error' => 'profile_2fa_err_required']);
        }
        $error = $this->reconfirm($id, $data, $key);
        if ($error !== null) {
            return $this->reconfirmFailed($request, $response, $key, $error, 'off');
        }
        $this->twoFactor->disable($id, (string) ($me['email'] ?? ''), 'profile');
        return $this->toTwoFactor($response, '?saved=2fa-off');
    }

    private function toTwoFactor(Response $response, string $query): Response
    {
        return $response->withStatus(303)
            ->withHeader('Location', $this->adminPath . '/profile' . $query . '#two-factor')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** Store the admin colour scheme: system (default) | dark | light. */
    public function updateAppearance(Request $request, Response $response): Response
    {
        $id    = (int) (($this->currentUser)()['id'] ?? 0);
        $theme = (string) (((array) $request->getParsedBody())['theme'] ?? '');
        if (!in_array($theme, UserPrefs::THEMES, true)) {
            return $this->render($request, $response->withStatus(422), null, null, 'profile_err_theme');
        }
        $this->prefs->setTheme($id, $theme);
        return $response->withStatus(303)->withHeader('Location', $this->adminPath . '/profile?saved=appearance');
    }

    public function updatePassword(Request $request, Response $response): Response
    {
        $me   = ($this->currentUser)();
        $id   = (int) ($me['id'] ?? 0);
        $data = (array) $request->getParsedBody();
        $old  = (string) ($data['current_password'] ?? '');
        $new  = (string) ($data['new_password'] ?? '');
        $new2 = (string) ($data['new_password_repeat'] ?? '');
        $key  = 'admin-password:' . $id;

        // Counted before the check (see RateLimiter); the right password clears the count.
        $hit = $this->throttle->hit($key, self::MAX_ATTEMPTS, self::WINDOW);
        if (!$hit['allowed']) {
            return $this->render($request, $this->tooMany($response, $hit['retryAfter']), 'profile_err_throttled');
        }
        if (!$this->users->verifyPassword($id, $old)) {
            return $this->render($request, $response->withStatus(422), 'profile_err_current');
        }
        $this->throttle->reset($key);
        if (mb_strlen($new) < Members::MIN_PASSWORD) {
            return $this->render($request, $response->withStatus(422), 'profile_err_short');
        }
        if (!hash_equals($new, $new2)) {
            return $this->render($request, $response->withStatus(422), 'profile_err_mismatch');
        }

        $this->users->updatePassword($id, $new);
        // Other sessions and "remember me" cookies of the account end; this one stays.
        $this->users->endOtherSessions($id);
        $this->visitor?->signOutElsewhere($id);
        return $response->withStatus(303)->withHeader('Location', $this->adminPath . '/profile?saved=1');
    }

    /** @param array{error?: ?string, notice?: ?string, noticeArg?: ?int, codes?: list<string>, open?: string} $tf */
    private function render(Request $request, Response $response, ?string $errorKey, ?string $noticeKey = null, ?string $themeErrorKey = null, array $tf = []): Response
    {
        $me = ($this->currentUser)();
        $id = (int) ($me['id'] ?? 0);
        $twoFactor = null;
        if ($this->twoFactor !== null) {
            $pending = $this->twoFactor->pending($id, $this->issuer, (string) ($me['email'] ?? ''));
            $twoFactor = [
                'enabled'      => $enabled = $this->twoFactor->enabled($id),
                'recoveryLeft' => $left = $this->twoFactor->recoveryLeft($id),
                'recoveryLow'  => $enabled && $left <= TwoFactor::RECOVERY_LOW && ($tf['codes'] ?? []) === [],
                'open'         => $tf['open'] ?? null,
                'required'     => $this->twoFactor->required((array) ($me['roles'] ?? [])),
                'pending'      => $pending === null ? null : [
                    'secret' => implode(' ', str_split($pending['secret'], 4)),
                    'uri'    => $pending['uri'],
                    'qr'     => QrSvg::render($pending['uri'], 200, 'QR'),
                ],
                'codes'  => $tf['codes'] ?? [],
                'error'  => $tf['error'] ?? null,
                'notice' => $tf['notice'] ?? null,
                'noticeArg' => $tf['noticeArg'] ?? null,
                'trusted' => ($trusted = $this->twoFactor->trusted()) !== null && $enabled ? [
                    'days'    => $trusted->days(),
                    'devices' => $trusted->list($id, TrustedDevices::fromRequest($request)),
                ] : null,
            ];
        }
        return $this->twig->render($response->withHeader('Cache-Control', 'private, no-store'), '@admin/profile.twig', [
            'me'          => $me,
            'account'     => $this->users->find($id),
            'errorKey'    => $errorKey,
            'noticeKey'   => $noticeKey === 'profile_appearance_saved' ? null : $noticeKey,
            'theme'       => $this->prefs->theme($id),
            'themes'      => UserPrefs::THEMES,
            'themeError'  => $themeErrorKey,
            'themeNotice' => $noticeKey === 'profile_appearance_saved' ? $noticeKey : null,
            'minPassword' => Members::MIN_PASSWORD,
            'activeNav'   => 'profile',
            'twoFactor'   => $twoFactor,
            'csrf'        => $this->csrfFields($request),
        ]);
    }
}
