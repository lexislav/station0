<?php

declare(strict_types=1);

namespace Station0\Middleware;

use Delight\Auth\Auth;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;
use Station0\Service\Impersonation;
use Station0\Service\TwoFactor;
use Station0\Service\UserRepository;
use Station0\Support\Roles;

final class AuthMiddleware implements MiddlewareInterface
{
    /** Under the admin path: asked by the edit forms before a save (`AuthController::status()`). */
    public const STATUS_PATH = '/login/status';

    public function __construct(
        private readonly Auth $auth,
        private readonly UserRepository $users,
        private readonly string $adminPath,
        private readonly Twig $twig,
        private readonly array $rolesMap,
        /** Role names allowed into the admin (config `admin.roles`). */
        private readonly array $adminRoles = ['admin', 'chief-editor', 'editor', 'contributor'],
        /** `admin.require2fa`: accounts it applies to reach only their profile until 2FA is on. */
        private readonly ?TwoFactor $twoFactor = null,
        private readonly ?Impersonation $impersonation = null,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $refused = $this->refusal($request);
        if ($refused !== null) {
            return $this->isStatus($request) ? $this->signedOut() : $refused;
        }
        if ($this->fromOtherAccount($request)) {
            return $this->twig->render((new ResponseFactory())->createResponse(409)->withHeader('Cache-Control', 'private, no-store'), '@admin/other-account.twig');
        }
        if ($this->impersonation?->inAdmin() !== null && $this->isPersonal($request)) {
            return $this->twig->render((new ResponseFactory())->createResponse(403)->withHeader('Cache-Control', 'private, no-store'), '@admin/impersonation-closed.twig');
        }
        $this->twig->getEnvironment()->addGlobal('user', [
            'email'   => $this->auth->getEmail(),
            'isAdmin' => $this->auth->hasRole($this->rolesMap['admin']),
            'isChief' => $this->auth->hasAnyRole(...Roles::grantingMasks(Roles::CHIEF_EDITOR, $this->rolesMap)),
        ]);
        return $handler->handle($request);
    }

    /** The answer for a request that may not go on; null = signed in and allowed. */
    private function refusal(ServerRequestInterface $request): ?ResponseInterface
    {
        if (!$this->auth->isLoggedIn()) {
            $response = (new ResponseFactory())->createResponse(302);
            $target = $this->users->hasAny() ? '/login' : '/setup';
            return $response->withHeader('Location', $this->adminPath . $target);
        }
        if (!$this->mayEnter()) {
            // Signed in, but with a role that has no admin access (e.g. `member`).
            $response = (new ResponseFactory())->createResponse(403);
            $response->getBody()->write('Forbidden');
            return $response;
        }
        if ($this->mustSetUpTwoFactor($request)) {
            return (new ResponseFactory())->createResponse(303)
                ->withHeader('Location', $this->adminPath . '/profile?2fa=required#two-factor')
                ->withHeader('Cache-Control', 'no-store');
        }
        return null;
    }

    private function isStatus(ServerRequestInterface $request): bool
    {
        return rawurldecode($request->getUri()->getPath()) === rtrim($this->adminPath, '/') . self::STATUS_PATH;
    }

    /** Nothing but "a save would not get through now": no reason, no account. */
    private function signedOut(): ResponseInterface
    {
        $response = (new ResponseFactory())->createResponse()
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'private, no-store');
        $response->getBody()->write('{"signedIn":false}');
        return $response;
    }

    /**
     * An edit form opened by another account (`form_user`): the CSRF token
     * survives a sign-out and sign-in in the same browser, so without this
     * the text would be saved under the wrong name. The form asks before it
     * posts (unsaved.js); this holds when it could not.
     */
    private function fromOtherAccount(ServerRequestInterface $request): bool
    {
        $body = $request->getMethod() === 'POST' ? $request->getParsedBody() : null;
        $user = is_array($body) ? ($body['form_user'] ?? '') : '';
        return is_string($user) && $user !== '' && $user !== (string) $this->auth->getUserId();
    }

    /** What an admin signed in as someone else never opens: the account's secrets, other accounts. */
    private function isPersonal(ServerRequestInterface $request): bool
    {
        $path = rawurldecode($request->getUri()->getPath());
        $base = rtrim($this->adminPath, '/');
        foreach ([$base . '/profile', $base . '/users'] as $closed) {
            if ($path === $closed || str_starts_with($path, $closed . '/')) {
                return true;
            }
        }
        return false;
    }

    /** Policy applies, 2FA is off, and the request is not for the profile or sign-out. */
    private function mustSetUpTwoFactor(ServerRequestInterface $request): bool
    {
        if ($this->twoFactor === null || !$this->twoFactor->hasPolicy() || $this->impersonation?->inAdmin() !== null) {
            return false;
        }
        $path = $request->getUri()->getPath();
        $base = rtrim($this->adminPath, '/');
        if ($path === $base . '/logout' || $path === $base . '/profile' || str_starts_with($path, $base . '/profile/')) {
            return false;
        }
        $held = array_keys(array_filter($this->rolesMap, fn (int $mask) => $this->auth->hasRole($mask)));
        return $this->twoFactor->required($held) && !$this->twoFactor->enabled((int) $this->auth->getUserId());
    }

    private function mayEnter(): bool
    {
        foreach ($this->adminRoles as $name) {
            if (isset($this->rolesMap[$name]) && $this->auth->hasRole($this->rolesMap[$name])) {
                return true;
            }
        }
        return false;
    }
}
