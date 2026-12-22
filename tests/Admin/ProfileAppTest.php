<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\PasswordHash;
use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;

/** The signed-in user's own page: /admin/profile + password change. */
final class ProfileAppTest extends TestCase
{
    use BootsApp;

    /** $plainHash: an older row stored with plain password_hash() (no `$pa01` prefix). */
    private function app(int $role = Role::EDITOR, bool $plainHash = false): App
    {
        $app = $this->boot([], $role);
        $this->get($app, '/admin/profile'); // creates the database
        $pdo = new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
        $pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (1, ?, ?, ?, 1, ?, ?)')
            ->execute(['ed@example.com', $plainHash ? password_hash('old-secret', PASSWORD_DEFAULT) : PasswordHash::from('old-secret'), 'ed', $role, 1700000000]);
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
        self::assertTrue(PasswordHash::verify('old-secret', $this->storedHash()));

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
        self::assertTrue(PasswordHash::verify('brand-new-1', $this->storedHash()));
        self::assertFalse(PasswordHash::verify('old-secret', $this->storedHash()));
        self::assertStringContainsString('Your password has been changed.', (string) $this->get($app, '/admin/profile?saved=1')->getBody());
    }

    public function testStoredHashesAreInDelightFormat(): void
    {
        $this->app();
        self::assertStringStartsWith('$pa01', $this->storedHash(), 'the test user looks like one Delight\\Auth created');
    }

    public function testAccountWithAPlainHashCanChangeItsPassword(): void
    {
        $app = $this->app(Role::EDITOR, true);
        self::assertStringStartsWith('$2y$', $this->storedHash());

        $res = $this->post($app, '/admin/profile/password',
            ['current_password' => 'old-secret', 'new_password' => 'brand-new-1', 'new_password_repeat' => 'brand-new-1'], '/admin/profile');
        self::assertSame(303, $res->getStatusCode());
        self::assertStringStartsWith('$pa01', $this->storedHash(), 'rewritten in the Delight format');
        self::assertTrue(PasswordHash::verify('brand-new-1', $this->storedHash()));
        self::assertFalse(PasswordHash::verify('old-secret', $this->storedHash()));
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
        self::assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'));
        self::assertTrue(PasswordHash::verify('old-secret', $this->storedHash()), 'locked: even the right password waits');
    }

    public function testTheRightPasswordNeverLocks(): void
    {
        $app  = $this->app();
        $send = fn (string $old, string $new) => $this->post($app, '/admin/profile/password',
            ['current_password' => $old, 'new_password' => $new, 'new_password_repeat' => $new], '/admin/profile')->getStatusCode();
        for ($i = 0; $i < 4; $i++) {
            self::assertSame(422, $send('nope', 'brand-new-1'));
        }
        // The fifth attempt and more, with a new password that is too short.
        for ($i = 0; $i < 6; $i++) {
            self::assertSame(422, $send('old-secret', 'short'));
        }
        self::assertSame(303, $send('old-secret', 'brand-new-1'));
    }

    public function testAppearanceIsStoredPerUserAndSetsDataTheme(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/profile')->getBody();
        self::assertStringNotContainsString('data-theme=', $html, 'System (default): the OS decides');
        self::assertMatchesRegularExpression('#name="theme" value="system" checked#', $html);

        $res = $this->post($app, '/admin/profile/appearance', ['theme' => 'dark'], '/admin/profile');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/profile?saved=appearance', $res->getHeaderLine('Location'));
        $html = (string) $this->get($app, '/admin/profile?saved=appearance')->getBody();
        self::assertStringContainsString('<html lang="en" data-theme="dark">', $html);
        self::assertMatchesRegularExpression('#name="theme" value="dark" checked#', $html);
        self::assertStringContainsString('Appearance saved.', $html);
        // Every admin page, not only the profile.
        self::assertStringContainsString('data-theme="dark"', (string) $this->get($app, '/admin')->getBody());

        $this->post($app, '/admin/profile/appearance', ['theme' => 'light'], '/admin/profile');
        self::assertStringContainsString('data-theme="light"', (string) $this->get($app, '/admin/profile')->getBody());

        $this->post($app, '/admin/profile/appearance', ['theme' => 'system'], '/admin/profile');
        self::assertStringNotContainsString('data-theme=', (string) $this->get($app, '/admin/profile')->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM station0_user_prefs')->fetchColumn(), 'System is not stored');
    }

    public function testUnknownThemeIs422AndKeepsTheStoredChoice(): void
    {
        $app = $this->app();
        $this->post($app, '/admin/profile/appearance', ['theme' => 'dark'], '/admin/profile');
        $res = $this->post($app, '/admin/profile/appearance', ['theme' => 'neon'], '/admin/profile');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('Choose System, Dark or Light.', (string) $res->getBody());
        self::assertSame('dark', $this->pdo()->query("SELECT value FROM station0_user_prefs WHERE user_id = 1 AND key = 'theme'")->fetchColumn());
    }

    private function pdo(): \PDO
    {
        return new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
    }
}
