<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Fixtures;

use Station0\Plugin\BasePlugin;
use Station0\Plugin\Registrar;

/** Dashboard widgets that load after the page (DashboardWidgetsAppTest). */
final class LazyWidgetPlugin extends BasePlugin
{
    public static int $calls = 0;

    public function name(): string
    {
        return 'slow';
    }

    public function register(Registrar $r): void
    {
        self::$calls = 0;
        $r->templates('slow', __DIR__ . '/widgets');
        $r->dashboardWidget('numbers', 'Numbers', '@slow/widget.twig', function (array $user): array {
            self::$calls++;
            return ['text' => $user['email']];
        }, null, 'third', lazy: true);
        $r->dashboardWidget('nothing', 'Nothing', '@slow/widget.twig', fn (): ?array => null, lazy: true);
        $r->dashboardWidget('broken', 'Broken', '@slow/widget.twig', fn (): array => throw new \RuntimeException('too slow'), lazy: true);
        $r->dashboardWidget('admins', 'Admins', '@slow/widget.twig', fn (): array => ['text' => 'secret'], 'admin', lazy: true);
    }
}
