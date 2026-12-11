<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Delight\Auth\Auth;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Station0\Service\UserRepository;
use Station0\Support\Roles;

/**
 * Admin accounts. Open to admins and chief editors (route role
 * `chief-editor`); a chief editor gives and removes every role except
 * `admin` (`Roles::assignable()`), so admin accounts are out of their reach.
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
    ) {}

    public function index(Request $request, Response $response): Response
    {
        return $this->renderList($request, $response);
    }

    private function renderList(Request $request, Response $response, ?string $error = null): Response
    {
        // ?role=member etc. — member accounts can outnumber the editors by far.
        $role  = (string) ($request->getQueryParams()['role'] ?? '');
        $users = $this->users->all();
        if ($role !== '' && isset($this->rolesMap[$role])) {
            $users = array_values(array_filter($users, fn (array $u) => in_array($role, $u['roles'], true)));
        } else {
            $role = '';
        }
        $assignable = $this->assignable();
        foreach ($users as &$u) {
            $u['deletable'] = array_diff($u['roles'], $assignable) === [];
        }
        unset($u);
        return $this->twig->render($response, '@admin/users/list.twig', [
            'users' => $users,
            'role' => $role,
            'csrf' => $this->csrfFields($request),
            'roles' => array_keys($this->rolesMap),
            'error' => $error,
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
        $old  = ['username' => $username, 'email' => $email, 'role' => $role];

        if ($username === '') {
            return $this->renderForm($request, $response->withStatus(422), $this->t('err_username_empty'), $old);
        }
        if (isset($this->rolesMap[$role]) && !in_array($role, $this->assignable(), true)) {
            return $this->renderForm($request, $response->withStatus(403), $this->t('err_role_not_allowed'), $old);
        }

        try {
            $this->users->create($email, $password, $role, $username);
        } catch (\Throwable $e) {
            return $this->renderForm($request, $response->withStatus(422), $e->getMessage(), $old);
        }

        return $response->withStatus(302)->withHeader('Location', $this->adminPath . '/users');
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
