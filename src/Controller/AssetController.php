<?php

declare(strict_types=1);

namespace Station0\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Station0\Plugin\Plugins;
use Station0\Service\MediaService;
use Station0\Service\ThumbService;
use Station0\Support\FileRangeStream;

/**
 * Serves page-local assets stored next to content files, and their thumbnails.
 * Routes: GET /media/{path:.+}, GET /thumb/{spec}/{sig}/{path:.+}
 */
final class AssetController
{
    public function __construct(
        private readonly MediaService $media,
        private readonly ?ThumbService $thumbs = null,
        /** Their notFound() resolvers may answer a missing /media file. */
        private readonly ?Plugins $plugins = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public function thumb(Request $request, Response $response, array $args): Response
    {
        $path  = (string) ($args['path'] ?? '');
        $thumb = $this->thumbs?->resolve((string) ($args['spec'] ?? ''), (string) ($args['sig'] ?? ''), $path);
        if ($thumb === null) {
            return $response->withStatus(404);
        }
        if ($thumb['fallback']) {
            // Could not be resized (e.g. too large to decode) — send the original,
            // without caching the redirect so a later attempt can succeed.
            $url = '/media/' . implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
            return $response
                ->withStatus(302)
                ->withHeader('Location', $url)
                ->withHeader('Cache-Control', 'no-store');
        }
        return $this->send($request, $response, $thumb['path'], $thumb['mime']);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $path = (string) ($args['path'] ?? '');
        $asset = $this->media->resolveAsset($path);
        if ($asset === null) {
            return $this->plugins?->resolveNotFound($request, $response, '/media/' . ltrim($path, '/'), 404, $this->logger)
                ?? $response->withStatus(404);
        }

        $response = $this->send($request, $response, $asset['path'], $asset['mime']);
        if ($response->getStatusCode() >= 300) {
            return $response;
        }

        // Uploaded SVGs are sanitized (SvgSanitizer), but files placed by other
        // means are not: a sandbox CSP keeps script from running when one is
        // opened directly, so a direct link can still show it inline.
        if ($asset['mime'] === 'image/svg+xml') {
            $response = $response->withHeader(
                'Content-Security-Policy',
                "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox",
            );
        }

        // Documents are downloaded; images (raster and SVG) are rendered inline.
        if ($asset['download']) {
            $filename = rawurlencode(basename($asset['path']));
            $response = $response->withHeader(
                'Content-Disposition',
                'attachment; filename="' . basename($asset['path']) . '"; filename*=UTF-8\'\'' . $filename,
            );
        }

        return $response;
    }

    /**
     * The file as the response body, streamed (never read into memory), with
     * `Accept-Ranges: bytes`: a single `Range` (`bytes=a-b`, `a-`, `-n`) ⇒
     * 206 + `Content-Range` (video / audio seeking, resumed downloads),
     * unsatisfiable ⇒ 416, several ranges or a stale `If-Range` ⇒ the whole
     * file (200).
     */
    private function send(Request $request, Response $response, string $path, string $mime): Response
    {
        $size = @filesize($path);
        if ($size === false || !is_readable($path)) {
            return $response->withStatus(500);
        }
        $mtime = (int) @filemtime($path);
        $etag  = '"' . dechex($size) . '-' . dechex($mtime) . '"';
        $lastModified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

        $response = $response
            ->withHeader('Content-Type', $mime)
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('ETag', $etag)
            ->withHeader('Last-Modified', $lastModified)
            ->withHeader('Cache-Control', 'public, max-age=31536000, immutable')
            ->withHeader('X-Content-Type-Options', 'nosniff');

        $range = null;
        $header = $request->getHeaderLine('Range');
        if ($header !== '' && $request->getMethod() === 'GET') {
            $ifRange = trim($request->getHeaderLine('If-Range'));
            if ($ifRange === '' || $ifRange === $etag || $ifRange === $lastModified) {
                $range = self::parseRange($header, $size);
            }
        }
        if ($range === false) {
            return $response
                ->withStatus(416)
                ->withHeader('Content-Range', 'bytes */' . $size)
                ->withHeader('Content-Length', '0');
        }

        [$start, $end] = $range ?? [0, $size - 1];
        $length = $size === 0 ? 0 : $end - $start + 1;
        try {
            $response = $response->withBody(new FileRangeStream($path, $start, $length));
        } catch (\RuntimeException) {
            return $response->withStatus(500);
        }
        $response = $response->withHeader('Content-Length', (string) $length);
        if ($range !== null) {
            $response = $response
                ->withStatus(206)
                ->withHeader('Content-Range', 'bytes ' . $start . '-' . $end . '/' . $size);
        }
        return $response;
    }

    /**
     * One byte range of a file of $size bytes: [start, end] (inclusive),
     * null = serve the whole file (no / malformed / multiple ranges), false =
     * unsatisfiable (416).
     *
     * @return array{0: int, 1: int}|false|null
     */
    public static function parseRange(string $header, int $size): array|false|null
    {
        if (!preg_match('/^\s*bytes\s*=\s*(\d*)\s*-\s*(\d*)\s*$/i', $header, $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($size <= 0) {
            return false;
        }
        if ($m[1] === '') {
            $suffix = (int) $m[2];
            if ($suffix === 0) {
                return false;
            }
            return [max(0, $size - $suffix), $size - 1];
        }
        $start = (int) $m[1];
        if ($start >= $size) {
            return false;
        }
        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        return $end < $start ? null : [$start, $end];
    }
}
