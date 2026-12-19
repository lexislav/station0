<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Delight\Auth\Auth;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Station0\Plugin\TwigExtension as PluginTwigExtension;
use Station0\Service\ContentRepository;
use Station0\Service\ContentRights;
use Station0\Service\ReviewQueue;

final class DashboardController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Twig $twig,
        private readonly ContentRepository $content,
        private readonly array $rolesMap,
        private readonly ?ReviewQueue $reviews = null,
        private readonly ?ContentRights $rights = null,
    ) {}

    public function index(Request $request, Response $response): Response
    {
        $pages = $this->content->all();
        // Plugin widgets (Registrar::dashboardWidget), filtered by role.
        $env     = $this->twig->getEnvironment();
        $widgets = $env->hasExtension(PluginTwigExtension::class)
            ? $env->getExtension(PluginTwigExtension::class)->widgets($env)
            : [];
        return $this->twig->render($response, '@admin/dashboard.twig', [
            'user' => [
                'email' => $this->auth->getEmail(),
                'isAdmin' => $this->auth->hasRole($this->rolesMap['admin']),
                'isChief' => $this->auth->hasAnyRole(...\Station0\Support\Roles::grantingMasks('chief-editor', $this->rolesMap)),
            ],
            'pageCount' => count($pages),
            'widgets' => $widgets,
            // Review workflow (0.51): editors see the queue, contributors their drafts.
            'reviewQueue' => $this->reviews !== null && $this->rights !== null && $this->rights->mayPublish()
                ? $this->reviews->pending() : null,
            'myDrafts'    => $this->reviews !== null && $this->rights !== null && $this->rights->restricted()
                ? $this->reviews->mine($this->rights->userId()) : null,
        ]);
    }
}
