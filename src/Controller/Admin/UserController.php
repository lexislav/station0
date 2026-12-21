<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Delight\Auth\Auth;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Station0\Service\AccountLinks;
use Station0\Service\RateLimiter;
use Station0\Service\TwoFactor;
use Station0\Service\UserRepository;
use Station0\Support\Roles;
use Station0\Service\Members;

/**
 * Admin accounts. Open to admins and chief editors (route role
 * `chief-editor`); a chief editor gives and removes every role except
 * `admin` (`Roles::assignable()`), so admin accounts are out of their reach.
 *
 * Links (`AccountLinks`): "Send link" on a row mails a password-reset link
 * (admin accounts) or a one-time sign-in link (members); "Send an
 * invitation" on the new-user form creates the account without a usable
 * password and mails the link instead. Same reach as delete (a chief editor
 * never for an admin), `LINK_MAX` links per account and `LINK_WINDOW`.
 *
 * "Reset 2FA" turns another account's two-factor sign-in off (lost phone),
 * same reach; never one's own (the profile asks for a code). Logged.
 */
final class UserController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly Twig $twig,
        private readonly Guard $csrf,
        private readonly array $rolesMap,
        private readonly string $adminPath,
        private readonly ?Auth $auth = null,
        private readonly array $lang = [],
        private readonly ?AccountLinks $links = null,
        private readonly ?RateLimiter $limiter = null,
        private readonly ?TwoFactor $twoFactor = null,
    ) {}

    /** Links (reset or invitation) per target account and window. */
    public const LINK_MAX    = 5;
    public const LINK_WINDOW = 3600;

    public function index(Request $request, Response $response): Response
    {
        return $this->renderList($request, $response);
    }

    private function renderList(Request $request, Response $response, ?string $error = null): Response
    {
        $query = $request->getQueryParams();
        // ?role=member etc. — member accounts can outnumber the editors by far.
        $role  = (string) ($request->getQueryParams()['role'] ?? '');
        $users = $this->users->all();
        if ($role !== '' && isset($this->rolesMap[$role])) {
            $users = array_values(array_filter($users, fn (array $u) => in_array($role, $u['roles'], true)));
        } else {
            $role = '';
        }
        $assignable = $this->assignable();
        $withTwoFactor = $this->twoFactor?->enabledIds() ?? [];
        $self = $this->auth !== null ? (int) $this->auth->getUserId() : 0;
        foreach ($users as &$u) {
            $u['deletable'] = array_diff($u['roles'], $assignable) === [];
            $u['linkKind']  = $u['deletable'] ? $this->links?->kindOf($u) : null;
            $u['twoFactor'] = isset($withTwoFactor[$u['id']]);
            $u['twoFactorResettable'] = $u['twoFactor'] && $u['deletable'] && $u['id'] !== $self;
        }
        unset($u);

        // ?sent=<id> | ?invited=<id> | ?invite_failed=<id> after a redirect.
        $notice = null;
        foreach (['sent' => 'users_link_sent', 'invited' => 'users_invite_sent', 'reset2fa' => 'users_2fa_reset_done'] as $param => $key) {
            if (isset($query[$param]) && ($target = $this->users->find((int) $query[$param])) !== null) {
                $notice = sprintf($this->t($key), $target['email']);
            }
        }
        if ($error === null && isset($query['invite_failed']) && ($target = $this->users->find((int) $query['invite_failed'])) !== null) {
            $error = sprintf($this->t('err_invite_mail_failed'), $target['email']);
        }

        return $this->twig->render($response, '@admin/users/list.twig', [
            'users' => $users,
            'role' => $role,
            'csrf' => $this->csrfFields($request),
            'roles' => array_keys($this->rolesMap),
            'error' => $error,
            'notice' => $notice,
        ]);
    }

    /**
     * Roles the signed-in user may give / take away; every role without an
     * Auth (tests, scripts).
     *
     * @return list<string>
     */
    private function assignable(): array
    {
        if ($this->auth === null) {
            return array_keys($this->rolesMap);
        }
        $held = array_keys(array_filter($this->rolesMap, fn (int $mask) => $this->auth->hasRole($mask)));
        return Roles::assignable($held, $this->rolesMap);
    }

    private function renderForm(Request $request, Response $response, ?string $error, array $old = []): Response
    {
        $roles = $this->assignable();
        return $this->twig->render($response, '@admin/users/new.twig', [
            'csrf' => $this->csrfFields($request),
            'roles' => $roles,
            'canInvite' => $this->links !== null,
            // The lowest admin role by default (roles.php order: highest first).
            'defaultRole' => in_array(Roles::EDITOR, $roles, true) ? Roles::EDITOR : ($roles[0] ?? ''),
            'old' => $old,
            'error' => $error,
        ]);
    }

    private function t(string $key): string
    {
        return $this->lang[$key] ?? $key;
    }

    public function createForm(Request $request, Response $response): Response
    {
        return $this->renderForm($request, $response, null);
    }

    public function store(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $username = trim((string) ($data['username'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $role = (string) ($data['role'] ?? 'editor');
        $invite = $this->links !== null && ($data['invite'] ?? '') === '1';
        $old  = ['username' => $username, 'email' => $email, 'role' => $role, 'invite' => $invite];

        if ($username === '') {
            return $this->renderForm($request, $response->withStatus(422), $this->t('err_username_empty'), $old);
        }
        if (isset($this->rolesMap[$role]) && !in_array($role, $this->assignable(), true)) {
            return $this->renderForm($request, $response->withStatus(403), $this->t('err_role_not_allowed'), $old);
        }
        if ($invite) {
            if (!isset($this->rolesMap[$role]) || $this->links->kindOf(['roles' => [$role]]) === null) {
                return $this->renderForm($request, $response->withStatus(422), $this->t('err_link_unavailable'), $old);
            }
            // Nobody knows this one; the account opens with the invitation link.
            $password = bin2hex(random_bytes(32));
        } elseif (mb_strlen($password) < Members::MIN_PASSWORD) {
            return $this->renderForm($request, $response->withStatus(422), $this->t('err_password_min'), $old);
        }

        try {
            $id = $this->users->create($email, $password, $role, $username);
        } catch (\Throwable $e) {
            return $this->renderForm($request, $response->withStatus(422), $e->getMessage(), $old);
        }

        if ($invite) {
            $this->limiter?->hit('admin-reset:' . $id, self::LINK_MAX, self::LINK_WINDOW);
            try {
                $this->links->send(['id' => $id, 'email' => $email, 'username' => $username, 'roles' => [$role]], true, $this->actor());
            } catch (\Throwable) {
                // The account exists; the list says so and offers "Send link" again.
                return $this->seeOther($response, '/users?invite_failed=' . $id);
            }
            return $this->seeOther($response, '/users?invited=' . $id);
        }

        return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/users');
    }

    /** POST /users/{id}/reset-link — mail the account a reset / sign-in link. */
    public function sendLink(Request $request, Response $response, array $args): Response
    {
        $target = $this->users->find((int) $args['id']);
        if ($target === null || $this->links === null) {
            return $this->renderList($request, $response->withStatus(404), $this->t('err_user_not_found'));
        }
        // Same reach as delete: a chief editor never for an admin account.
        if (array_diff($target['roles'], $this->assignable()) !== []) {
            return $this->renderList($request, $response->withStatus(403), $this->t('err_link_not_allowed'));
        }
        if ($this->links->kindOf($target) === null) {
            return $this->renderList($request, $response->withStatus(422), $this->t('err_link_unavailable'));
        }
        if ($this->limiter !== null) {
            $hit = $this->limiter->hit('admin-reset:' . $target['id'], self::LINK_MAX, self::LINK_WINDOW);
            if (!$hit['allowed']) {
                return $this->renderList(
                    $request,
                    $response->withStatus(429)->withHeader('Retry-After', (string) $hit['retryAfter']),
                    $this->t('err_too_many_attempts'),
                );
            }
        }
        try {
            $this->links->send($target, false, $this->actor());
        } catch (\Throwable $e) {
            return $this->renderList($request, $response->withStatus(502), sprintf($this->t('err_link_mail_failed'), $target['email']));
        }
        return $this->seeOther($response, '/users?sent=' . $target['id']);
    }

    /** POST /users/{id}/2fa-reset — turn the account's two-factor sign-in off. */
    public function resetTwoFactor(Request $request, Response $response, array $args): Response
    {
        $target = $this->users->find((int) $args['id']);
        if ($target === null || $this->twoFactor === null) {
            return $this->renderList($request, $response->withStatus(404), $this->t('err_user_not_found'));
        }
        if ($this->auth !== null && $target['id'] === (int) $this->auth->getUserId()) {
            return $this->renderList($request, $response->withStatus(422), $this->t('err_2fa_reset_self'));
        }
        if (array_diff($target['roles'], $this->assignable()) !== []) {
            return $this->renderList($request, $response->withStatus(403), $this->t('err_2fa_reset_not_allowed'));
        }
        $this->twoFactor->disable($target['id'], $this->actor(), 'users-reset');
        return $this->seeOther($response, '/users?reset2fa=' . $target['id']);
    }

    private function seeOther(Response $response, string $path): Response
    {
        return $response->withStatus(303)
            ->withHeader('Location', $this->adminPath . $path)
            ->withHeader('Cache-Control', 'no-store');
    }

    /** Who sends a link, for the log. */
    private function actor(): string
    {
        try {
            return $this->auth !== null ? (string) $this->auth->getEmail() : '';
        } catch (\Throwable) {
            return '';
        }
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $id      = (int) $args['id'];
        $allUsers = $this->users->all();

        // Block deleting your own account.
        if ($this->auth !== null && $id === (int) $this->auth->getUserId()) {
            return $this->renderList($request, $response->withStatus(422), $this->t('err_delete_self'));
        }

        // Block deleting the last remaining admin (would lock everyone out).
        $target = null;
        foreach ($allUsers as $u) {
            if ($u['id'] === $id) {
                $target = $u;
                break;
            }
        }
        // A chief editor cannot delete an account with a role they cannot give (admin).
        if ($target !== null && array_diff($target['roles'], $this->assignable()) !== []) {
            return $this->renderList($request, $response->withStatus(403), $this->t('err_delete_not_allowed'));
        }
        if ($target !== null && in_array('admin', $target['roles'], true)) {
            $adminCount = count(array_filter(
                $allUsers,
                static fn (array $u): bool => in_array('admin', $u['roles'], true),
            ));
            if ($adminCount <= 1) {
                return $this->renderList($request, $response->withStatus(422), $this->t('err_delete_last_admin'));
            }
        }

        $this->users->delete($id);
        return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/users');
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
}
