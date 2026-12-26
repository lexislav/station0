<?php

declare(strict_types=1);

namespace Station0\Plugin;

use Psr\Log\LoggerInterface;
use Station0\Service\CollectionItem;
use Station0\Service\Page;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\Markup;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Plugins in Twig: their own functions / filters / globals, the public
 * `head_tags()` slot, plus the admin hooks plugin_nav(), plugin_panels(),
 * plugin_badges() and widgets() (DashboardController). With no plugins
 * enabled they return '' / [] right away.
 */
final class TwigExtension extends AbstractExtension implements GlobalsInterface
{
    /** @var array<string, bool> */
    private array $roleCache = [];

    /**
     * @param \Closure(string $role): bool $can   current admin user has the role (admin always does)
     * @param \Closure(): array            $user  current admin user for panel data callbacks
     * @param ?\Closure(): ?\Psr\Http\Message\ServerRequestInterface $request  request being handled (head_tags())
     */
    public function __construct(
        private readonly Plugins $plugins,
        private readonly \Closure $can,
        private readonly \Closure $user,
        private readonly string $adminPath = '/admin',
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $request = null,
    ) {}

    public function getFunctions(): array
    {
        $functions = [
            new TwigFunction('plugin_nav', $this->nav(...)),
            new TwigFunction('plugin_panels', $this->panels(...), ['needs_environment' => true]),
            new TwigFunction('plugin_badges', $this->badges(...)),
            new TwigFunction('head_tags', $this->headTags(...), ['needs_context' => true, 'is_safe' => ['html']]),
        ];
        foreach ($this->plugins->all('twigFunctions') as [, $f]) {
            $functions[] = new TwigFunction($f['name'], $f['callable'], $f['options']);
        }
        return $functions;
    }

    public function getFilters(): array
    {
        $filters = [];
        foreach ($this->plugins->all('twigFilters') as [, $f]) {
            $filters[] = new TwigFilter($f['name'], $f['callable'], $f['options']);
        }
        return $filters;
    }

    public function getGlobals(): array
    {
        $globals = [];
        foreach ($this->plugins->all('twigGlobals') as [, $value, $name]) {
            $globals[$name] = $value;
        }
        return $globals;
    }

    /**
     * `{{ head_tags() }}` in a site layout's `<head>`: every plugin's
     * Registrar::head() output, one per line, in plugin order ('' without).
     *
     * @param array<string, mixed> $context the calling template's context
     */
    public function headTags(array $context): Markup
    {
        $contributors = $this->plugins->all('head');
        if ($contributors === []) {
            return new Markup('', 'UTF-8');
        }
        $request = $this->request !== null ? ($this->request)() : null;
        $page    = ($context['page'] ?? null) instanceof Page ? $context['page'] : null;
        $data    = [
            'page'    => $page,
            'fields'  => is_array($context['fields'] ?? null) ? $context['fields'] : [],
            'status'  => is_int($context['status'] ?? null) ? $context['status'] : 200,
            'preview' => (bool) ($context['preview'] ?? false),
            'path'    => $request !== null ? $request->getUri()->getPath() : ($page?->urlPath ?? (string) ($context['urlPath'] ?? '')),
            'lang'    => is_string($context['lang'] ?? null) ? $context['lang'] : '',
            'request' => $request,
            'vars'    => $context,
        ];
        $out = [];
        foreach ($contributors as [$plugin, $fn]) {
            try {
                $html = $fn($data);
            } catch (\Throwable $e) {
                $this->logger?->error(sprintf("Plugin '%s' head contributor failed: %s", $plugin, $e->getMessage()));
                continue;
            }
            if (is_string($html) && trim($html) !== '') {
                $out[] = trim($html);
            }
        }
        return new Markup(implode("\n", $out), 'UTF-8');
    }

    /** @return list<array{id: string, label: string, url: string, icon: ?string, plugin: string}> */
    public function nav(): array
    {
        $items = [];
        foreach ($this->plugins->all('nav') as [$plugin, $item]) {
            if ($this->can($item['role'])) {
                $items[] = [
                    'id'     => $item['id'],
                    'label'  => $item['label'],
                    'url'    => $this->adminPath . $item['url'],
                    'icon'   => $item['icon'],
                    'plugin' => $plugin,
                ];
            }
        }
        return $items;
    }

