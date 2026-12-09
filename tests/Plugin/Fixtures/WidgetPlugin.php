<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;

/** Dashboard widgets: shown, role-gated, hidden by null, failing (DashboardWidgetsAppTest). */
final class WidgetPlugin extends BasePlugin
{
    public function name(): string
    {
        return 'widgets';
    }

    public function register(Registrar $r): void
    {
        $r->templates('widgets', __DIR__ . '/widgets');
        $r->translations(['en' => ['widgets_hello' => 'Hello widget']]);

        $r->dashboardWidget('hello', 'widgets_hello', '@widgets/widget.twig',
            fn (array $user): array => ['text' => 'hi ' . ($user['email'] ?? '')]);
        $r->dashboardWidget('admins', 'Admins only', '@widgets/widget.twig',
            fn (): array => ['text' => 'secret'], 'admin', 'full');
        $r->dashboardWidget('third', 'Small', '@widgets/widget.twig',
            fn (): array => ['text' => 'small'], 'editor', 'third');
        $r->dashboardWidget('quiet', 'Quiet', '@widgets/widget.twig', fn (): ?array => null);
        $r->dashboardWidget('broken', 'Broken', '@widgets/widget.twig',
            fn (): array => throw new \RuntimeException('widget data exploded'));
        $r->dashboardWidget('no-template', 'No template', '@widgets/missing.twig', fn (): array => ['text' => 'x']);
    }
}
