<?php

declare(strict_types=1);

namespace Station0\Middleware;

use Delight\Auth\Auth;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Station0\Support\Roles;

/**
 * 403 unless the signed-in user has the role or one above it
 * (`Support\Roles`: admin ⊃ chief-editor ⊃ editor); `admin` always passes.
 */
final class RoleMiddleware implements MiddlewareInterface
{
    /** @var list<int> */
    private readonly array $masks;

    /** @param Auth|\Closure(): Auth $auth  a closure keeps Auth (and the session) unbuilt until a request reaches the route */
    public function __construct(private readonly Auth|\Closure $auth, array $rolesMap, string $roleName)
    {
        if (!isset($rolesMap[$roleName])) {
            throw new \InvalidArgumentException("Unknown role: {$roleName}");
        }
        $this->masks = Roles::grantingMasks($roleName, $rolesMap);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $auth = $this->auth instanceof \Closure ? ($this->auth)() : $this->auth;
        if (!$auth->isLoggedIn() || !$auth->hasAnyRole(...$this->masks)) {
            $response = (new ResponseFactory())->createResponse(403);
            $response->getBody()->write('Forbidden');
            return $response;
        }
        return $handler->handle($request);
    }
}
