<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Auth;
use Delight\Auth\PasswordHash;
use Delight\Auth\Role;
use Delight\Auth\UserManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Station0\Bootstrap;
use Station0\Service\Impersonation;
use Station0\Service\PassStore;
use Station0\Service\UserRepository;
use Station0\Service\Visitor;
use Station0\Tests\Plugin\BootsApp;

/**
 * "Sign in as" on the account screen: an admin continues as an editor (their
 * own session is switched) or as a member (a pass of the site), and back.
 */
final class ImpersonationAppTest extends TestCase
{
    use BootsApp;

    private \PDO $pdo;
    private string $pass = '';

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $this->site?->remove();
        unset($_SESSION);
    }

    /** Accounts: 1 = ed ($role), 2 = boss (admin), 3 = writer (editor), 4 = reader (member). */
    private function app(int $role = Role::ADMIN, array $config = []): App
    {
        $app = $this->boot([], $role, '<html><body class="x"><h1>{{ page.title }}</h1>{{ content|raw }}</body></html>', fn ($site) => $site->configure($config + ['access' => ['mode' => 'public', 'loginPath' => '/login']]));
        $this->pdo = $this->container->get(\PDO::class);
        $stmt = $this->pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered, last_login) VALUES (?, ?, ?, ?, 1, ?, 1700000000, 1700000001)');
        $hash = PasswordHash::from('old-secret-1');
        $stmt->execute([1, 'ed@example.com', $hash, 'ed', $role]);
        $stmt->execute([2, 'boss@example.com', $hash, 'boss', Role::ADMIN]);
        $stmt->execute([3, 'writer@example.com', $hash, 'writer', Role::EDITOR]);
        $stmt->execute([4, 'reader@example.com', $hash, 'reader', Role::SUBSCRIBER]);
        $this->container->set(Auth::class, Bootstrap::auth($this->pdo, '127.0.0.1'));
        $this->signIn($role);
        return $app;
    }

    /** The next PHP request: a new app and a new Auth over the same session. */
    private function next(): App
    {
        $session = $_SESSION;
        $app = $this->reboot();
        $_SESSION = $session;
        $this->pdo = $this->container->get(\PDO::class);
        $this->container->set(Auth::class, Bootstrap::auth($this->pdo, '127.0.0.1'));
        return $app;
    }

    private function send(App $app, string $method, string $path, array $data = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withCookieParams($this->pass !== '' ? [Visitor::COOKIE => $this->pass] : []);
        if ($method === 'POST') {
            $csrf = new \Station0\Support\CsrfToken($this->container->get(\Slim\Csrf\Guard::class));
            $request = $request->withParsedBody($data + [$csrf['nameKey'] => $csrf['name'], $csrf['valueKey'] => $csrf['value']]);
        }
        $response = $app->handle($request);
        if (preg_match('/station0_pass=([^;]*)/', $response->getHeaderLine('Set-Cookie'), $m)) {
            $this->pass = rawurldecode($m[1]);
        }
        return $response;
    }

    private function user(): ?int
    {
        return $_SESSION[UserManager::SESSION_FIELD_USER_ID] ?? null;
    }

    public function testAdminContinuesAsAnEditorAndBack(): void
    {
        $app = $this->app();
        self::assertStringContainsString('id="impersonate"', (string) $this->send($app, 'GET', '/admin/users/3/edit')->getBody());
        $res = $this->send($app, 'POST', '/admin/users/3/impersonate');
        self::assertSame([303, '/admin'], [$res->getStatusCode(), $res->getHeaderLine('Location')]);
        self::assertSame(3, $this->user());
        self::assertSame(1700000001, (int) $this->pdo->query('SELECT last_login FROM users WHERE id = 3')->fetchColumn());

        $html = (string) $this->send($this->next(), 'GET', '/admin')->getBody();
        self::assertStringContainsString('You are signed in as writer@example.com.', $html);
        self::assertStringContainsString('action="/admin/impersonation/stop"', $html);
        self::assertStringNotContainsString('href="/admin/profile"', $html);
        self::assertStringNotContainsString('data-nav="settings"', $html);

        $app = $this->next();
        $res = $this->send($app, 'POST', '/admin/impersonation/stop');
        self::assertSame('/admin/users/3/edit', $res->getHeaderLine('Location'));
        self::assertSame(1, $this->user());
        self::assertArrayNotHasKey(Impersonation::SESSION, $_SESSION);
        self::assertTrue($this->log->hasInfoThatContains('Back from another user'));
        self::assertStringNotContainsString('as-bar', (string) $this->send($this->next(), 'GET', '/admin')->getBody());
    }

    public function testTheAccountsSecretsAndOtherAccountsStayClosed(): void
    {
        $app = $this->app();
        $this->pdo->exec('UPDATE users SET roles_mask = ' . Role::SUPER_EDITOR . ' WHERE id = 3');
        $this->send($app, 'POST', '/admin/users/3/impersonate');
        $app = $this->next();
        foreach (['/admin/profile', '/admin/%70rofile', '/admin/users', '/admin/users/4/edit'] as $path) {
            self::assertSame(403, $this->send($app, 'GET', $path)->getStatusCode(), $path);
        }
        foreach (['/admin/profile/password', '/admin/profile/2fa/start', '/admin/users/4/delete', '/admin/users/4/impersonate'] as $path) {
            self::assertSame(403, $this->send($app, 'POST', $path)->getStatusCode(), $path);
        }
        self::assertSame(3, $this->user());
        // Signing in over it would keep the way back to the admin's account.
        $this->send($app, 'POST', '/admin/login', ['username' => 'reader', 'password' => 'old-secret-1']);
        self::assertSame(3, $this->user());
    }

    public function testThePolicyOfTwoFactorDoesNotStopTheAdmin(): void
    {
        $app = $this->app(Role::ADMIN, ['admin' => ['require2fa' => ['editor']]]);
        $_SESSION[Impersonation::SESSION] = ['id' => 1, 'email' => 'ed@example.com', 'force' => 0, 'remembered' => false, 'as' => 3];
        $_SESSION[UserManager::SESSION_FIELD_USER_ID] = 3;
        self::assertSame(200, $this->send($this->next(), 'GET', '/admin')->getStatusCode());
        unset($_SESSION[Impersonation::SESSION]);
        self::assertSame(303, $this->send($this->next(), 'GET', '/admin')->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function endings(): iterable
    {
        yield 'the admin is suspended'          => ['admin-suspended'];
        yield 'the admin is no admin any more'  => ['admin-demoted'];
        yield 'the admin is signed out by force' => ['admin-forced'];
        yield 'the account is suspended'        => ['account-suspended'];
        yield 'the account is deleted'          => ['account-deleted'];
    }

    /** @dataProvider endings */
    public function testTheSessionEndsWhenEitherSideLosesAccess(string $what): void
    {
        $app = $this->app();
        $this->send($app, 'POST', '/admin/users/3/impersonate');
        $users = $this->container->get(UserRepository::class);
        match ($what) {
            'admin-suspended'   => $users->setSuspended(1, true),
            'admin-demoted'     => $this->pdo->exec('UPDATE users SET roles_mask = ' . Role::EDITOR . ' WHERE id = 1'),
            'admin-forced'      => $this->pdo->exec('UPDATE users SET force_logout = force_logout + 1 WHERE id = 1'),
            'account-suspended' => $users->setSuspended(3, true),
            'account-deleted'   => $users->delete(3),
        };
        $res = $this->send($this->next(), 'GET', '/admin');
        self::assertSame('/admin/login', $res->getHeaderLine('Location'));
        self::assertNull($this->user());
        self::assertArrayNotHasKey(Impersonation::SESSION, $_SESSION);
    }

    public function testSigningOutEndsBoth(): void
    {
        $app = $this->app();
        $this->send($app, 'POST', '/admin/users/3/impersonate');
        $this->send($this->next(), 'POST', '/admin/logout');
        self::assertNull($this->user());
        self::assertArrayNotHasKey(Impersonation::SESSION, $_SESSION);
    }

    public function testWhoCannotBeSignedInAs(): void
    {
        $app = $this->app();
        $this->container->get(UserRepository::class)->setSuspended(4, true);
        foreach ([1, 2, 4] as $id) {
            self::assertStringNotContainsString('id="impersonate"', (string) $this->send($app, 'GET', "/admin/users/{$id}/edit")->getBody());
            self::assertSame(422, $this->send($app, 'POST', "/admin/users/{$id}/impersonate")->getStatusCode());
        }
        self::assertSame([1, ''], [$this->user(), $this->pass]);
    }

    public function testOnlyAdminsMay(): void
    {
        $app = $this->app(Role::SUPER_EDITOR);
        self::assertStringNotContainsString('id="impersonate"', (string) $this->send($app, 'GET', '/admin/users/3/edit')->getBody());
        self::assertSame(403, $this->send($app, 'POST', '/admin/users/3/impersonate')->getStatusCode());
        self::assertSame(1, $this->user());
    }

    public function testAdminSeesTheSiteAsAMemberForAnHour(): void
    {
        $app = $this->app();
        file_put_contents($this->site->dir . '/site/content/pages/about/page.txt', "Title: About\nStatus: draft\n---\nBody\n");
        $res = $this->send($app, 'POST', '/admin/users/4/impersonate');
        self::assertSame([303, '/'], [$res->getStatusCode(), $res->getHeaderLine('Location')]);
        self::assertStringNotContainsString('Expires', $res->getHeaderLine('Set-Cookie'));
        self::assertSame(1, $this->user(), 'the admin session stays');
        $pass = $this->container->get(PassStore::class)->findByToken($this->pass);
        self::assertSame([4, false, 3600], [$pass['userId'], $pass['persistent'], $pass['expires'] - $pass['created']]);

        $page = $this->send($this->next(), 'GET', '/');
        self::assertStringContainsString('id="station0-as-bar"', (string) $page->getBody());
        self::assertStringContainsString('You see the site as reader.', (string) $page->getBody());
        self::assertStringContainsString('no-store', $page->getHeaderLine('Cache-Control'));
        self::assertTrue($this->container->get(Visitor::class)->isOffice(), 'not counted as a visitor');
        // A draft is what the member gets, not the admin's preview.
        self::assertSame(404, $this->send($this->next(), 'GET', '/about')->getStatusCode());

        $res = $this->send($this->next(), 'POST', '/admin/impersonation/stop');
        self::assertSame('/admin/users/4/edit', $res->getHeaderLine('Location'));
        self::assertSame('', $this->pass);
        self::assertStringNotContainsString('station0-as-bar', (string) $this->send($this->next(), 'GET', '/')->getBody());
        self::assertSame(200, $this->send($this->next(), 'GET', '/about')->getStatusCode());
    }

    public function testAsAMemberTheAdminNeitherChangesThePasswordNorDeletes(): void
    {
        $app = $this->app();
        $hash = $this->pdo->query('SELECT password FROM users WHERE id = 4')->fetchColumn();
        $this->send($app, 'POST', '/admin/users/4/impersonate');
        $this->send($this->next(), 'POST', '/login/password', ['password' => 'something-new-1']);
        $html = (string) $this->send($this->next(), 'GET', '/login')->getBody();
        self::assertStringContainsString('Only they can change the password', $html);
        self::assertStringNotContainsString('action="/login/delete"', $html);
        $this->send($this->next(), 'POST', '/login/delete', ['confirm' => '1']);
        self::assertStringNotContainsString('action="/login/email"', $html);
        $this->send($this->next(), 'POST', '/login/email', ['email' => 'mine@example.com']);
        self::assertStringContainsString('Only they can change the password or address', (string) $this->send($this->next(), 'GET', '/login')->getBody());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM station0_email_changes')->fetchColumn());
        self::assertSame($hash, $this->pdo->query('SELECT password FROM users WHERE id = 4')->fetchColumn());
    }

    public function testTheMemberPassEndsWithTheAdminsAccess(): void
    {
        $app = $this->app();
        $this->send($app, 'POST', '/admin/users/4/impersonate');
        $token = $this->pass;
        $this->container->get(UserRepository::class)->setSuspended(1, true);
        self::assertStringNotContainsString('station0-as-bar', (string) $this->send($this->next(), 'GET', '/')->getBody());
        self::assertNull($this->container->get(PassStore::class)->findByToken($token));
    }

    public function testWithoutMemberSignInThereIsNoSiteToSee(): void
    {
        $app = $this->app(Role::ADMIN, ['access' => ['mode' => 'public']]);
        self::assertStringNotContainsString('id="impersonate"', (string) $this->send($app, 'GET', '/admin/users/4/edit')->getBody());
    }
}
