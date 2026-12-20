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

    /**
     * Wide monitors: the content cap grows with the window but never drops
     * below 1200 px (so nothing changes under ~1460 px), the edit aside widens
     * only from 1800 px, and prose keeps --measure.
     */
    public function testContentWidthGrowsOnWideMonitorsOnly(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/assets/admin.css');

        self::assertMatchesRegularExpression('/--content-max:\s*clamp\(1200px,\s*\d+vw,\s*\d+px\);/', $css);
        self::assertMatchesRegularExpression('/\.admin-main \{[^}]*max-width: var\(--content-max\)/', $css);
        self::assertStringContainsString('--edit-aside-w: 300px;', $css);
        self::assertStringContainsString('grid-template-columns: minmax(0, 1fr) var(--edit-aside-w);', $css);
        self::assertMatchesRegularExpression('/@media \(min-width: 1800px\) \{ :root \{ --edit-aside-w: 340px; \} \}/', $css);
        self::assertMatchesRegularExpression('/\.ProseMirror \{\s*padding-right: max\(25px, calc\(100% - var\(--measure\)\)\);/', $css);
    }
}
