<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Plugin\Registrar;
use Station0\Tests\Plugin\Fixtures\FixturePlugin;
use Station0\Tests\Plugin\Fixtures\WidgetPlugin;

/** Registrar::dashboardWidget() on the admin dashboard. */
final class DashboardWidgetsAppTest extends TestCase
{
    use BootsApp;

    public function testWidgetsRenderInPluginOrderWithSizes(): void
    {
        $app  = $this->boot([WidgetPlugin::class => []], Role::ADMIN);
        $res  = $this->get($app, '/admin');
        $html = (string) $res->getBody();

        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('<section class="dashboard-widgets"', $html);
        self::assertStringContainsString('id="widget-widgets-hello"', $html);
        self::assertStringContainsString('class="dashboard-widget size-half"', $html);
        // Label = lang key from the plugin's translations, data() gets the user.
        self::assertStringContainsString('>Hello widget</h2>', $html);
        self::assertStringContainsString('hi ed@example.com [widgets/hello/half] @ /admin/widgets', $html);
        self::assertStringContainsString('class="dashboard-widget size-full" id="widget-widgets-admins"', $html);
        self::assertStringContainsString('[widgets/third/third]', $html);
        self::assertLessThan(strpos($html, 'id="widget-widgets-admins"'), strpos($html, 'id="widget-widgets-hello"'));
        // The core cards stay.
        self::assertStringContainsString('<ul class="cards">', $html);
    }

    public function testRoleFiltersWidgets(): void
    {
        $html = (string) $this->get($this->boot([WidgetPlugin::class => []], Role::EDITOR), '/admin')->getBody();
        self::assertStringContainsString('id="widget-widgets-hello"', $html);
        self::assertStringContainsString('id="widget-widgets-third"', $html);
        self::assertStringNotContainsString('id="widget-widgets-admins"', $html);
        self::assertStringNotContainsString('secret', $html);
    }

    public function testNullHidesAndFailuresAreLoggedAndSkipped(): void
    {
        $res  = $this->get($this->boot([WidgetPlugin::class => []], Role::ADMIN), '/admin');
        $html = (string) $res->getBody();

        self::assertSame(200, $res->getStatusCode());
        self::assertStringNotContainsString('id="widget-widgets-quiet"', $html);
        self::assertStringNotContainsString('id="widget-widgets-broken"', $html);
        self::assertStringNotContainsString('id="widget-widgets-no-template"', $html);
        self::assertStringNotContainsString('exploded', $html);
        self::assertTrue($this->log->hasErrorThatContains("Plugin 'widgets' dashboard widget 'broken' failed: widget data exploded"));
        self::assertTrue($this->log->hasErrorThatContains("Plugin 'widgets' dashboard widget 'no-template' failed"));
    }

    public function testNoWidgetsLeavesTheDashboardAsBefore(): void
    {
        foreach ([[], [FixturePlugin::class => []]] as $plugins) {
            $html = (string) $this->get($this->boot($plugins, Role::ADMIN), '/admin')->getBody();
            self::assertStringContainsString('<ul class="cards">', $html);
            self::assertStringNotContainsString('dashboard-widget', $html);
        }
    }

    public function testDeclarationIsValidated(): void
    {
        foreach ([
            ['Bad Id', 'half', 'Invalid widget id'],
            ['ok', 'huge', 'Invalid widget size'],
        ] as [$id, $size, $message]) {
            try {
                (new Registrar(new WidgetPlugin()))->dashboardWidget($id, 'L', 't.twig', fn () => [], null, $size);
                self::fail('Expected an exception for ' . $id . '/' . $size);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $r = (new Registrar(new WidgetPlugin()))->dashboardWidget('a', 'L', 't.twig', fn () => []);
        $this->expectExceptionMessage("Duplicate widget id 'a'");
        $r->dashboardWidget('a', 'L', 't.twig', fn () => []);
    }
}
