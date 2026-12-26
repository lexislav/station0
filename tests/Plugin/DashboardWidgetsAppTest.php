<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Plugin\Registrar;
use Station0\Tests\Plugin\Fixtures\FixturePlugin;
use Station0\Tests\Plugin\Fixtures\LazyWidgetPlugin;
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
            self::assertStringNotContainsString('id="widget-', $html);
            self::assertStringNotContainsString('data-box-src', $html);
        }
    }

    // ─── Boxes loaded after the page (lazy: true) ───

    public function testLazyWidgetIsAPlaceholderFilledByItsOwnRequest(): void
    {
        $app  = $this->boot([LazyWidgetPlugin::class => []], Role::ADMIN);
        $html = (string) $this->get($app, '/admin')->getBody();
        self::assertSame(0, LazyWidgetPlugin::$calls, 'the dashboard does not run data()');
        self::assertStringContainsString('id="widget-slow-numbers"', $html);
        self::assertStringContainsString('data-box-src="/admin/dashboard/box/slow/numbers?size=third"', $html);
        self::assertStringContainsString('/admin/assets/dashboard.js', $html);

        $res = $this->get($app, '/admin/dashboard/box/slow/numbers?size=full');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('ed@example.com [slow/numbers/full] @ /admin/slow', (string) $res->getBody());
        self::assertStringNotContainsString('<html', (string) $res->getBody());
    }

    public function testLazyWidgetAnswersNothingFailedForeignAndUnknown(): void
    {
        $app    = $this->boot([LazyWidgetPlugin::class => []], Role::EDITOR);
        $status = fn (string $id): int => $this->get($app, '/admin/dashboard/box/' . $id)->getStatusCode();
        self::assertSame(204, $status('slow/nothing'));
        self::assertSame(500, $status('slow/broken'));
        self::assertTrue($this->log->hasErrorThatContains("Plugin 'slow' dashboard widget 'broken' failed: too slow"));
        self::assertSame('', (string) $this->get($app, '/admin/dashboard/box/slow/broken')->getBody(), 'no message leaks');
        self::assertSame(404, $status('slow/admins'), 'the role is checked again');
        self::assertSame(404, $status('slow/gone'));
        self::assertSame(404, $status('other/numbers'));
        self::assertStringNotContainsString('widget-slow-admins', (string) $this->get($app, '/admin')->getBody());

        $out = $this->get($this->reboot(null), '/admin/dashboard/box/slow/numbers');
        self::assertNotSame(200, $out->getStatusCode());
        self::assertStringNotContainsString('@ /admin/slow', (string) $out->getBody());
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
