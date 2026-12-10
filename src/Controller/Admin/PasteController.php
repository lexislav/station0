<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use League\CommonMark\MarkdownConverter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Station0\Support\PasteMarkdown;

/**
 * `POST {adminPath}/paste` — clipboard HTML → clean Markdown for the admin
 * editors (`admin/assets/paste.js`). Answers `markdown`, `html` (the same
 * Markdown rendered like page content, for ToastUI's WYSIWYG mode),
 * `remoteImages` and `droppedImages`. Stores nothing.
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
        $result         = PasteMarkdown::convert($html);
        $result['html'] = $result['markdown'] === '' ? '' : $this->converter->convert($result['markdown'])->getContent();
        return $this->json($response, $result);
    }

    private function json(Response $response, array $data): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
