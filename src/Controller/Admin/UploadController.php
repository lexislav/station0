<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Station0\Service\ContentRepository;
use Station0\Service\MediaService;
use Station0\Service\NavGroups;
use Station0\Service\ThumbService;
use Station0\Service\UploadChunkException;
use Station0\Service\UploadChunks;
use Station0\Service\UploadRules;
use Station0\Support\ByteSize;
use Station0\Support\LocalFormat;

/**
 * Admin uploads: `POST {adminPath}/upload` (page: `pagePath`) and
 * `/upload-collection` (`collectionName`, `itemSlug`).
 *
 * Optional `field` names the schema field the file is for (UploadRules:
 * `page.hero`, `block.gallery.images.src`, `item.image`) — its `max_size` /
 * `accept` apply; without one (or one that does not resolve) the site-wide
 * defaults do.
 *
 * Whole file: part `file` (or `image`). Chunked (admin/assets/upload.js, for
 * files above `media.chunkSize`): part `chunk` + `upload` (id, empty on the
 * first), `offset`, `total`, `name` — answered `{upload, received}` until the
 * last one, which answers like a whole file. `cancel=1` + `upload` drops a
 * started upload. Access (page group / own roles, collection roles) is
 * checked on every request, the CSRF guard runs on every POST.
 */
final class UploadController
{
    use Responds;

    public function __construct(
        private readonly MediaService $media,
        private readonly ?ThumbService $thumbs = null,
        /** @var (\Closure(string): bool)|null may change the page: NavGroups::canAccessPage() + ContentRights */
        private readonly ?\Closure $canPage = null,
        private readonly ?UploadRules $rules = null,
        private readonly ?UploadChunks $chunks = null,
        private readonly ?ContentRepository $content = null,
        /** @var (\Closure(): string)|null id of the signed-in admin user (chunk owner) */
        private readonly ?\Closure $owner = null,
        /** @var (\Closure(string, string): bool)|null may change the item (name, slug): NavGroups::canAccessCollection() + ContentRights */
        private readonly ?\Closure $canCollection = null,
        /** `sizeLabel` of the answer, in the admin's language. */
        private readonly LocalFormat $format = new LocalFormat(),
    ) {}

    public function store(Request $request, Response $response): Response
    {
        $body     = (array) $request->getParsedBody();
        $pagePath = trim((string) ($body['pagePath'] ?? ''));
        if ($pagePath === '') {
            return $this->json($response->withStatus(422), [
                'error' => 'Save the page first — assets are stored alongside the page.',
            ]);
        }

        // One spelling for the access check and the store (`~` = homepage,
        // `/a//b` = `/a/b`), else a check could pass for another page.
        $pagePath = NavGroups::pagePath($pagePath);
        if ($pagePath === null) {
            return $this->json($response->withStatus(404), ['error' => 'Page not found.']);
        }

        // Files belong to the page: the same group / own roles apply.
        if ($this->canPage !== null && !($this->canPage)($pagePath)) {
            return $this->json($response->withStatus(403), ['error' => 'You may not change this page.']);
        }

        $field = trim((string) ($body['field'] ?? ''));
        $rule  = null;
        if ($field !== '' && $this->rules !== null && $this->content !== null) {
            $page = $this->content->in('')->find($pagePath);
            $rule = $page !== null ? $this->rules->forPage($page, $field) : null;
        }

        return $this->handle(
            $request,
            $response,
            'page:' . $pagePath . '|' . $field,
            $rule,
            fn (UploadedFileInterface $file): array => $this->media->storeForPage($pagePath, $file, $rule),
        );
    }

    public function storeCollection(Request $request, Response $response): Response
    {
        $body           = (array) $request->getParsedBody();
        $collectionName = trim((string) ($body['collectionName'] ?? ''));
        $itemSlug       = trim((string) ($body['itemSlug'] ?? ''));
        if ($collectionName === '' || $itemSlug === '') {
            return $this->json($response->withStatus(422), ['error' => 'collectionName and itemSlug are required']);
        }
        if ($this->canCollection !== null && !($this->canCollection)($collectionName, $itemSlug)) {
            return $this->json($response->withStatus(403), ['error' => 'Forbidden']);
        }

        $field = trim((string) ($body['field'] ?? ''));
        $rule  = $field !== '' ? $this->rules?->forCollection($collectionName, $field) : null;

        return $this->handle(
            $request,
            $response,
            'item:' . $collectionName . '/' . $itemSlug . '|' . $field,
            $rule,
            fn (UploadedFileInterface $file): array => $this->media->storeForCollection($collectionName, $itemSlug, $file, $rule),
        );
    }

