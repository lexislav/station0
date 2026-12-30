<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;

/** Role `chief-editor`: everything an editor may, plus editorial accounts and all redirect rules. */
final class ChiefEditorAppTest extends TestCase
{
    use BootsApp;

    private function app(int $role = Role::SUPER_EDITOR, array $plugins = []): App
    {
        $app = $this->boot($plugins, $role);
        $this->get($app, '/admin/profile'); // creates the database
        $pdo  = new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
        $stmt = $pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (?, ?, ?, ?, 1, ?, ?)');
        $stmt->execute([1, 'ed@example.com', password_hash('secret-123', PASSWORD_DEFAULT), 'ed', $role, 1700000000]);
        $stmt->execute([2, 'boss@example.com', password_hash('secret-123', PASSWORD_DEFAULT), 'boss', Role::ADMIN, 1700000000]);
        $stmt->execute([3, 'writer@example.com', password_hash('secret-123', PASSWORD_DEFAULT), 'writer', Role::EDITOR, 1700000000]);
        return $app;
    }

    public function testChiefEditorEntersTheAdminAndSeesUsersButNotSettings(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin')->getBody();

        self::assertStringContainsString('<span class="sidebar-user-role">Chief editor</span>', $html);
        self::assertStringContainsString('data-nav="users"', $html);
        self::assertStringNotContainsString('data-nav="settings"', $html);
        self::assertSame(403, $this->get($app, '/admin/settings')->getStatusCode());
    }

    public function testUserListHasNoWayToAdminsAndTheFormOffersNoAdminRole(): void
    {
        $app = $this->app();
        $res = $this->get($app, '/admin/users');
        self::assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertStringContainsString('<span class="tag subtle">Administrator</span>', $html);
        self::assertStringNotContainsString('/admin/users/2/edit', $html);
        self::assertStringContainsString('/admin/users/3/edit', $html);
        self::assertStringContainsString('/admin/users/3/delete', (string) $this->get($app, '/admin/users/3/edit')->getBody());

        $form = (string) $this->get($app, '/admin/users/new')->getBody();
        self::assertStringNotContainsString('<option value="admin"', $form);
        self::assertStringContainsString('<option value="chief-editor">Chief editor</option>', $form);
        self::assertStringContainsString('<option value="editor" selected>Editor</option>', $form);
        self::assertStringContainsString('<option value="member">Member</option>', $form);
    }

    public function testChiefEditorCannotCreateOrDeleteAnAdmin(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/users',
            ['username' => 'x', 'email' => 'x@example.com', 'password' => 'secret-123', 'role' => 'admin'], '/admin/users/new');
        self::assertSame(403, $res->getStatusCode());
        self::assertStringContainsString('You cannot give this role.', (string) $res->getBody());

        $res = $this->post($app, '/admin/users/2/delete', [], '/admin/users');
        self::assertSame(403, $res->getStatusCode());
        self::assertStringContainsString('Only an administrator can delete this account.', (string) $res->getBody());
        $pdo = new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
        self::assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    public function testEditorHasNoUserManagement(): void
    {
        $app  = $this->app(Role::EDITOR);
        $html = (string) $this->get($app, '/admin')->getBody();
        self::assertStringNotContainsString('data-nav="users"', $html);
        self::assertSame(403, $this->get($app, '/admin/users')->getStatusCode());
    }

    public function testAdminStillGivesEveryRole(): void
    {
        $form = (string) $this->get($this->app(Role::ADMIN), '/admin/users/new')->getBody();
        self::assertStringContainsString('<option value="admin">Administrator</option>', $form);
    }

    public function testEditorRoutesAndAllRedirectRulesAreOpenToTheChiefEditor(): void
    {
        $app = $this->app(Role::SUPER_EDITOR, ['redirects' => []]);
        $res = $this->get($app, '/admin/redirects?new=1');
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('name="type"', (string) $res->getBody());
        self::assertStringNotContainsString('Editors can add exact rules', (string) $res->getBody());

        $res = $this->get($this->app(Role::EDITOR, ['redirects' => []]), '/admin/redirects?new=1');
        self::assertStringNotContainsString('name="type"', (string) $res->getBody());
        self::assertStringContainsString('Editors can add exact rules', (string) $res->getBody());
    }
}
