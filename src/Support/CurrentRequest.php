<?php

declare(strict_types=1);

namespace Station0\Support;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The request being handled, for code that runs outside a controller (plugin
 * head contributors called from Twig, the search log). Set by a middleware just inside the
 * plugin middleware (Bootstrap::app()), so it carries the language and
 * routing-independent attributes; null in the console.
 */
final class CurrentRequest
{
    private ?ServerRequestInterface $request = null;

    public function set(ServerRequestInterface $request): void
    {
        $this->request = $request;
    }

    public function get(): ?ServerRequestInterface
    {
        return $this->request;
    }
}
