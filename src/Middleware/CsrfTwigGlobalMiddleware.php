<?php

declare(strict_types=1);

namespace Station0\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Views\Twig;
use Station0\Support\CsrfToken;

/** The `csrf` Twig global — lazy, see CsrfToken. */
final class CsrfTwigGlobalMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly SessionGuard $csrf,
        private readonly Twig $twig,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $name  = $request->getAttribute($this->csrf->getTokenNameKey());
        $value = $request->getAttribute($this->csrf->getTokenValueKey());
        $this->twig->getEnvironment()->addGlobal('csrf', new CsrfToken(
            $this->csrf,
            is_string($name) ? $name : null,
            is_string($value) ? $value : null,
        ));

        return $handler->handle($request);
    }
}