    /**
     * Rendered panels for an edit form; $entity null = a new, unsaved one.
     *
     * @param 'page'|'collectionItem' $kind
     * @return list<array{plugin: string, id: string, label: string, html: string}>
     */
    public function panels(Environment $env, string $kind, Page|CollectionItem|null $entity = null, array $csrf = []): array
    {
        $out = [];
        foreach ($this->plugins->all('panels') as [$plugin, $panel]) {
            if (!Plugins::targets($panel['target'], $kind, $entity)
                || ($panel['role'] !== null && !$this->can($panel['role']))) {
                continue;
            }
            try {
                $data = ($panel['data'])($entity, ($this->user)());
                if ($data === null) {
                    continue;
                }
                $html = $env->render($panel['template'], [
                    'entity'    => $entity,
                    'data'      => $data,
                    'csrf'      => $csrf,
                    'panel'     => ['plugin' => $plugin, 'id' => $panel['id'], 'label' => $panel['label']],
                    'pluginUrl' => $this->adminPath . '/' . $plugin,
                ]);
            } catch (\Throwable $e) {
                $this->logger?->error(sprintf("Plugin '%s' panel '%s' failed: %s", $plugin, $panel['id'], $e->getMessage()));
                $html = '<p class="error">Panel failed to load.</p>';
            }
            $out[] = ['plugin' => $plugin, 'id' => $panel['id'], 'label' => $panel['label'], 'html' => $html];
        }
        return $out;
    }

    /**
     * Dashboard widgets the current admin user may see, in plugin order; not
     * rendered yet (DashboardBoxes orders them, renderWidget() fills them).
     *
     * @return list<array{plugin: string, id: string, label: string, size: string, lazy: bool, fields: list<array<string, mixed>>, optional: bool}>
     *         fields = its settings (WidgetSettings)
     */
    public function widgets(): array
    {
        $out = [];
        foreach ($this->plugins->all('widgets') as [$plugin, $widget]) {
            if ($widget['role'] === null || $this->can($widget['role'])) {
                $out[] = ['plugin' => $plugin, 'id' => $widget['id'], 'label' => $widget['label'], 'size' => $widget['size'], 'lazy' => $widget['lazy'],
                    'fields' => $widget['settings'], 'optional' => $widget['optional']];
            }
        }
        return $out;
    }

    /**
     * Body of a widget from widgets(); null = nothing to show (data() null).
     *
     * @param array{plugin: string, id: string, label: string, size: string, values?: array<string, mixed>} $meta values = settings of this box
     * @throws \Throwable a failing data() or template — logged here
     */
    public function renderWidget(Environment $env, array $meta): ?string
    {
        foreach ($this->plugins->all('widgets') as [$plugin, $widget]) {
            if ($plugin !== $meta['plugin'] || $widget['id'] !== $meta['id']) {
                continue;
            }
            try {
                $values = $meta['values'] ?? WidgetSettings::values($widget['settings'], []);
                // One argument for a widget without settings: its callable may have a second one of its own.
                $data = $widget['settings'] === [] ? ($widget['data'])(($this->user)()) : ($widget['data'])(($this->user)(), $values);
                return $data === null ? null : $env->render($widget['template'], [
                    'data'      => $data,
                    'widget'    => ['plugin' => $plugin, 'id' => $meta['id'], 'label' => $meta['label'], 'size' => $meta['size'], 'settings' => $values],
                    'pluginUrl' => $this->adminPath . '/' . $plugin,
                ]);
            } catch (\Throwable $e) {
                $this->logger?->error(sprintf("Plugin '%s' dashboard widget '%s' failed: %s", $plugin, $widget['id'], $e->getMessage()));
                throw $e;
            }
        }
        return null;
    }

    /** @return list<array{plugin: string, label: string, title: string, tone: string}> */
    public function badges(Page|CollectionItem $entity): array
    {
        $kind = $entity instanceof Page ? 'page' : 'collectionItem';
        $out  = [];
        foreach ($this->plugins->all('badges') as [$plugin, $badge]) {
            if (!Plugins::targets($badge['target'], $kind, $entity)
                || ($badge['role'] !== null && !$this->can($badge['role']))) {
                continue;
            }
            try {
                $b = ($badge['provider'])($entity);
            } catch (\Throwable $e) {
                $this->logger?->error(sprintf("Plugin '%s' badge failed: %s", $plugin, $e->getMessage()));
                continue;
            }
            if (!is_array($b) || (string) ($b['label'] ?? '') === '') {
                continue;
            }
            $out[] = [
                'plugin' => $plugin,
                'label'  => (string) $b['label'],
                'title'  => (string) ($b['title'] ?? ''),
                'tone'   => in_array($b['tone'] ?? '', ['warn', 'danger'], true) ? $b['tone'] : 'info',
            ];
        }
        return $out;
    }

    private function can(string $role): bool
    {
        return $this->roleCache[$role] ??= ($this->can)($role);
    }
}
