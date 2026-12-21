<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use League\CommonMark\MarkdownConverter;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\UploadedFile;
use Station0\Service\ContentRepository;
use Station0\Service\MediaService;
use Station0\Service\NavGroups;
use Station0\Service\RemoteImageFetcher;
use Station0\Service\ThumbService;
use Station0\Service\UploadRules;
use Station0\Support\MarkdownFormat;
use Station0\Support\PasteMarkdown;

/**
 * `POST {adminPath}/paste` — clipboard HTML → clean Markdown for the admin
 * editors (`admin/assets/paste.js`). Answers `markdown`, `html` (the same
 * Markdown rendered like page content, for ToastUI's WYSIWYG mode),
 * `remoteImages` and `droppedImages`. Stores nothing.
 *
 * `format` (a `markdown` field's `format:`, MarkdownFormat) and `images`
 * (`0` = the field takes no images): the Markdown is rendered with that
 * format and converted back, so a pasted heading arrives as a paragraph in
 * `basic` / `inline` and images are left out (counted as `skippedImages`).
 * `tools` (a field's `tools:` or `textBlock: {tools}`, 0.48) narrows the
 * format to those buttons the same way (MarkdownFormat::restrict()).
 * Without any of them (text blocks, collection bodies) nothing is dropped.
 *
 * `segments=1` ("paste as blocks", PasteMarkdown::segments()) adds
 * `segments`: text runs (restricted like `markdown` when `images=0` /
 * `format`) and image runs, which keep their images either way — they go
 * into a block's image fields, not into the text.
 *
 * `POST {adminPath}/paste/import` — the remote images of a paste stored
 * next to the page / collection item (RemoteImageFetcher: http(s) only,
 * public addresses, redirects checked, size cap of the field or the site's
 * image cap, image types only), answered `{images: [{url, filename, src,
 * thumb} | {url, error}]}`. Off with config `admin.pasteImport: false` (404).
 */
final class PasteController
{
    /** Most URLs one import request takes. */
    public const MAX_IMPORT = 30;

    public function __construct(
        private readonly MarkdownConverter $converter,
        private readonly ?MediaService $media = null,
        /** @var (\Closure(int): RemoteImageFetcher)|null max bytes ⇒ fetcher; null = import off */
        private readonly ?\Closure $fetcher = null,
        private readonly ?UploadRules $rules = null,
        private readonly ?ContentRepository $content = null,
        private readonly ?ThumbService $thumbs = null,
        /** @var (\Closure(string): bool)|null may change the page: NavGroups::canAccessPage() + ContentRights */
        private readonly ?\Closure $canPage = null,
        /** @var (\Closure(string, string): bool)|null may change the item (name, slug): NavGroups + ContentRights */
        private readonly ?\Closure $canCollection = null,
    ) {}

    public function convert(Request $request, Response $response): Response
    {
        $html = (string) (((array) $request->getParsedBody())['html'] ?? '');
        if (strlen($html) > PasteMarkdown::MAX_BYTES) {
            return $this->json($response->withStatus(413), ['error' => 'Pasted content too large']);
        }
        $body   = (array) $request->getParsedBody();
        $format = MarkdownFormat::normalize($body['format'] ?? null);
        $tools  = MarkdownFormat::normalizeTools($body['tools'] ?? null);
        $images = in_array('image', MarkdownFormat::allowed($format, $tools, ($body['images'] ?? '1') !== '0'), true);
        // Anything less than a text block: the result is restricted (format, tools).
        $restrict = !$images || $tools !== null;
        $withSegments = ($body['segments'] ?? '') === '1';
        $result = PasteMarkdown::convert($html, $withSegments);
        $result['skippedImages'] = 0;
        if ($restrict && $result['markdown'] !== '') {
            if (!$images) {
                $result['skippedImages'] = (int) preg_match_all('/(?<!\\\\)!\[/', $result['markdown']);
                $result['remoteImages']  = 0;
            }
            $result['markdown']      = $this->restrict($result['markdown'], $format, $images, $tools);
            // PasteMarkdown counted the remote images of the second pass too: none are left.
        }
        if ($withSegments && $restrict) {
            foreach ($result['segments'] as $i => $segment) {
                if ($segment['kind'] === 'text') {
                    $md = $this->restrict($segment['markdown'], $format, $images, $tools);
                    if ($md === '') {
                        unset($result['segments'][$i]);
                    } else {
                        $result['segments'][$i]['markdown'] = $md;
                    }
                }
            }
            $result['segments'] = array_values($result['segments']);
        }
        $result['html'] = $result['markdown'] === '' ? '' : $this->converter->convert($result['markdown'])->getContent();
        return $this->json($response, $result);
    }

