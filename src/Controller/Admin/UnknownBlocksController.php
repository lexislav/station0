<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Csrf\Guard;
use Slim\Views\Twig;
use Station0\Service\UnknownBlocks;

/**
 * `GET {adminPath}/settings/unknown-blocks` (admins): stored blocks whose
 * type the site no longer has, by type, with the pages and items that hold
 * them. `POST …/remove` deletes one type (`type`) from the ticked entries
 * (`entries[]`, `versions[<entry>]` = the state shown) — the only way
 * besides × in the page form their data goes away.
 */
final class UnknownBlocksController
{
    use Responds;

    public function __construct(
        private readonly UnknownBlocks $unknown,
        private readonly Twig $twig,
        private readonly Guard $csrf,
        private readonly string $adminPath,
    ) {}

    public function index(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        return $this->twig->render($response, '@admin/unknown-blocks.twig', [
            'activeNav' => 'settings',
            'types'     => $this->unknown->find(),
            'removed'   => isset($q['removed']) ? max(0, (int) $q['removed']) : null,
            'skipped'   => max(0, (int) ($q['skipped'] ?? 0)),
            'csrf'      => $this->csrfFields($request),
        ])->withHeader('Cache-Control', 'private, no-store');
    }

    public function remove(Request $request, Response $response): Response
    {
        $data     = (array) $request->getParsedBody();
        $type     = is_string($data['type'] ?? null) ? $data['type'] : '';
        $posted   = is_array($data['versions'] ?? null) ? $data['versions'] : [];
        $versions = [];
        foreach (is_array($data['entries'] ?? null) ? $data['entries'] : [] as $key) {
            if (is_string($key)) {
                $versions[$key] = is_string($posted[$key] ?? null) ? $posted[$key] : '';
            }
        }
        $result = $this->unknown->remove($type, $versions);
        return $response->withStatus(303)->withHeader(
            'Location',
            $this->adminPath . '/settings/unknown-blocks?' . http_build_query($result),
        );
    }
}
