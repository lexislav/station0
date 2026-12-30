<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Delight\Auth\Auth;
use Delight\Auth\InvalidEmailException;
use Delight\Auth\UserAlreadyExistsException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Station0\Service\AccountLinks;
use Station0\Service\Impersonation;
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
 * The list only shows; everything done to an account is on its own screen
 * (`GET /users/{id}/edit`): name, e-mail, role, suspend / restore, links,
 * 2FA reset, delete. One's own role, suspension and deletion are locked
 * there, and the last admin who can sign in is never demoted, suspended or
 * deleted. An account outside the reach has no screen (403).
 *
 * Links (`AccountLinks`): "Send link" mails a password-reset link
 * (admin accounts) or a one-time sign-in link (members); "Send an
 * invitation" on the new-user form creates the account without a usable
 * password and mails the link instead. Same reach as delete (a chief editor
 * never for an admin), `LINK_MAX` links per account and `LINK_WINDOW`.
 *
 * "Reset 2FA" turns another account's two-factor sign-in off (lost phone),
 * same reach; never one's own (the profile asks for a code). Logged.
 *
 * "Sign in as" (admins only) continues as the account: `Impersonation`.
 */
final class UserController
{
    use Responds;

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
        private readonly ?LoggerInterface $logger = null,
        private readonly ?Impersonation $impersonation = null,
        private readonly string $sitePath = '/',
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
        $all   = $this->users->all();
        $suspended = array_values(array_filter($all, static fn (array $u): bool => $u['suspended']));
        // ?role=member etc. — member accounts can outnumber the editors by far. ?state=suspended.
        $state = ($query['state'] ?? '') === 'suspended' ? 'suspended' : '';
        $role  = is_string($query['role'] ?? null) && isset($this->rolesMap[$query['role']]) && $state === '' ? $query['role'] : '';
        $users = $state !== '' ? $suspended : $all;
        if ($role !== '') {
            $users = array_values(array_filter($users, static fn (array $u): bool => in_array($role, $u['roles'], true)));
        }
        $withTwoFactor = $this->twoFactor?->enabledIds() ?? [];
        foreach ($users as &$u) {
            $u['editable']  = $this->mayManage($u);
            $u['twoFactor'] = isset($withTwoFactor[$u['id']]);
            $u['self']      = $this->isSelf($u['id']);
        }
        unset($u);

        $notice = null;
        if (isset($query['invited']) && ($target = $this->users->find((int) $query['invited'])) !== null) {
            $notice = sprintf($this->t('users_invite_sent'), $target['email']);
        } elseif (isset($query['deleted'])) {
            $notice = $this->t('users_deleted');
        }

