<?php

declare(strict_types=1);

namespace Station0\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Csrf\Guard;
use Station0\Support\Session;

/**
 * Slim's CSRF Guard on a lazily started session (see Session).
 *
 * - POST / PUT / PATCH / DELETE: the session is started and the token
 *   checked as before.
 * - Safe methods with a session in use: as before — the token pair is put
 *   on the request (admin controllers read it from there).
 * - Safe methods without a session: nothing is generated. A template that
 *   renders a form asks for the token through the `csrf` Twig global
 *   (CsrfTwigGlobalMiddleware), which calls tokenPair() — that starts the
 *   session, so the form posts back with a valid token.
 *
 * Tokens live in `$_SESSION['csrf']`; without a real PHP session (CLI,
 * tests) in an array owned by this object.
 */
final class SessionGuard extends Guard
{
    private bool $bound = false;

    public function __construct(ResponseFactoryInterface $responseFactory, private readonly Session $session)
    {
        $storage = [];
        parent::__construct($responseFactory, 'csrf', $storage);
        // Keep the same token valid across the session — async POSTs (uploads, etc.)
        // reuse the token rendered into the page; per-request rotation breaks them.
        $this->setPersistentTokenMode(true);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $safe = in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true);
        if (!$safe) {
            $this->session->start();
        }
        if (!$this->session->started()) {
            return $handler->handle($request);
        }
        $this->bind();
        return parent::process($request, $handler);
    }

    /**
     * The current token pair (`[nameKey => name, valueKey => value]`),
     * created on first use. Starts the session.
     *
     * @return array<string, string>
     */
    public function tokenPair(): array
    {
        $this->session->start();
        $this->bind();
        if ($this->keyPair !== null) {
            return $this->keyPair;
        }
        return $this->loadLastKeyPair() ? $this->keyPair : $this->generateToken();
    }

    /** Point the storage at `$_SESSION['csrf']` once a real session runs. */
    private function bind(): void
    {
        if ($this->bound || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $this->bound = true;
        $this->setStorage();
    }
}
