<?php

declare(strict_types=1);

namespace Station0\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Station0\Support\Session;

/**
 * Starts the session up front only where it is always needed: a request
 * that carries one (session or admin remember cookie), the admin and the
 * member sign-in routes. Everything else starts it on use (Session).
 *
 * After the app answered: a response of a request that used the session
 * gets `Cache-Control: private, no-store` unless it set its own.
 */
final class SessionMiddleware implements MiddlewareInterface
{
    /** @param list<string> $paths path prefixes that always start the session (admin, loginPath) */
    public function __construct(
        private readonly Session $session,
        private readonly array $paths,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->session->resumable($request->getCookieParams()) || $this->always(rawurldecode($request->getUri()->getPath()))) {
            $this->session->start();
        }

        $response = $handler->handle($request);

        if ($this->session->started() && !$response->hasHeader('Cache-Control')) {
            $response = $response->withHeader('Cache-Control', 'private, no-store');
        }
        return $response;
    }

    private function always(string $path): bool
    {
        foreach ($this->paths as $root) {
            $root = rtrim($root, '/');
            if ($root !== '' && ($path === $root || str_starts_with($path, $root . '/'))) {
                return true;
            }
        }
        return false;
    }
}
