<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** The admin shell (layout.twig): sidebar header, sections, user footer, branding. */
final class AdminLayoutAppTest extends TestCase
{
    use BootsApp;

    private function html(string $path = '/admin/pages', ?int $role = Role::ADMIN, ?\Closure $prepare = null): string
    {
        $res = $this->get($this->boot([], $role, prepare: $prepare), $path);
        self::assertSame(200, $res->getStatusCode());
        return (string) $res->getBody();
    }

    public function testSidebarShowsTheSiteNameSectionsAndUser(): void
    {
        $html = $this->html();

        self::assertStringContainsString('<span class="sidebar-name">Test site</span>', $html);
        self::assertMatchesRegularExpression('/class="nav-heading">[^<]+<\/div>\s*<a data-nav="dashboard"/', $html, 'core links sit in the first section');
        self::assertStringContainsString('data-nav="collections"', $html);
        self::assertStringContainsString('class="sidebar-user-email">ed@example.com</span>', $html);
        self::assertStringContainsString('action="/admin/logout"', $html);
        self::assertMatchesRegularExpression('/<div class="sidebar-sig">station0/', $html, 'branding only in the footer');
        self::assertMatchesRegularExpression('#/admin/assets/admin\.css\?v=[0-9a-f]{10}"#', $html, 'stylesheet carries a cache-buster');
    }

    public function testSiteNameDefaultsToStation0(): void
    {
        $html = $this->html(prepare: fn (TestSite $site) => $site->configure(['name' => '']));

        self::assertStringContainsString('<span class="sidebar-name">station0</span>', $html);
        self::assertStringContainsString('<title>Admin · station0</title>', $this->html('/admin', prepare: fn (TestSite $site) => $site->configure(['name' => ''])));
    }

    public function testUsersAndSettingsAreForAdminsOnly(): void
    {
        $admin = $this->html();
        self::assertStringContainsString('data-nav="users" href="/admin/users"', $admin);
        self::assertStringContainsString('data-nav="settings" href="/admin/settings"', $admin);

        $editor = $this->html(role: Role::EDITOR);
        self::assertStringNotContainsString('data-nav="users"', $editor);
        self::assertStringNotContainsString('data-nav="settings"', $editor);
        self::assertStringContainsString('class="sidebar-user-role">Editor</span>', $editor);
    }
}