    /**
     * @param array{kind: string, max: ?int, accept: ?list<string>}|null $rule
     * @param \Closure(UploadedFileInterface): array{filename: string, url: string} $store
     */
    private function handle(Request $request, Response $response, string $target, ?array $rule, \Closure $store): Response
    {
        $body  = (array) $request->getParsedBody();
        $files = $request->getUploadedFiles();
        $owner = $this->owner !== null ? ($this->owner)() : '';

        if (!empty($body['cancel'])) {
            $this->chunks?->discard((string) ($body['upload'] ?? ''), $owner);
            return $this->json($response, ['cancelled' => true]);
        }

        $uploadId = null;
        if (($files['chunk'] ?? null) instanceof UploadedFileInterface) {
            if ($this->chunks === null) {
                return $this->json($response->withStatus(400), ['error' => 'Chunked uploads are not available.']);
            }
            $ceiling = $this->rules?->ceilingFor($rule) ?? MediaService::MAX_BYTES_DOCUMENT;
            try {
                $got = $this->chunks->receive(
                    $owner,
                    $target,
                    (string) ($body['upload'] ?? ''),
                    (int) ($body['offset'] ?? -1),
                    (int) ($body['total'] ?? 0),
                    (string) ($body['name'] ?? ''),
                    $files['chunk'],
                    $ceiling,
                );
            } catch (UploadChunkException $e) {
                $data = ['error' => $e->getMessage()];
                if ($e->status === 413) {
                    $data['error'] = 'File too large (max ' . ByteSize::format($ceiling) . ($rule['max'] ?? null ? ' for this field' : '') . ')';
                    $data['max']   = $ceiling;
                }
                if ($e->received !== null) {
                    $data['upload']   = $e->uploadId;
                    $data['received'] = $e->received;
                }
                return $this->json($response->withStatus($e->status), $data);
            }
            if (!$got['done']) {
                return $this->json($response, ['upload' => $got['upload'], 'received' => $got['received']]);
            }
            $file     = $got['file'];
            $uploadId = $got['upload'];
        } else {
            $file = $files['file'] ?? $files['image'] ?? null;
            if (!$file instanceof UploadedFileInterface) {
                return $this->json($response->withStatus(400), [
                    'error' => 'No file field in request (got: ' . implode(', ', array_keys($files)) . ')',
                ]);
            }
        }

        try {
            $result = $store($file);
        } catch (\RuntimeException $e) {
            $msg    = $e->getMessage();
            $status = match (true) {
                str_contains($msg, 'too large') || str_contains($msg, 'exceeds') => 413,
                str_starts_with($msg, 'Unsupported')                              => 415,
                str_contains($msg, 'No file')                                     => 400,
                default                                                            => 422,
            };
            return $this->json($response->withStatus($status), ['error' => $msg]);
        } finally {
            // The assembled file was moved into place, or refused: either way
            // the chunk directory is done.
            if ($uploadId !== null) {
                $this->chunks?->discard($uploadId);
            }
        }

        // `thumb`: small preview for the editor (same as `url` when not resizable).
        $result['thumb'] = $this->thumbs?->url($result['url'], ThumbService::ADMIN_PREVIEW, ThumbService::ADMIN_PREVIEW, 'cover')
            ?? $result['url'];
        // Image field (0.46): uncropped preview + size / pixel dimensions.
        $info = $this->media->imageInfo($result['url']);
        if ($info !== null) {
            $result['preview'] = $this->thumbs?->url($result['url'], ThumbService::ADMIN_FIELD_PREVIEW, ThumbService::ADMIN_FIELD_PREVIEW)
                ?? $result['url'];
            $result += ['sizeLabel' => $this->format->size($info['size'])] + $info;
        }
        return $this->json($response, $result);
    }

    /** These answers escape non-ASCII text. */
    private function jsonFlags(): int
    {
        return JSON_UNESCAPED_SLASHES;
    }
}
