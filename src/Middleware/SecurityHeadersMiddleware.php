<?php

declare(strict_types=1);

namespace Station0\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Station0\Support\CspNonce;

/**
 * Anti-framing, referrer and script-source headers on every admin response.
 *
 * `script-src 'self' 'nonce-…'`: the admin's libraries are vendored
 * (admin/assets/vendor/), so no admin page may load a script from another
 * host, and an inline `<script>` runs only with this request's nonce
 * (`CspNonce`, Twig `csp_nonce()`). Inline `on…=` handlers and
 * `javascript:` URLs never run — an injected one stays inert.
 *
 * Added outermost (after the error middleware), so error pages, CSRF
 * failures and unrouted /admin/* 404s carry the headers too. Headers a
 * controller already set are left alone.
 */
final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    /** The policy; `%s` = the request's nonce. */
    public const CSP = "frame-ancestors 'none'; script-src 'self' 'nonce-%s'; object-src 'none'; base-uri 'self'";

    public const HEADERS = [
        'X-Frame-Options'         => 'DENY',
        'Referrer-Policy'         => 'same-origin',
        'X-Content-Type-Options'  => 'nosniff',
    ];

    private readonly CspNonce $nonce;

    public function __construct(private readonly string $adminPath, ?CspNonce $nonce = null)
    {
        $this->nonce = $nonce ?? new CspNonce();
    }

    /** Every header for an admin response, with the current nonce. */
    public function headers(): array
    {
        return self::HEADERS + ['Content-Security-Policy' => sprintf(self::CSP, $this->nonce->value())];
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Slim routes on the decoded path (`/%61dmin/…` opens `/admin/…`),
        // so the headers follow the same spelling.
        $admin = $this->isAdmin(rawurldecode($request->getUri()->getPath()));
        if ($admin) {
            // A new value per request, also when one container serves several.
            $this->nonce->reset();
        }
        $response = $handler->handle($request);
        if (!$admin) {
            return $response;
        }
        foreach ($this->headers() as $name => $value) {
            if (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $value);
            }
        }
        return $response;
    }

    private function isAdmin(string $path): bool
    {
        $admin = rtrim($this->adminPath, '/');
        return $admin !== '' && ($path === $admin || str_starts_with($path, $admin . '/'));
    }
}