    public function import(Request $request, Response $response): Response
    {
        if ($this->fetcher === null || $this->media === null) {
            return $this->json($response->withStatus(404), ['error' => 'Importing pasted images is turned off.']);
        }
        $body = (array) $request->getParsedBody();
        $urls = array_values(array_unique(array_filter(array_map(
            static fn ($u): string => is_string($u) ? trim($u) : '',
            (array) ($body['urls'] ?? []),
        ), static fn (string $u): bool => $u !== '')));
        if ($urls === [] || count($urls) > self::MAX_IMPORT) {
            return $this->json($response->withStatus(422), ['error' => 'Send 1–' . self::MAX_IMPORT . ' image URLs.']);
        }

        $field    = trim((string) ($body['field'] ?? ''));
        $pagePath = trim((string) ($body['pagePath'] ?? ''));
        $coll     = trim((string) ($body['collectionName'] ?? ''));
        $slug     = trim((string) ($body['itemSlug'] ?? ''));
        $rule     = null;
        if ($pagePath !== '') {
            $path = NavGroups::pagePath($pagePath);
            if ($path === null) {
                return $this->json($response->withStatus(404), ['error' => 'Page not found.']);
            }
            if ($this->canPage !== null && !($this->canPage)($path)) {
                return $this->json($response->withStatus(403), ['error' => 'You may not change this page.']);
            }
            $page = $this->content?->in('')->find($path);
            if ($page === null && $this->content !== null) {
                return $this->json($response->withStatus(404), ['error' => 'Page not found.']);
            }
            if ($field !== '' && $page !== null) {
                $rule = $this->rules?->forPage($page, $field);
            }
            $store = fn (UploadedFile $f): array => $this->media->storeForPage($path, $f, $rule);
        } elseif ($coll !== '' && $slug !== '') {
            if ($this->canCollection !== null && !($this->canCollection)($coll, $slug)) {
                return $this->json($response->withStatus(403), ['error' => 'Forbidden']);
            }
            $rule  = $field !== '' ? $this->rules?->forCollection($coll, $field) : null;
            $store = fn (UploadedFile $f): array => $this->media->storeForCollection($coll, $slug, $f, $rule);
        } else {
            return $this->json($response->withStatus(422), ['error' => 'Save the page first — images are stored alongside it.']);
        }
        $rule ??= ['kind' => 'image', 'max' => null, 'accept' => null];
        if ($rule['kind'] !== 'image') {
            return $this->json($response->withStatus(422), ['error' => 'This field takes no images.']);
        }
        $fetcher = ($this->fetcher)($rule['max'] ?? $this->rules?->maxImage ?? MediaService::MAX_BYTES);

        $out = [];
        foreach ($urls as $url) {
            $tmp = null;
            try {
                $image = $fetcher->fetch($url);
                $tmp   = (string) tempnam(sys_get_temp_dir(), 's0img');
                file_put_contents($tmp, $image['bytes']);
                $stored = $store(new UploadedFile($tmp, $image['name'], $image['mime'], strlen($image['bytes'])));
                $out[]  = ['url' => $url, 'filename' => $stored['filename'], 'src' => $stored['url'],
                    'thumb' => $this->thumbs?->url($stored['url'], ThumbService::ADMIN_PREVIEW, ThumbService::ADMIN_PREVIEW, 'cover') ?? $stored['url']];
            } catch (\RuntimeException $e) {
                // RemoteImageException, or MediaService refusing the file (type / size of the field).
                $out[] = ['url' => $url, 'error' => $e->getMessage()];
            } finally {
                if ($tmp !== null && is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
        return $this->json($response, ['images' => $out]);
    }

    /** @param list<string>|null $tools */
    private function restrict(string $markdown, string $format, bool $images = false, ?array $tools = null): string
    {
        return PasteMarkdown::convert($this->restricted($markdown, $format, $images, $tools))['markdown'];
    }

    /** @param list<string>|null $tools */
    private function restricted(string $markdown, string $format, bool $images = false, ?array $tools = null): string
    {
        $env      = $this->converter->getEnvironment();
        $document = (new MarkdownParser($env))->parse($markdown);
        MarkdownFormat::restrict($document, $format, $images, $tools);
        return (string) (new HtmlRenderer($env))->renderDocument($document);
    }

    private function json(Response $response, array $data): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
