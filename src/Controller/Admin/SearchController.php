<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Station0\Service\ContentSearch;

/**
 * `GET {adminPath}/search?q=` — JSON for the ⌘K / Ctrl+K quick search in the
 * admin layout: pages and collection items in every language and state,
 * collections the user's group roles deny left out.
 */
final class SearchController
{
    public const LIMIT = 20;

    /** @param \Closure(string): bool $canCollection NavGroups::canAccessCollection() */
    public function __construct(
        private readonly ContentSearch $search,
        private readonly \Closure $canCollection,
    ) {}

    public function search(Request $request, Response $response): Response
    {
        $query = mb_substr(trim((string) ($request->getQueryParams()['q'] ?? '')), 0, 200);
        $index = $this->search->index();
        $body  = [
            'query'     => $query,
            'available' => $index->available(),
            'results'   => $query === '' ? [] : $this->search->admin($query, $this->canCollection, self::LIMIT),
        ];
        $response->getBody()->write((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
