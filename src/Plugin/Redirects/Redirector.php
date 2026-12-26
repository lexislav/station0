<?php

declare(strict_types=1);

namespace Station0\Plugin\Redirects;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;
use Station0\Middleware\LanguageMiddleware;
use Station0\Plugin\Plugins;
use Station0\Support\SqliteOnHold;

/**
 * Answers requests from the rules: the 404/410 fallback (notFound resolver)
 * and `force` rules (ForceMiddleware). Builds the redirect / 410 response.
 */
final class Redirector
{
    /**
     * @param \Closure(): Log  $log   built lazily — only a 404 or a counted rule opens the DB
     * @param \Closure(): Twig $twig  for 410 pages
     * @param \Closure(callable): void $defer  runs a job after the response (Support\AfterResponse::defer())
     * @param bool $countAll  count hits of rules without their own `count`
     */
    public function __construct(
        private readonly Store $store,
        private readonly \Closure $log,
        private readonly \Closure $twig,
        private readonly \Closure $defer,
        private readonly int $maxAge = 3600,
        private readonly bool $log404 = true,
        private readonly ?LoggerInterface $logger = null,
        private readonly bool $countAll = false,
    ) {}

    /** notFound() resolver: a rule for the missing path, else log the miss. */
    public function notFound(Request $request, Response $response, string $path, int $status): ?Response
    {
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return null;
        }
        $query   = $request->getUri()->getQuery();
        $matcher = $this->store->matcher();
        $lang    = (string) $request->getAttribute(LanguageMiddleware::ATTR_LANG, '');
        $public  = $request->getAttribute(LanguageMiddleware::ATTR_PUBLIC_PATH);
        $hit     = $matcher->match($path, $query, false, $lang, is_string($public) ? $public : null);
        if ($matcher->failure() !== null) {
            $this->logger?->warning('Redirects: pattern rules failed on ' . $path . ' (' . $matcher->failure() . '); tried one by one.');
        }

        // Assets travel with their page: /media/old/x.jpg follows the page's subtree rule.
        if ($hit === null && str_starts_with($path, '/media/')) {
            $inner = $matcher->match(substr($path, 6), $query);
            if ($inner !== null && $inner['rule']['auto'] !== null && str_starts_with((string) $inner['location'], '/')) {
                $hit = ['location' => '/media' . $inner['location']] + $inner;
            }
        }
        if ($hit !== null && !$this->reserved($path)) {
            return $this->respond($response, $hit, $path, $request);
        }

        if ($status === 404 && $this->log404) {
            // As visited: `/en/x` and `/x` are separate misses.
            $prefix = (string) $request->getAttribute(LanguageMiddleware::ATTR_PREFIX, '');
            $logged = $prefix !== '' ? $prefix . (is_string($public) ? $public : $path) : $path;
            $logged = rtrim($logged, '/') ?: '/';
            $referrer = $request->getHeaderLine('Referer');
            $host     = $request->getUri()->getHost();
            $kind     = MissKind::of($request, $logged);   // only this is passed on, no header it is judged by
            $this->count('404 log', static fn (Log $log) => $log->record404($logged, $referrer, $host, $kind));
        }
        return null;
    }

    /**
     * Count something after the response: a visitor never waits for the
     * log's lock, and a count that can't be written is dropped (one warning).
     *
     * @param \Closure(Log): mixed $write
     */
    private function count(string $what, \Closure $write): void
    {
        ($this->defer)(function () use ($what, $write): void {
            try {
                $write(($this->log)());
            } catch (SqliteOnHold) {
                // The log is being repaired; that has a log line of its own.
            } catch (\Throwable $e) {
                $this->logger?->warning('Redirects: ' . $what . ' failed: ' . $e->getMessage());
            }
        });
    }

    /** A `force` rule for this request (GET / HEAD only), else null. */
    public function force(Request $request, Response $response): ?Response
    {
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return null;
        }
        $path = rawurldecode($request->getUri()->getPath());
        $hit  = $this->store->forceMatcher()->match($path, $request->getUri()->getQuery(), true);
        return $hit !== null && !$this->reserved($path) ? $this->respond($response, $hit, $path, $request) : null;
    }

    /**
     * Never redirected, whatever a rule says: the admin, /thumb, the sign-in
     * and the other reserved paths. A pattern like `/{path*}` with `force`
     * would otherwise send the admin away and lock everyone out of undoing it.
     * (Asked only on a hit, so rule-free requests pay nothing.)
     */
    private function reserved(string $path): bool
    {
        foreach ($this->store->reserved() as $entry) {
            if (!str_starts_with($entry, '*.') && Plugins::isReserved($path, $entry)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array{rule: array, status: int, location: ?string} $hit
     * @param ?Request $request  with a request, local targets stay in the visitor's
     *                           language: a `lang` rule's target is a public path there
     *                           (prefix added), a neutral rule's a folder path
     *                           (LanguageMiddleware::localize())
     */
    public function respond(Response $response, array $hit, string $path, ?Request $request = null): Response
    {
        if ($hit['rule']['count'] ?? $this->countAll) {
            $rule = (string) $hit['rule']['id'];
            $this->count('hit counter', static fn (Log $log) => $log->hit($rule));
        }
        if ($hit['status'] === 410 || $hit['location'] === null) {
            $twig     = ($this->twig)();
            $template = $twig->getLoader()->exists('410.twig') ? '410.twig' : '404.twig';
            return $twig->render($response->withStatus(410), $template, ['urlPath' => $path, 'status' => 410]);
        }
        $location = (string) $hit['location'];
        if ($request !== null && ($hit['rule']['lang'] ?? null) !== null) {
            $prefix = (string) $request->getAttribute(LanguageMiddleware::ATTR_PREFIX, '');
            if ($prefix !== '' && str_starts_with($location, '/') && !str_starts_with($location, '//')) {
                $location = $location === '/' || str_starts_with($location, '/?') || str_starts_with($location, '/#')
                    ? $prefix . substr($location, 1)
                    : $prefix . $location;
            }
        } elseif ($request !== null) {
            $location = LanguageMiddleware::localize($request, $location);
        }
        $permanent = in_array($hit['status'], [301, 308], true);
        return $response
            ->withStatus($hit['status'])
            ->withHeader('Location', $location)
            ->withHeader('Cache-Control', $permanent ? 'public, max-age=' . max(0, $this->maxAge) : 'no-store');
    }
}