        return $this->twig->render($response, '@admin/users/list.twig', [
            'users' => $users,
            'role' => $role,
            'state' => $state,
            'suspendedCount' => count($suspended),
            'roles' => array_keys($this->rolesMap),
            'error' => $error,
            'notice' => $notice,
        ]);
    }

    /** GET /users/{id}/edit — one account and everything that can be done to it. */
    public function edit(Request $request, Response $response, array $args): Response
    {
        $target = $this->users->find((int) $args['id']);
        $refused = $this->refuse($request, $response, $target);
        if ($refused !== null) {
            return $refused;
        }
        // ?done=<what> after a redirect.
        $done = (string) ($request->getQueryParams()['done'] ?? '');
        $error = $done === 'invite_failed' ? sprintf($this->t('err_invite_mail_failed'), $target['email']) : null;
        return $this->renderAccount($request, $response, $target, $error, notice: self::DONE[$done] ?? null);
    }

    /** `?done=` of the account screen ⇒ its notice. */
    private const DONE = [
        'saved'     => 'users_saved',
        'sent'      => 'users_link_sent',
        'suspended' => 'users_suspended_done',
        'restored'  => 'users_restored_done',
        'reset2fa'  => 'users_2fa_reset_done',
    ];

    /** @param array{username?: string, email?: string, role?: string} $old  posted values after an error */
    private function renderAccount(Request $request, Response $response, array $target, ?string $error, array $old = [], ?string $notice = null): Response
    {
        $self = $this->isSelf($target['id']);
        return $this->twig->render($response->withHeader('Cache-Control', 'private, no-store'), '@admin/users/edit.twig', [
            'account'   => $target,
            'self'      => $self,
            // The last admin who can sign in: role, suspension and deletion are locked.
            'lastAdmin' => $this->isLastAdmin($target),
            'values'    => $old + ['username' => $target['username'] ?? '', 'email' => $target['email'], 'role' => $target['roles'][0] ?? ''],
            'roles'     => $this->assignable(),
            'linkKind'  => $this->links?->kindOf($target),
            'twoFactor' => $this->twoFactor?->enabled($target['id']) ?? false,
            'asKind'    => $this->impersonation?->kindOf($target),
            'csrf'      => $this->csrfFields($request),
            'error'     => $error,
            'notice'    => $notice !== null ? sprintf($this->t($notice), $target['email']) : null,
        ]);
    }

    /** POST /users/{id}/update — user name, e-mail, role. */
    public function update(Request $request, Response $response, array $args): Response
    {
        $target = $this->users->find((int) $args['id']);
        $refused = $this->refuse($request, $response, $target);
        if ($refused !== null) {
            return $refused;
        }
        $data     = (array) $request->getParsedBody();
        $username = trim((string) ($data['username'] ?? ''));
        $email    = trim((string) ($data['email'] ?? ''));
        $current  = $target['roles'][0] ?? '';
        $role     = (string) ($data['role'] ?? $current);
        $old      = ['username' => $username, 'email' => $email, 'role' => $role];
        $fail     = fn (string $key, int $status = 422): Response
            => $this->renderAccount($request, $response->withStatus($status), $target, $this->t($key), $old);

        // A member made by a site action may have no user name; it stays that way.
        if ($username === '' && ($target['username'] ?? '') !== '') {
            return $fail('err_username_empty');
        }
        if (mb_strlen($username) > UserRepository::USERNAME_MAX) {
            return $fail('err_username_long');
        }
        // Only a new name is checked: two accounts may share one from before.
        if ($username !== '' && mb_strtolower($username) !== mb_strtolower((string) $target['username'])
            && $this->users->usernameTaken($username, $target['id'])) {
            return $fail('err_username_taken');
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $fail('err_invalid_email');
        }
        if ($this->users->emailTaken($email, $target['id'])) {
            return $fail('err_email_taken');
        }
        if ($role !== $current) {
            if (!in_array($role, $this->assignable(), true)) {
                return $fail('err_role_not_allowed', 403);
            }
            if ($this->isSelf($target['id'])) {
                return $fail('err_role_self');
            }
            if ($this->isLastAdmin($target)) {
                return $fail('err_last_admin');
            }
        }

        $this->users->update($target['id'], $username !== '' ? $username : null, $email, $role !== $current ? $role : null);
        $this->log('Account changed', $target, array_filter([
            'username_changed' => $username !== (string) $target['username'],
            'email_to'         => $email !== $target['email'] ? $email : null,
            'role_from'        => $role !== $current ? $current : null,
            'role_to'          => $role !== $current ? $role : null,
        ]));
        return $this->toAccount($response, $target['id'], 'saved');
    }

    /** POST /users/{id}/suspend — no sign-in anywhere, everything open ends; nothing is deleted. */
    public function suspend(Request $request, Response $response, array $args): Response
    {
        $target = $this->users->find((int) $args['id']);
        $refused = $this->refuse($request, $response, $target);
        if ($refused !== null) {
            return $refused;
        }
        if ($this->isSelf($target['id'])) {
            return $this->renderAccount($request, $response->withStatus(422), $target, $this->t('err_suspend_self'));
        }
        if ($this->isLastAdmin($target)) {
            return $this->renderAccount($request, $response->withStatus(422), $target, $this->t('err_last_admin'));
        }
        $this->users->setSuspended($target['id'], true);
        $this->log('Account suspended', $target);
        return $this->toAccount($response, $target['id'], 'suspended');
    }

    /** POST /users/{id}/restore — a suspended account may sign in again. */
    public function restore(Request $request, Response $response, array $args): Response
    {
        $target = $this->users->find((int) $args['id']);
        $refused = $this->refuse($request, $response, $target);
        if ($refused !== null) {
            return $refused;
        }
        $this->users->setSuspended($target['id'], false);
        $this->log('Account restored', $target);
        return $this->toAccount($response, $target['id'], 'restored');
    }

    /** The answer when the account is gone or out of the signed-in user's reach; null = go on. */
    private function refuse(Request $request, Response $response, ?array $target, string $denied = 'err_user_not_allowed'): ?Response
    {
        if ($target === null) {
            return $this->renderList($request, $response->withStatus(404), $this->t('err_user_not_found'));
        }
        return $this->mayManage($target) ? null : $this->renderList($request, $response->withStatus(403), $this->t($denied));
    }

    /** A chief editor never reaches an account with a role they cannot give (admin). */
    private function mayManage(array $user): bool
    {
        return array_diff($user['roles'], $this->assignable()) === [];
    }

    private function isSelf(int $id): bool
    {
        return $this->auth !== null && $id === (int) $this->auth->getUserId();
    }

    /** Whether $user is the only admin who can sign in (without them everyone is locked out). */
    private function isLastAdmin(array $user): bool
    {
        if ($user['suspended'] || !in_array('admin', $user['roles'], true)) {
            return false;
        }
        foreach ($this->users->all() as $other) {
            if ($other['id'] !== $user['id'] && !$other['suspended'] && in_array('admin', $other['roles'], true)) {
                return false;
            }
        }
        return true;
    }

    private function toAccount(Response $response, int $id, string $done): Response
    {
        return $this->seeOther($response, '/users/' . $id . '/edit?done=' . $done);
    }

    private function log(string $message, array $target, array $context = []): void
    {
        $this->logger?->info($message, ['user' => $target['id'], 'email' => $target['email'], 'by' => $this->actor()] + $context);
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
        } catch (UserAlreadyExistsException) {
            return $this->renderForm($request, $response->withStatus(422), $this->t('err_email_taken'), $old);
        } catch (InvalidEmailException) {
            return $this->renderForm($request, $response->withStatus(422), $this->t('err_invalid_email'), $old);
        } catch (\Throwable $e) {
            return $this->renderForm($request, $response->withStatus(422), $e->getMessage(), $old);
        }

        if ($invite) {
            $this->limiter?->hit('admin-reset:' . $id, self::LINK_MAX, self::LINK_WINDOW);
            try {
                $this->links->send(['id' => $id, 'email' => $email, 'username' => $username, 'roles' => [$role]], true, $this->actor());
            } catch (\Throwable) {
                // The account exists; its screen says so and offers "Send link" again.
                return $this->toAccount($response, $id, 'invite_failed');
            }
            return $this->seeOther($response, '/users?invited=' . $id);
        }

        return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/users');
    }

    /** POST /users/{id}/reset-link — mail the account a reset / sign-in link. */
    public function sendLink(Request $request, Response $response, array $args): Response
    {
        $target = $this->users->find((int) $args['id']);
        // Same reach as delete: a chief editor never for an admin account.
        $refused = $this->refuse($request, $response, $target, 'err_link_not_allowed');
        if ($refused !== null) {
            return $refused;
        }
        if ($this->links === null || $this->links->kindOf($target) === null) {
            return $this->renderAccount($request, $response->withStatus(422), $target, $this->t('err_link_unavailable'));
        }
        if ($target['suspended']) {
            return $this->renderAccount($request, $response->withStatus(422), $target, $this->t('err_link_suspended'));
        }
        if ($this->limiter !== null) {
            $hit = $this->limiter->hit('admin-reset:' . $target['id'], self::LINK_MAX, self::LINK_WINDOW);
            if (!$hit['allowed']) {
                return $this->renderAccount(
                    $request,
                    $this->tooMany($response, $hit['retryAfter']),
                    $target,
                    $this->t('err_too_many_attempts'),
                );
            }
        }
        try {
            $this->links->send($target, false, $this->actor());
        } catch (\Throwable $e) {
            return $this->renderAccount($request, $response->withStatus(502), $target, sprintf($this->t('err_link_mail_failed'), $target['email']));
        }
        return $this->toAccount($response, $target['id'], 'sent');
    }

    /** POST /users/{id}/2fa-reset — turn the account's two-factor sign-in off. */
    public function resetTwoFactor(Request $request, Response $response, array $args): Response
    {
        $target = $this->users->find((int) $args['id']);
        $refused = $this->refuse($request, $response, $target, 'err_2fa_reset_not_allowed');
        if ($refused !== null) {
            return $refused;
        }
        if ($this->isSelf($target['id']) || $this->twoFactor === null) {
            return $this->renderAccount($request, $response->withStatus(422), $target, $this->t('err_2fa_reset_self'));
        }
        $this->twoFactor->disable($target['id'], $this->actor(), 'users-reset');
        return $this->toAccount($response, $target['id'], 'reset2fa');
    }

    /** POST /users/{id}/impersonate — an admin continues as this account. */
    public function impersonate(Request $request, Response $response, array $args): Response
    {
        $target = $this->users->find((int) $args['id']);
        $refused = $this->refuse($request, $response, $target);
        if ($refused !== null) {
            return $refused;
        }
        if ($this->impersonation?->kindOf($target) === null) {
            return $this->renderAccount($request, $response->withStatus(422), $target, $this->t('err_as_unavailable'));
        }
        return $response->withStatus(303)
            ->withHeader('Location', $this->impersonation->start($target) === 'site' ? $this->sitePath : $this->adminPath)
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * POST /impersonation/stop — back to one's own account. Open to any role
     * (the session may be a contributor's) and without an admin session: a
     * member pass ends either way.
     */
    public function stopImpersonation(Request $request, Response $response): Response
    {
        $left = $this->impersonation?->stop();
        return $this->seeOther($response, $left !== null ? '/users/' . $left . '/edit' : '');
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
        $target = $this->users->find((int) $args['id']);
        // A chief editor cannot delete an account with a role they cannot give (admin).
        $refused = $this->refuse($request, $response, $target, 'err_delete_not_allowed');
        if ($refused !== null) {
            return $refused;
        }
        if ($this->isSelf($target['id'])) {
            return $this->renderAccount($request, $response->withStatus(422), $target, $this->t('err_delete_self'));
        }
        // Would lock everyone out.
        if ($this->isLastAdmin($target)) {
            return $this->renderAccount($request, $response->withStatus(422), $target, $this->t('err_delete_last_admin'));
        }

        $this->users->delete($target['id']);
        // The id only: the address goes with the account.
        $this->logger?->info('Account deleted', ['user' => $target['id'], 'by' => $this->actor()]);
        return $this->seeOther($response, '/users?deleted=1');
    }
}
