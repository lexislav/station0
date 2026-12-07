<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;

/** The signed-in user's own page: /admin/profile + password change. */
final class ProfileAppTest extends TestCase
{
    use BootsApp;

    private function app(int $role = Role::EDITOR): App
    {
        $app = $this->boot([], $role);
        $this->get($app, '/admin/profile'); // creates the database
        $pdo = new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
        $pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (1, ?, ?, ?, 1, ?, ?)')
            ->execute(['ed@example.com', password_hash('old-secret', PASSWORD_DEFAULT), 'ed', $role, 1700000000]);
        return $app;
    }

    private function storedHash(): string
    {
        $pdo = new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
        return (string) $pdo->query('SELECT password FROM users WHERE id = 1')->fetchColumn();
    }

    public function testProfileShowsTheAccountAndTheSidebarLinksToIt(): void
    {
        $html = (string) $this->get($this->app(), '/admin/profile')->getBody();

        self::assertStringContainsString('<div class="profile-email">ed@example.com</div>', $html);
        self::assertStringContainsString('ed · Editor', $html);
        self::assertStringContainsString('name="current_password"', $html);
        self::assertMatchesRegularExpression('#<a class="sidebar-user-link active" href="/admin/profile"#', $html);
    }

    public function testPasswordChangeNeedsTheCurrentPassword(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/profile/password',
            ['current_password' => 'wrong', 'new_password' => 'brand-new-1', 'new_password_repeat' => 'brand-new-1'], '/admin/profile');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('The current password is not correct.', (string) $res->getBody());
        self::assertTrue(password_verify('old-secret', $this->storedHash()));

        $res = $this->post($app, '/admin/profile/password',
            ['current_password' => 'old-secret', 'new_password' => 'short', 'new_password_repeat' => 'short'], '/admin/profile');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('at least 8 characters', (string) $res->getBody());

        $res = $this->post($app, '/admin/profile/password',
            ['current_password' => 'old-secret', 'new_password' => 'brand-new-1', 'new_password_repeat' => 'brand-new-2'], '/admin/profile');
        self::assertSame(422, $res->getStatusCode());

        $res = $this->post($app, '/admin/profile/password',
            ['current_password' => 'old-secret', 'new_password' => 'brand-new-1', 'new_password_repeat' => 'brand-new-1'], '/admin/profile');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/profile?saved=1', $res->getHeaderLine('Location'));
        self::assertTrue(password_verify('brand-new-1', $this->storedHash()));
        self::assertStringContainsString('Your password has been changed.', (string) $this->get($app, '/admin/profile?saved=1')->getBody());
    }

    public function testWrongPasswordsAreThrottled(): void
    {
        $app = $this->app();
        for ($i = 0; $i < 5; $i++) {
            $this->post($app, '/admin/profile/password', ['current_password' => 'nope', 'new_password' => 'x', 'new_password_repeat' => 'x'], '/admin/profile');
        }
        $res = $this->post($app, '/admin/profile/password',
            ['current_password' => 'old-secret', 'new_password' => 'brand-new-1', 'new_password_repeat' => 'brand-new-1'], '/admin/profile');
        self::assertSame(429, $res->getStatusCode());
        self::assertTrue(password_verify('old-secret', $this->storedHash()), 'locked: even the right password waits');
    }
}
