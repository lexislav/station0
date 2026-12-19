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
use Station0\Service\TwoFactor;
use Station0\Service\UserRepository;
use Station0\Support\Roles;

final class AuthMiddleware implements MiddlewareInterface
{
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
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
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
        $this->twig->getEnvironment()->addGlobal('user', [
            'email'   => $this->auth->getEmail(),
            'isAdmin' => $this->auth->hasRole($this->rolesMap['admin']),
            'isChief' => $this->auth->hasAnyRole(...Roles::grantingMasks(Roles::CHIEF_EDITOR, $this->rolesMap)),
        ]);
        return $handler->handle($request);
    }

    /** Policy applies, 2FA is off, and the request is not for the profile or sign-out. */
    private function mustSetUpTwoFactor(ServerRequestInterface $request): bool
    {
        if ($this->twoFactor === null || !$this->twoFactor->hasPolicy()) {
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
