<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Station0\Plugin\Registrar;
use Station0\Plugin\TwigExtension as PluginTwigExtension;
use Station0\Service\ContentRepository;
use Station0\Service\DashboardBoxes;
use Station0\Service\QuickActions;
use Station0\Service\Upcoming;
use Station0\Service\UserDashboard;

/** The admin's first screen: cards on top (QuickActions), boxes below (DashboardBoxes). */
final class DashboardController
{
    public function __construct(
        private readonly Twig $twig,
        private readonly ContentRepository $content,
        /** @var \Closure(): array<string, mixed> the signed-in admin user (`admin.user`) */
        private readonly \Closure $user,
        private readonly QuickActions $actions,
        private readonly DashboardBoxes $boxes,
        private readonly UserDashboard $layout,
    ) {}

    public function index(Request $request, Response $response): Response
    {
        $user  = ($this->user)();
        $cards = $this->actions->cards(!empty($user['isChief']) || !empty($user['isAdmin']));
        $env   = $this->twig->getEnvironment();
        $plugins = $this->plugins();

        $boxes = [];
        foreach ($this->boxes->all($plugins?->widgets() ?? []) as $box) {
            if (isset($box['widget'])) {
                $widget = $box['widget'];
                $html   = null;
                if (!$widget['lazy']) {
                    try {
                        $html = $plugins->renderWidget($env, $widget);
                    } catch (\Throwable) {
                        continue;   // logged; the dashboard always renders
                    }
                    if ($html === null) {
                        continue;
                    }
                }
                $box['html'] = $html;
            }
            $boxes[] = $box;
        }

        return $this->twig->render($response, '@admin/dashboard.twig', [
            'user'         => $user,
            'cards'        => $cards,
            'pageCount'    => in_array('page-count', array_column($cards, 'type'), true) ? count($this->content->all()) : null,
            'boxes'        => $boxes,
            'mayAdjust'    => !empty($user['isAdmin']) || $this->layout->mayAdjust(),
            'outdated'     => $this->layout->outdated(),
            'upcomingShow' => Upcoming::SHOW,
        ]);
    }

    /**
     * `GET {adminPath}/dashboard/box/{plugin}/{id}` — the body of one plugin
     * widget, for those loaded after the page (dashboard.js). 404 = no such
     * widget for this user (the role and a chosen stream are checked here again;
     * `settings[…]` = those of the box), 204 = nothing to
     * show, 500 = it failed (logged).
     */
    public function box(Request $request, Response $response, array $args): Response
    {
        $response = $response->withHeader('Cache-Control', 'private, no-store');
        $plugins  = $this->plugins();
        $size     = (string) ($request->getQueryParams()['size'] ?? '');
        foreach ($plugins?->widgets() ?? [] as $widget) {
            if ($widget['plugin'] !== $args['plugin'] || $widget['id'] !== $args['id']) {
                continue;
            }
            if (in_array($size, Registrar::WIDGET_SIZES, true)) {
                $widget['size'] = $size;
            }
            $widget = $this->boxes->widget($widget, \Station0\Service\DashboardLayout::readSettings($request->getQueryParams()['settings'] ?? []) ?? []);
            if ($widget === null) {
                break;
            }
            // PHP holds the session for one request at a time: let go of it, so
            // a slow box does not make the next click wait. (The form token of
            // this session exists since the dashboard page.)
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            try {
                $html = $plugins->renderWidget($this->twig->getEnvironment(), $widget);
            } catch (\Throwable) {
                return $response->withStatus(500);
            }
            if ($html === null) {
                return $response->withStatus(204);
            }
            $response->getBody()->write($html);
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        }
        return $response->withStatus(404);
    }

    private function plugins(): ?PluginTwigExtension
    {
        $env = $this->twig->getEnvironment();
        return $env->hasExtension(PluginTwigExtension::class) ? $env->getExtension(PluginTwigExtension::class) : null;
    }
}
