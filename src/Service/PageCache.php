<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Station0\Support\Session;

/**
 * HTTP cache headers of a rendered public page (PageController), decided
 * after the render — so a page whose template printed a CSRF token (and
 * thereby started the session) is known to be personal:
 *
 * - session in use, or a signed-in visitor (pass, member, staff) ⇒
 *   `Cache-Control: private, no-store`;
 * - else `Cache-Control: public, max-age=0, must-revalidate`, `Vary: Cookie`
 *   and `Last-Modified`; a request whose `If-Modified-Since` is not older
 *   gets an empty `304`.
 *
 * Last-Modified = the newest of: the page's own files, every page and
 * collection item the render read (listings, nav, `page()`), the templates
 * and site strings, and the last FileCache flush (admin saves, tasks,
 * `cache:clear`, a scheduled PublishAt / ExpireAt that passed).
 *
 * `httpCache: false` in site/config.php turns the public variant off:
 * anonymous pages then get `Cache-Control: no-cache` and no validator.
 */
final class PageCache
{
    /**
     * @param \Closure(): bool $signedIn
     * @param list<string>     $watch  directories whose files count (templates, lang)
     */
    public function __construct(
        private readonly Session $session,
        private readonly \Closure $signedIn,
        private readonly FileCache $cache,
        private readonly ContentRepository $pages,
        private readonly ?CollectionRepository $collections,
        private readonly array $watch = [],
        private readonly bool $enabled = true,
    ) {}

    public function respond(Request $request, Response $response, int $sourceMtime): Response
    {
        if ($this->session->started() || ($this->signedIn)()) {
            return $response->withHeader('Cache-Control', 'private, no-store');
        }
        if (!$this->enabled) {
            return $response->withHeader('Cache-Control', 'no-cache');
        }

        $modified = $this->lastModified($sourceMtime);
        $response = $response
            ->withHeader('Cache-Control', 'public, max-age=0, must-revalidate')
            ->withAddedHeader('Vary', 'Cookie')
            ->withHeader('Last-Modified', gmdate('D, d M Y H:i:s', $modified) . ' GMT');

        $since = $request->getHeaderLine('If-Modified-Since');
        if ($since !== '' && in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $time = strtotime($since);
            if ($time !== false && $time >= $modified) {
                return $response->withStatus(304)->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream(''));
            }
        }
        return $response;
    }

    public function lastModified(int $sourceMtime): int
    {
        $newest = max(
            $sourceMtime,
            $this->cache->flushedAt(),
            $this->pages->newestRead(),
            $this->collections?->newestRead() ?? 0,
        );
        foreach ($this->watch as $dir) {
            $newest = max($newest, self::newestIn($dir));
        }
        return $newest > 0 ? $newest : time();
    }

    /** Newest mtime of a directory tree (files and folders). */
    private static function newestIn(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $newest = (int) filemtime($dir);
        $items  = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($items as $item) {
            $newest = max($newest, (int) $item->getMTime());
        }
        return $newest;
    }
}
