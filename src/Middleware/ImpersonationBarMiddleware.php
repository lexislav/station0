<?php

declare(strict_types=1);

namespace Station0\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\StreamFactory;
use Station0\Service\Impersonation;
use Station0\Support\CsrfToken;
use Station0\Support\PageBar;

/**
 * Public pages seen as another user carry a bar that says so, with the way
 * back (Impersonation). The admin has its own in layout.twig.
 */
final class ImpersonationBarMiddleware implements MiddlewareInterface
{
    /** @param \Closure(): CsrfToken $csrf */
    public function __construct(
        private readonly Impersonation $impersonation,
        private readonly \Closure $csrf,
        private readonly string $adminPath,
        private readonly array $lang,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = rawurldecode($request->getUri()->getPath());
        if ($path === $this->adminPath || str_starts_with($path, $this->adminPath . '/')) {
            return $handler->handle($request);
        }
        // Before the page: a sign-out on it ends the identity.
        $name     = $this->impersonation->onSite();
        $response = $handler->handle($request);
        $type     = $response->getHeaderLine('Content-Type');
        if ($name === null || ($type !== '' && !str_starts_with(strtolower($type), 'text/html'))) {
            return $response;
        }
        $html = (string) $response->getBody();
        if (stripos($html, '<body') === false) {
            return $response;
        }
        $esc  = static fn (?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_HTML5);
        $csrf = ($this->csrf)();
        $form = '<form method="post" action="' . $esc($this->adminPath . '/impersonation/stop') . '" style="margin:0">'
            . '<input type="hidden" name="' . $esc($csrf['nameKey']) . '" value="' . $esc($csrf['name']) . '">'
            . '<input type="hidden" name="' . $esc($csrf['valueKey']) . '" value="' . $esc($csrf['value']) . '">'
            . '<button type="submit" style="font:inherit;font-weight:600;color:#fff;background:none;border:1px solid #fff;border-radius:4px;padding:.2rem .7rem;cursor:pointer">'
            . $esc($this->lang['as_stop'] ?? 'as_stop') . '</button></form>';
        $html = PageBar::inject($html, 'station0-as-bar', '#1e3a5f', '<span>' . $esc(sprintf($this->lang['as_site_bar'] ?? '%s', $name)) . '</span>' . $form);

        return $response->withBody((new StreamFactory())->createStream($html))
            ->withoutHeader('Content-Length')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
