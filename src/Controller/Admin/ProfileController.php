<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Station0\Service\Members;
use Station0\Service\RateLimiter;
use Station0\Service\UserRepository;

/**
 * The signed-in user's own page (`{adminPath}/profile`): e-mail, user name,
 * role, and a password change that asks for the current password.
 * Wrong current passwords are throttled (5 per 15 minutes per account).
 */
final class ProfileController
{
    private const MAX_ATTEMPTS = 5;
    private const WINDOW       = 900;

    /** @param \Closure(): array<string, mixed> $currentUser  The `admin.user` closure. */
    public function __construct(
        private readonly UserRepository $users,
        private readonly Twig $twig,
        private readonly Guard $csrf,
        private readonly RateLimiter $throttle,
        private readonly \Closure $currentUser,
        private readonly string $adminPath,
    ) {}

    public function show(Request $request, Response $response): Response
    {
        $saved = ($request->getQueryParams()['saved'] ?? '') === '1';
        return $this->render($request, $response, null, $saved ? 'profile_password_changed' : null);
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

        if ($this->throttle->blocked($key) > 0) {
            return $this->render($request, $response->withStatus(429), 'profile_err_throttled');
        }
        if (!$this->users->verifyPassword($id, $old)) {
            $this->throttle->hit($key, self::MAX_ATTEMPTS, self::WINDOW);
            return $this->render($request, $response->withStatus(422), 'profile_err_current');
        }
        if (mb_strlen($new) < Members::MIN_PASSWORD) {
            return $this->render($request, $response->withStatus(422), 'profile_err_short');
        }
        if (!hash_equals($new, $new2)) {
            return $this->render($request, $response->withStatus(422), 'profile_err_mismatch');
        }

        $this->users->updatePassword($id, $new);
        $this->throttle->reset($key);
        return $response->withStatus(303)->withHeader('Location', $this->adminPath . '/profile?saved=1');
    }

    private function render(Request $request, Response $response, ?string $errorKey, ?string $noticeKey = null): Response
    {
        $me = ($this->currentUser)();
        return $this->twig->render($response->withHeader('Cache-Control', 'private, no-store'), '@admin/profile.twig', [
            'me'          => $me,
            'account'     => $this->users->find((int) ($me['id'] ?? 0)),
            'errorKey'    => $errorKey,
            'noticeKey'   => $noticeKey,
            'minPassword' => Members::MIN_PASSWORD,
            'activeNav'   => 'profile',
            'csrf'        => [
                'nameKey'  => $this->csrf->getTokenNameKey(),
                'valueKey' => $this->csrf->getTokenValueKey(),
                'name'     => $request->getAttribute($this->csrf->getTokenNameKey()),
                'value'    => $request->getAttribute($this->csrf->getTokenValueKey()),
            ],
        ]);
    }
}
