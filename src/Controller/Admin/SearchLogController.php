<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Station0\Service\SearchLog;

/**
 * `GET {adminPath}/search-log` — what visitors searched for on the site
 * (`search.log` on): top queries and queries without results over a period.
 * `POST {adminPath}/search-log/clear` (admins) empties the log.
 */
final class SearchLogController
{
    public const PER_PAGE = 100;

    public function __construct(
        private readonly SearchLog $log,
        private readonly Twig $twig,
        private readonly string $adminPath = '/admin',
    ) {}

    public function index(Request $request, Response $response): Response
    {
        $q    = $request->getQueryParams();
        $days = (int) ($q['days'] ?? 30);
        $days = in_array($days, SearchLog::PERIODS, true) ? $days : 30;
        $none = ($q['show'] ?? '') === 'none';
        $page = max(1, (int) ($q['p'] ?? 1));

        $report = $this->log->report($days, $none, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        return $this->twig->render($response, '@admin/search-log.twig', [
            'activeNav' => 'search-log',
            'days'      => $days,
            'periods'   => SearchLog::PERIODS,
            'onlyNone'  => $none,
            'page'      => $page,
            'pages'     => max(1, (int) ceil($report['total'] / self::PER_PAGE)),
            'report'    => $report,
            'cleared'   => isset($q['cleared']),
            'onHold'    => isset($q['onhold']),
        ])->withHeader('Cache-Control', 'private, no-store');
    }

    public function clear(Request $request, Response $response): Response
    {
        try {
            $this->log->clear();
        } catch (\Station0\Support\SqliteOnHold) {
            return $response->withStatus(303)->withHeader('Location', $this->adminPath . '/search-log?onhold=1');
        }
        return $response->withStatus(303)->withHeader('Location', $this->adminPath . '/search-log?cleared=1');
    }
}
