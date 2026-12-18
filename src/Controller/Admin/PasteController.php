<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use League\CommonMark\MarkdownConverter;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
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
 * Without either (text blocks, collection bodies) nothing is dropped.
 */
final class PasteController
{
    public function __construct(private readonly MarkdownConverter $converter) {}

    public function convert(Request $request, Response $response): Response
    {
        $html = (string) (((array) $request->getParsedBody())['html'] ?? '');
        if (strlen($html) > PasteMarkdown::MAX_BYTES) {
            return $this->json($response->withStatus(413), ['error' => 'Pasted content too large']);
        }
        $body   = (array) $request->getParsedBody();
        $format = MarkdownFormat::normalize($body['format'] ?? null);
        $images = $format === MarkdownFormat::FULL && ($body['images'] ?? '1') !== '0';
        $result = PasteMarkdown::convert($html);
        $result['skippedImages'] = 0;
        if (!$images && $result['markdown'] !== '') {
            $result['skippedImages'] = (int) preg_match_all('/(?<!\\\\)!\[/', $result['markdown']);
            $result['remoteImages']  = 0;
            $result['markdown']      = PasteMarkdown::convert($this->restricted($result['markdown'], $format))['markdown'];
            // PasteMarkdown counted the remote images of the second pass too: none are left.
        }
        $result['html'] = $result['markdown'] === '' ? '' : $this->converter->convert($result['markdown'])->getContent();
        return $this->json($response, $result);
    }

    private function restricted(string $markdown, string $format): string
    {
        $env      = $this->converter->getEnvironment();
        $document = (new MarkdownParser($env))->parse($markdown);
        MarkdownFormat::restrict($document, $format, false);
        return (string) (new HtmlRenderer($env))->renderDocument($document);
    }

    private function json(Response $response, array $data): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
