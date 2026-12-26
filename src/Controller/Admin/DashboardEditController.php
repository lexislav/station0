<?php

declare(strict_types=1);

namespace Station0\Controller\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Station0\Plugin\TwigExtension as PluginTwigExtension;
use Station0\Service\DashboardEditor;
use Station0\Service\DashboardLayout;
use Station0\Service\UserDashboard;

/**
 * Edit mode of the dashboard (0.67), `{adminPath}/dashboard/edit?for=…`:
 * `everyone` and each role for admins, `me` for people whose role may keep an
 * own copy (`may_adjust`). Every action checks that again.
 */
final class DashboardEditController
{
    use Responds;

    private const MAX_POST = 65536;

    public function __construct(
        private readonly Twig $twig,
        private readonly DashboardEditor $editor,
        private readonly DashboardLayout $layout,
        private readonly UserDashboard $mine,
        /** @var \Closure(): array<string, mixed> the signed-in admin user (`admin.user`) */
        private readonly \Closure $user,
        private readonly string $adminPath,
    ) {}

    public function form(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $for   = $this->scope($query['for'] ?? null);
        return $for === null
            ? $this->forbidden($response)
            : $this->render($response, $for, ['saved' => ($query['saved'] ?? '') === '1']);
    }

    /** `layout` (JSON, dashboard-edit.js), `base_version`, `force_overwrite`, for everyone `may_adjust[]`. */
    public function save(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $for  = $this->scope($data['for'] ?? null);
        if ($for === null) {
            return $this->forbidden($response);
        }
        $json   = is_string($data['layout'] ?? null) ? $data['layout'] : '';
        $posted = strlen($json) <= self::MAX_POST ? DashboardEditor::read($json) : null;
        if ($posted === null) {
            return $this->render($response->withStatus(422), $for, ['error' => 'dashboard_edit_invalid']);
        }
        $adjust = isset($data['may_adjust']) ? array_values(array_filter((array) $data['may_adjust'], is_string(...))) : null;
        $input  = ['posted' => $posted, 'mayAdjust' => $adjust, 'version' => (string) ($data['base_version'] ?? '')];
        try {
            $saved = $this->editor->save($for, $this->isChief(), $this->widgets(), $posted, $adjust,
                !empty($data['force_overwrite']) ? null : $input['version']);
        } catch (\RuntimeException $e) {
            return $this->render($response->withStatus(500), $for, $input + ['error' => 'dashboard_edit_failed', 'reason' => $e->getMessage()]);
        }
        if (!$saved) {
            return $this->render($response->withStatus(409), $for, $input + ['conflict' => true]);
        }
        return $this->seeOther($response, $for === DashboardEditor::ME ? '' : '/dashboard/edit?for=' . rawurlencode($for) . '&saved=1');
    }

    /** Back to the layout this one replaced. */
    public function reset(Request $request, Response $response): Response
    {
        $for = $this->scope(((array) $request->getParsedBody())['for'] ?? null);
        if ($for === null) {
            return $this->forbidden($response);
        }
        try {
            $this->editor->reset($for);
        } catch (\RuntimeException $e) {
            return $this->render($response->withStatus(500), $for, ['error' => 'dashboard_edit_failed', 'reason' => $e->getMessage()]);
        }
        return $this->seeOther($response, $for === DashboardEditor::ME ? '' : '/dashboard/edit?for=' . rawurlencode($for) . '&saved=1');
    }

    /** "Keep mine" in the note about a changed layout. */
    public function keep(Request $request, Response $response): Response
    {
        $this->mine->keep();
        return $this->seeOther($response, '');
    }

    /** The scope asked for, or the one the user starts with; null = not theirs. */
    private function scope(mixed $for): ?string
    {
        $admin = !empty(($this->user)()['isAdmin']);
        $mine  = $this->mine->mayAdjust();
        if ($for === null) {
            return $mine ? DashboardEditor::ME : ($admin ? DashboardEditor::EVERYONE : null);
        }
        return match (true) {
            $for === DashboardEditor::ME => $mine ? $for : null,
            !$admin                      => null,
            $for === DashboardEditor::EVERYONE, in_array($for, $this->editor->roles(), true) => $for,
            default                      => null,
        };
    }

    private function render(Response $response, string $for, array $with = []): Response
    {
        $admin  = !empty(($this->user)()['isAdmin']);
        $scopes = [];
        if ($this->mine->mayAdjust()) {
            $scopes[] = ['for' => DashboardEditor::ME, 'own' => $this->editor->isSet(DashboardEditor::ME)];
        }
        foreach ($admin ? [DashboardEditor::EVERYONE, ...$this->editor->roles()] : [] as $scope) {
            $scopes[] = ['for' => $scope, 'own' => $this->editor->isSet($scope)];
        }
        return $this->twig->render($response->withHeader('Cache-Control', 'private, no-store'), '@admin/dashboard-edit.twig', [
            'for'       => $for,
            'scopes'    => $scopes,
            'roles'     => $this->editor->roles(),
            'layout'    => $this->editor->view($for, $this->isChief(), $this->widgets(), $with['posted'] ?? null),
            'isSet'     => $this->editor->isSet($for),
            'mayAdjust' => $with['mayAdjust'] ?? $this->layout->mayAdjust(),
            'version'   => $with['version'] ?? $this->editor->version($for),
            'problem'   => $for !== DashboardEditor::ME ? $this->layout->problem() : null,
            'conflict'  => $with['conflict'] ?? false,
            'error'     => $with['error'] ?? null,
            'reason'    => $with['reason'] ?? '',
            'saved'     => $with['saved'] ?? false,
            'rerendered' => isset($with['posted']),
        ]);
    }

    private function isChief(): bool
    {
        $user = ($this->user)();
        return !empty($user['isChief']) || !empty($user['isAdmin']);
    }

    /** @return list<array<string, mixed>> */
    private function widgets(): array
    {
        $env = $this->twig->getEnvironment();
        return $env->hasExtension(PluginTwigExtension::class) ? $env->getExtension(PluginTwigExtension::class)->widgets() : [];
    }

    private function seeOther(Response $response, string $path): Response
    {
        return $response->withStatus(303)->withHeader('Location', $this->adminPath . $path);
    }
}
