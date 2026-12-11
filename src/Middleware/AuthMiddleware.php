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
        private readonly array $adminRoles = ['admin', 'chief-editor', 'editor'],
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
        $this->twig->getEnvironment()->addGlobal('user', [
            'email'   => $this->auth->getEmail(),
            'isAdmin' => $this->auth->hasRole($this->rolesMap['admin']),
            'isChief' => $this->auth->hasAnyRole(...Roles::grantingMasks(Roles::CHIEF_EDITOR, $this->rolesMap)),
        ]);
        return $handler->handle($request);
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
