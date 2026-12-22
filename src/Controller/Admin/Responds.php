<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Answers the admin controllers share: JSON, plain 403, 429, and the CSRF
 * fields for a template. csrfFields() reads the controller's own `$csrf`
 * (Slim\Csrf\Guard).
 */
trait Responds
{
    /**
     * $data as JSON; the status is the one $response already has. Text that
     * is not valid UTF-8 (a posted URL, a file name) gets U+FFFD instead of
     * failing the whole answer.
     */
    private function json(Response $response, array $data): Response
    {
        $response->getBody()->write(json_encode(
            $data,
            $this->jsonFlags() | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        ));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** How json() escapes; a controller with another format defines its own. */
    private function jsonFlags(): int
    {
        return JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    }

    private function forbidden(Response $response): Response
    {
        $response->getBody()->write('Forbidden');
        return $response->withStatus(403);
    }

    /** 429 with `Retry-After`: the seconds from RateLimiter (hit()['retryAfter'] or blocked()). */
    private function tooMany(Response $response, int $retryAfter): Response
    {
        return $response->withStatus(429)->withHeader('Retry-After', (string) max(1, $retryAfter));
    }

    /** @return array{nameKey: string, valueKey: string, name: ?string, value: ?string} */
    private function csrfFields(Request $request): array
    {
        return [
            'nameKey'  => $this->csrf->getTokenNameKey(),
            'valueKey' => $this->csrf->getTokenValueKey(),
            'name'     => $request->getAttribute($this->csrf->getTokenNameKey()),
            'value'    => $request->getAttribute($this->csrf->getTokenValueKey()),
        ];
    }
}
