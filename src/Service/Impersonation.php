<?php

declare(strict_types=1);

namespace Station0\Service;

use Delight\Auth\Auth;
use Delight\Auth\Role;
use Delight\Auth\Status;
use Delight\Auth\UserManager;
use Psr\Log\LoggerInterface;

/**
 * "Sign in as": an admin sees the site or the administration with another
 * account's eyes (Users → account → Access), without its password.
 *
 *   - An account that enters the admin: the admin's own session is switched
 *     to it (Delight's logInAsUserById(), no change of its last sign-in);
 *     who stands behind it is kept in the session (SESSION). guard() checks
 *     on every request that this admin still may.
 *   - A member: a pass of the public site for PASS_TTL, ended with the
 *     browser, with `impersonated_by` in its meta; the admin session stays.
 *
 * Never an admin account, a suspended one or one's own. While it lasts, the
 * account's secrets stay closed: no profile, no Users screen
 * (AuthMiddleware), no password change or deletion on the site
 * (MemberAuthController). Start and end are logged.
 */
final class Impersonation
{
    /** Session key: {id, email, force, remembered, as} of the admin behind the session. */
    public const SESSION = 'station0_impersonator';

    /** Key in the meta of a member pass: {id, email, force} of the admin behind it. */
    public const META = 'impersonated_by';

    /** How long a member pass made this way lasts (seconds). */
    public const PASS_TTL = 3600;

    /**
     * @param \Closure(): Auth    $auth
     * @param \Closure(): Visitor $visitor
     * @param list<string>        $adminRoles role names that enter the admin
     * @param bool                $memberSite whether the site has member sign-in (`access.loginPath`)
     */
    public function __construct(
        private readonly \PDO $pdo,
        private readonly \Closure $auth,
        private readonly \Closure $visitor,
        private readonly array $adminRoles,
        private readonly bool $memberSite,
        private readonly LoggerInterface $logger,
    ) {}

    /** What signing in as $account opens for the signed-in user: 'admin', 'site' or null = not possible. */
    public function kindOf(array $account): ?string
    {
        $auth = ($this->auth)();
        if (!$auth->isLoggedIn() || !$auth->hasRole(Role::ADMIN) || $this->inAdmin() !== null
            || $account['id'] === (int) $auth->getUserId()
            || $account['suspended'] || in_array('admin', $account['roles'], true)) {
            return null;
        }
        if (array_intersect($account['roles'], $this->adminRoles) !== []) {
            return 'admin';
        }
        return $this->memberSite && $account['roles'] !== [] ? 'site' : null;
    }

    /** Continue as $account; returns its kindOf(). */
    public function start(array $account): string
    {
        $kind = $this->kindOf($account) ?? throw new \LogicException('This account cannot be signed in as.');
        $auth = ($this->auth)();
        $by   = [
            'id'    => (int) $auth->getUserId(),
            'email' => (string) $auth->getEmail(),
            'force' => $this->forceLogout((int) $auth->getUserId()),
        ];
        $visitor = ($this->visitor)();
        if ($kind === 'site') {
            $visitor->signInAs($account['id'], self::PASS_TTL, [self::META => $by]);
        } else {
            if ($visitor->isImpersonated()) {
                $visitor->signOut();
            }
            $by['remembered'] = (bool) $auth->isRemembered();
            $this->become($account['id'], $this->forceLogout($account['id']), false);
            $_SESSION[self::SESSION] = $by + ['as' => $account['id']];
        }
        $this->logger->info('Signed in as another user', ['user' => $account['id'], 'email' => $account['email'], 'where' => $kind, 'by' => $by['email']]);
        return $kind;
    }

    /** Back to the admin's own account. Returns the id of the account left; null = nothing to end. */
    public function stop(): ?int
    {
        $visitor = ($this->visitor)();
        $left    = null;
        if ($visitor->isImpersonated()) {
            $left = $visitor->current()['userId'];
            $visitor->signOut();
        }
        $by = $this->inAdmin();
        if ($by !== null) {
            $left = $by['as'];
            $this->become($by['id'], $by['force'], $by['remembered']);
            unset($_SESSION[self::SESSION]);
        }
        if ($left !== null) {
            $this->logger->info('Back from another user', ['user' => $left, 'by' => (string) (($this->auth)()->getEmail() ?? '')]);
        }
        return $left;
    }

    /** The admin behind the session of the administration; null = the user is themself. */
    public function inAdmin(): ?array
    {
        if (!isset($_SESSION[self::SESSION])) {
            return null;
        }
        // Built once per request, which checks the key (guard()).
        return ($this->auth)()->isLoggedIn() ? ($_SESSION[self::SESSION] ?? null) : null;
    }

    /** Name of the account shown on the site instead of one's own, for the bar; null = one's own. */
    public function onSite(): ?string
    {
        $visitor = ($this->visitor)();
        return $visitor->isImpersonated() || $this->inAdmin() !== null ? ($visitor->current()['label'] ?? null) : null;
    }

    /**
     * Once per request, right after Auth read the session: the admin behind
     * a switched session must still be one who can sign in, and must not have
     * been signed out elsewhere since. Otherwise the session ends.
     */
    public static function guard(Auth $auth, \PDO $pdo): void
    {
        $by = $_SESSION[self::SESSION] ?? null;
        if ($by === null) {
            return;
        }
        if ($auth->isLoggedIn() && $auth->getUserId() === ($by['as'] ?? null)) {
            if (self::valid($pdo, $by)) {
                return;
            }
            $auth->logOut();
        }
        unset($_SESSION[self::SESSION]);
    }

    /** Whether the admin in $by ({id, force}) still may stand behind another account. */
    public static function valid(\PDO $pdo, mixed $by): bool
    {
        if (!is_array($by)) {
            return false;
        }
        $stmt = $pdo->prepare('SELECT status, roles_mask, force_logout FROM users WHERE id = ?');
        $stmt->execute([(int) ($by['id'] ?? 0)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false
            && (int) $row['status'] === Status::NORMAL
            && ((int) $row['roles_mask'] & Role::ADMIN) === Role::ADMIN
            && (int) $row['force_logout'] === (int) ($by['force'] ?? -1);
    }

    /**
     * Delight marks such a session as never to be signed out by force; the
     * account's real counter puts that back, so suspending it still works.
     */
    private function become(int $id, int $force, bool $remembered): void
    {
        ($this->auth)()->admin()->logInAsUserById($id);
        $_SESSION[UserManager::SESSION_FIELD_FORCE_LOGOUT] = $force;
        $_SESSION[UserManager::SESSION_FIELD_REMEMBERED]   = $remembered;
    }

    private function forceLogout(int $id): int
    {
        $stmt = $this->pdo->prepare('SELECT force_logout FROM users WHERE id = ?');
        $stmt->execute([$id]);
        return (int) $stmt->fetchColumn();
    }
}
