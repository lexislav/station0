<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Station0\Plugin\PluginSettings;

/**
 * {adminPath}/{plugin}/settings — the form of Registrar::settings().
 * Routes are added per plugin in Bootstrap, behind the declared role.
 */
final class PluginSettingsController
{
    public function __construct(
        private readonly PluginSettings $settings,
        private readonly Twig $twig,
        private readonly string $adminPath,
        private readonly bool $canSeeOverview,
    ) {}

    public function show(Request $request, Response $response, string $plugin): Response
    {
        return $this->render($response, $plugin, null, null, isset($request->getQueryParams()['saved']));
    }

    public function update(Request $request, Response $response, string $plugin): Response
    {
        $body  = (array) $request->getParsedBody();
        $input = is_array($body['settings'] ?? null) ? $body['settings'] : [];
        $error = $this->settings->save($plugin, $input);
        if ($error !== null) {
            return $this->render($response->withStatus(422), $plugin, $input, $error, false);
        }
        return $response->withStatus(303)->withHeader('Location', $this->adminPath . '/' . $plugin . '/settings?saved=1');
    }

    private function render(Response $response, string $plugin, ?array $posted, ?string $error, bool $saved): Response
    {
        return $this->twig->render($response, '@admin/plugin-settings.twig', [
            'activeNav' => $this->canSeeOverview ? 'settings' : '',
            'plugin'    => $plugin,
            'label'     => $this->settings->label($plugin),
            'fields'    => $this->settings->form($plugin, $posted),
            'action'    => $this->adminPath . '/' . $plugin . '/settings',
            'backUrl'   => $this->canSeeOverview ? $this->adminPath . '/settings#plugins' : null,
            'error'     => $error,
            'saved'     => $saved,
        ]);
    }
}
