<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Station0\Service\MediaMeta;
use Station0\Service\MediaService;

/**
 * Per-file image defaults (`_media.yaml`, Service\MediaMeta) for the admin
 * image field: `GET {adminPath}/media-meta?url=/media/…[&lang=en]` answers
 * the stored values (every language + `defaults` of `lang`), `POST` with
 * `url`, `lang` and `values[alt|title|caption|copyright]` stores one
 * language. Access = the owner's (page group / own roles, collection roles),
 * as for uploads; the CSRF guard runs on the POST.
 */
final class MediaMetaController
{
    public function __construct(
        private readonly MediaMeta $meta,
        /** @var (\Closure(string, bool): bool)|null page path, write? ⇒ NavGroups::canAccessPage() (+ ContentRights for a write) */
        private readonly ?\Closure $canPage = null,
        /** @var (\Closure(string, string, bool): bool)|null name, slug, write? ⇒ NavGroups::canAccessCollection() (+ ContentRights) */
        private readonly ?\Closure $canCollection = null,
    ) {}

    public function show(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        return $this->answer($response, (string) ($q['url'] ?? ''), (string) ($q['lang'] ?? ''));
    }

    public function save(Request $request, Response $response): Response
    {
        $body   = (array) $request->getParsedBody();
        $url    = (string) ($body['url'] ?? '');
        $lang   = (string) ($body['lang'] ?? '');
        $values = is_array($body['values'] ?? null) ? $body['values'] : [];
        $values = array_intersect_key($values, array_flip(MediaMeta::KEYS));

        $at = $this->guard($url);
        if ($at instanceof Response) {
            return $at;
        }
        if (!$this->allowed($url, true)) {
            return $this->json($response->withStatus(403), ['error' => 'You may not change this file.']);
        }
        try {
            $this->meta->save($at['dir'], $at['file'], $values, $lang);
        } catch (\Throwable $e) {
            return $this->json($response->withStatus(422), ['error' => $e->getMessage()]);
        }
        return $this->answer($response, $url, $lang, true);
    }

    private function answer(Response $response, string $url, string $lang, bool $saved = false): Response
    {
        $at = $this->guard($url);
        if ($at instanceof Response) {
            return $at;
        }
        if (!$this->allowed($url)) {
            return $this->json($response->withStatus(403), ['error' => 'You may not open this file.']);
        }
        $codes = $this->meta->codes();
        $lang  = in_array($lang, $codes, true) ? $lang : $codes[0];
        return $this->json($response, [
            'file'      => $at['file'],
            'languages' => $codes,
            'shared'    => MediaMeta::SHARED,
            'values'    => $this->meta->allLanguages($at['dir'], $at['file']),
            'defaults'  => $this->meta->forFile($at['dir'], $at['file'], $lang),
            'lang'      => $lang,
            'saved'     => $saved,
        ]);
    }

    /** @return array{dir: string, file: string}|Response */
    private function guard(string $url): array|Response
    {
        $at = $this->meta->locate($url);
        if ($at === null) {
            return $this->json(new \Slim\Psr7\Response(404), ['error' => 'File not found.']);
        }
        return $at;
    }

    /** The owner of the file (page or collection item) must be open to this user — changeable for a $write. */
    private function allowed(string $url, bool $write = false): bool
    {
        $path  = (string) parse_url($url, PHP_URL_PATH);
        $parts = explode('/', trim(rawurldecode(substr($path, strlen('/media/'))), '/'));
        array_pop($parts);
        if (($parts[0] ?? '') === MediaService::COLLECTIONS_TOKEN) {
            return $this->canCollection === null || ($this->canCollection)((string) ($parts[1] ?? ''), (string) ($parts[2] ?? ''), $write);
        }
        $page = $parts === [MediaService::ROOT_TOKEN] ? '/' : '/' . implode('/', $parts);
        return $this->canPage === null || ($this->canPage)($page, $write);
    }

    private function json(Response $response, array $data): Response
    {
        $response->getBody()->write((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
