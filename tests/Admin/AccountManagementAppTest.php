<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Auth;
use Delight\Auth\PasswordHash;
use Delight\Auth\Role;
use Delight\Auth\Status;
use Delight\Auth\UserManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Station0\Bootstrap;
use Station0\Service\LoginLinks;
use Station0\Service\MailerService;
use Station0\Service\Members;
use Station0\Service\PassStore;
use Station0\Service\PasswordReset;
use Station0\Service\RateLimiter;
use Station0\Service\UserPrefs;
use Station0\Service\UserRepository;
use Station0\Service\Visitor;
use Station0\Support\Events;
use Station0\Tests\Plugin\BootsApp;

/**
 * Users screen: the list shows, one account's screen edits, suspends,
 * restores and deletes; a suspended account is out everywhere at once; a
 * member deletes their own account on the site.
 */
final class AccountManagementAppTest extends TestCase
{
    use BootsApp;

    private const PASSWORD = 'old-secret-1';

    private \PDO $pdo;
    /** @var list<array> */
    private array $deleted = [];
    /** @var list<string> */
    private array $mails = [];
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
    private function app(?int $role = Role::ADMIN, ?\Closure $prepare = null): App
    {
        $app = $this->boot([], $role, null, function ($site) use ($prepare): void {
            $site->configure(['access' => ['mode' => 'public', 'loginPath' => '/login']]);
            if ($prepare !== null) {
                $prepare($site);
            }
        });
        $this->pdo = $this->container->get(\PDO::class);
        $this->container->set(Auth::class, new Auth($this->pdo, '127.0.0.1', null, false, 0));
        $this->signIn($role);
        $this->container->set(MailerService::class, new MailerService([], function (string $to): void {
            $this->mails[] = $to;
        }));
        $stmt = $this->pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (?, ?, ?, ?, 1, ?, 1700000000)');
        $hash = PasswordHash::from(self::PASSWORD);
        $stmt->execute([1, 'ed@example.com', $hash, 'ed', $role ?? Role::ADMIN]);
        $stmt->execute([2, 'boss@example.com', $hash, 'boss', Role::ADMIN]);
        $stmt->execute([3, 'writer@example.com', $hash, 'writer', Role::EDITOR]);
        $stmt->execute([4, 'reader@example.com', $hash, 'reader', Role::SUBSCRIBER]);
        $this->container->get(Events::class)->on('user.deleted', function (array $payload): void {
            $this->deleted[] = $payload;
        });
        return $app;
    }

    private function act(App $app, int $id, string $action, array $data = []): ResponseInterface
    {
        return $this->post($app, "/admin/users/{$id}/{$action}", $data, '/admin/users/new');
    }

    private function row(int $id): array
    {
        return $this->pdo->query("SELECT * FROM users WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    private function rowsOf(string $table, string $column, int $id): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM {$table} WHERE {$column} = {$id}")->fetchColumn();
    }

    /** Something in every table that knows the account. */
    private function traces(int $id, string $email): void
    {
        $c = $this->container;
        $c->get(PassStore::class)->create(PassStore::KIND_MEMBER, "user:{$id}", 3600, $id);
        $c->get(LoginLinks::class)->create($id);
        $c->get(UserPrefs::class)->set($id, 'theme', 'dark');
        $c->get(RateLimiter::class)->hit('member-login:email:' . $email, 5, 900);
        $this->pdo->exec("INSERT INTO users_resets (user, selector, token, expires) VALUES ({$id}, 'r{$id}', 't', 9999999999)");
        $this->pdo->exec("INSERT INTO users_remembered (user, selector, token, expires) VALUES ({$id}, 'm{$id}', 't', 9999999999)");
        $this->pdo->exec("INSERT INTO users_2fa (user_id, mechanism, seed, created_at) VALUES ({$id}, 1, 'x', 1)");
        $this->pdo->exec("INSERT INTO users_audit_log (user_id, event_at, event_type) VALUES ({$id}, 1, 'login')");
    }

    private function assertNoTraces(int $id): void
    {
        self::assertSame([], $this->row($id));
        foreach (['users_resets' => 'user', 'users_remembered' => 'user', 'users_2fa' => 'user_id', 'users_audit_log' => 'user_id',
                  'station0_passes' => 'user_id', 'station0_login_links' => 'user_id', 'station0_user_prefs' => 'user_id'] as $table => $column) {
            self::assertSame(0, $this->rowsOf($table, $column, $id), $table);
        }
    }

    // ── List ────────────────────────────────────────────────────────────────

    public function testListHasOneLinkPerAccountAndNoActions(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/users')->getBody();
        self::assertStringContainsString('href="/admin/users/3/edit"', $html);
        self::assertDoesNotMatchRegularExpression('#action="/admin/users/\d+/#', $html);
        self::assertStringNotContainsString('state=suspended', $html, 'no filter while nobody is suspended');

        $this->act($app, 3, 'suspend');
        $html = (string) $this->get($app, '/admin/users')->getBody();
        self::assertStringContainsString('>Suspended (1)</a>', $html);
        self::assertSame(1, substr_count($html, '<tr class="is-suspended">'));

        $html = (string) $this->get($app, '/admin/users?state=suspended')->getBody();
        self::assertStringContainsString('writer@example.com', $html);
        self::assertStringNotContainsString('boss@example.com', $html);
    }

    // ── Edit ────────────────────────────────────────────────────────────────

    public function testEditChangesNameEmailAndRole(): void
    {
        $app = $this->app();
        $this->traces(3, 'writer@example.com');
        $res = $this->act($app, 3, 'update', ['username' => 'jana', 'email' => 'jana@example.com', 'role' => 'chief-editor']);
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/users/3/edit?done=saved', $res->getHeaderLine('Location'));
        $row = $this->row(3);
        self::assertSame(['jana', 'jana@example.com', Role::SUPER_EDITOR], [$row['username'], $row['email'], (int) $row['roles_mask']]);
        self::assertSame(0, $this->rowsOf('users_resets', 'user', 3), 'links to the old address stop working');
        self::assertSame(0, $this->rowsOf('station0_login_links', 'user_id', 3));
        self::assertSame(1, $this->rowsOf('station0_passes', 'user_id', 3), 'sign-ins stay');
        self::assertSame('dark', $this->container->get(UserPrefs::class)->theme(3), 'preferences stay');
        self::assertStringContainsString('Changes to jana@example.com saved.', (string) $this->get($app, '/admin/users/3/edit?done=saved')->getBody());
    }

    public function testEditRefusesTakenOrInvalidValuesAndKeepsTheInput(): void
    {
        $app  = $this->app();
        $good = ['username' => 'writer', 'email' => 'writer@example.com', 'role' => 'editor'];
        foreach ([
            [['email' => 'BOSS@example.com'], 'Another account already uses this e-mail.'],
            [['email' => 'nope'], 'Please enter a valid e-mail address.'],
            [['username' => 'Boss'], 'Another account already uses this username.'],
            [['username' => ''], 'Username must not be empty.'],
            [['username' => str_repeat('x', 101)], 'The username can have at most 100 characters.'],
        ] as [$change, $message]) {
            $res = $this->act($app, 3, 'update', $change + $good);
            self::assertSame(422, $res->getStatusCode(), $message);
            $html = (string) $res->getBody();
            self::assertStringContainsString($message, $html);
            self::assertStringContainsString('value="' . (string) reset($change) . '"', $html);
        }
        self::assertSame(403, $this->act($app, 3, 'update', ['role' => 'nonsense'] + $good)->getStatusCode());
        self::assertSame('writer@example.com', $this->row(3)['email']);
        self::assertSame(404, $this->get($app, '/admin/users/99/edit')->getStatusCode());
    }

    public function testNobodyChangesTheirOwnRoleSuspendsOrDeletesThemselves(): void
    {
        $app = $this->app();
        $html = (string) $this->get($app, '/admin/users/1/edit')->getBody();
        foreach (['suspend', 'delete', 'reset-link', '2fa-reset'] as $action) {
            self::assertStringNotContainsString("/admin/users/1/{$action}\"", $html);
        }
        self::assertSame(422, $this->act($app, 1, 'suspend')->getStatusCode());
        self::assertSame(422, $this->act($app, 1, 'delete')->getStatusCode());
        self::assertSame(422, $this->act($app, 1, 'update', ['username' => 'ed', 'email' => 'ed@example.com', 'role' => 'editor'])->getStatusCode());
        // A disabled select posts no role: name and e-mail still change.
        self::assertSame(303, $this->act($app, 1, 'update', ['username' => 'eda', 'email' => 'ed@example.com'])->getStatusCode());
        self::assertSame(['eda', Role::ADMIN, Status::NORMAL], [$this->row(1)['username'], (int) $this->row(1)['roles_mask'], (int) $this->row(1)['status']]);
    }

    public function testTheLastAdminWhoCanSignInIsKept(): void
    {
        $app = $this->app();
        // User 1 (signed in) loses the role in the database only: 2 is the last admin.
        $this->pdo->exec('UPDATE users SET roles_mask = ' . Role::EDITOR . ' WHERE id = 1');
        $this->container->get(UserRepository::class);
        $_SESSION[UserManager::SESSION_FIELD_ROLES] = Role::ADMIN;
        self::assertSame(422, $this->act($app, 2, 'suspend')->getStatusCode());
        self::assertSame(422, $this->act($app, 2, 'delete')->getStatusCode());
        self::assertSame(422, $this->act($app, 2, 'update', ['username' => 'boss', 'email' => 'boss@example.com', 'role' => 'editor'])->getStatusCode());

        // A suspended admin does not count as one …
        $this->pdo->exec('UPDATE users SET roles_mask = ' . Role::ADMIN . ', status = ' . Status::SUSPENDED . ' WHERE id = 3');
        self::assertSame(422, $this->act($app, 2, 'suspend')->getStatusCode());
        // … and may be deleted.
        self::assertSame('/admin/users?deleted=1', $this->act($app, 3, 'delete')->getHeaderLine('Location'));
    }

    public function testChiefEditorDoesNotReachAdmins(): void
    {
        $app = $this->app(Role::SUPER_EDITOR);
        self::assertSame(403, $this->get($app, '/admin/users/2/edit')->getStatusCode());
        foreach (['suspend', 'restore', 'delete', 'update'] as $action) {
            self::assertSame(403, $this->act($app, 2, $action, ['username' => 'x', 'email' => 'x@example.com'])->getStatusCode(), $action);
        }
        self::assertSame(['boss', Status::NORMAL], [$this->row(2)['username'], (int) $this->row(2)['status']]);
        self::assertSame(403, $this->act($app, 3, 'update', ['username' => 'writer', 'email' => 'writer@example.com', 'role' => 'admin'])->getStatusCode());
        self::assertSame(303, $this->act($app, 3, 'suspend')->getStatusCode());
        // An editor has no Users screen at all.
        $app = $this->app(Role::EDITOR);
        self::assertSame(403, $this->post($app, '/admin/users/4/suspend', [], '/admin')->getStatusCode());
    }

    // ── Suspend ─────────────────────────────────────────────────────────────

    public function testSuspendingEndsEverythingAndRestoringBringsTheAccountBack(): void
    {
        $app = $this->app();
        $this->traces(3, 'writer@example.com');
        $res = $this->act($app, 3, 'suspend');
        self::assertSame('/admin/users/3/edit?done=suspended', $res->getHeaderLine('Location'));
        self::assertSame(Status::SUSPENDED, (int) $this->row(3)['status']);
        foreach (['users_resets' => 'user', 'users_remembered' => 'user', 'station0_passes' => 'user_id', 'station0_login_links' => 'user_id'] as $table => $column) {
            self::assertSame(0, $this->rowsOf($table, $column, 3), $table);
        }
        self::assertTrue($this->container->get(\Station0\Service\TwoFactor::class)->enabled(3), 'two-factor sign-in stays');
        self::assertTrue($this->log->hasInfoThatContains('Account suspended'));

        // No link for it meanwhile.
        $html = (string) $this->get($app, '/admin/users/3/edit')->getBody();
        self::assertStringContainsString('action="/admin/users/3/restore"', $html);
        self::assertStringNotContainsString('action="/admin/users/3/reset-link"', $html);
        self::assertSame(422, $this->act($app, 3, 'reset-link')->getStatusCode());
        self::assertSame([], $this->mails);

        self::assertSame(303, $this->act($app, 3, 'restore')->getStatusCode());
        self::assertSame(Status::NORMAL, (int) $this->row(3)['status']);
        self::assertTrue(PasswordHash::verify(self::PASSWORD, $this->row(3)['password']));
    }

    public function testASuspendedAccountIsAnsweredLikeAWrongPassword(): void
    {
        $app = $this->app(null);
        $login = fn (string $user, string $password): ResponseInterface
            => $this->post($app, '/admin/login', ['username' => $user, 'password' => $password], '/admin/login');
        $this->container->get(UserRepository::class)->setSuspended(3, true);

        foreach (['writer', 'writer@example.com'] as $name) {
            $res = $login($name, self::PASSWORD);
            self::assertSame(401, $res->getStatusCode());
            self::assertStringContainsString('Invalid login credentials.', (string) $res->getBody());
            self::assertArrayNotHasKey(UserManager::SESSION_FIELD_LOGGED_IN, $_SESSION);
        }
        // Not with a member password or a self-service reset either.
        self::assertNull($this->container->get(Members::class)->verify('writer@example.com', self::PASSWORD));
        $this->container->get(PasswordReset::class)->send('writer@example.com');
        self::assertSame([], $this->mails);
        self::assertTrue($this->log->hasInfoThatContains('suspended account; nothing sent'));

        $this->container->get(UserRepository::class)->setSuspended(3, false);
        self::assertSame(302, $login('writer', self::PASSWORD)->getStatusCode());
    }

    public function testSuspendedBetweenPasswordAndCodeIsNotSignedIn(): void
    {
        $this->app(null);
        $_SESSION[UserManager::SESSION_FIELD_AWAITING_2FA_UNTIL]   = time() + 300;
        $_SESSION[UserManager::SESSION_FIELD_AWAITING_2FA_USER_ID] = 3;
        $this->pdo->exec('UPDATE users SET status = ' . Status::SUSPENDED . ' WHERE id = 3');
        $twoFactor = $this->container->get(\Station0\Service\TwoFactor::class);
        try {
            (fn () => $this->finishSignIn($this->signInAuth(), 3))->call($twoFactor);
            self::fail('signed in');
        } catch (\Delight\Auth\NotLoggedInException) {
        }
        self::assertArrayNotHasKey(UserManager::SESSION_FIELD_LOGGED_IN, $_SESSION);
        self::assertNull($twoFactor->pendingUserId());
    }

    public function testARunningAdminSessionEndsWithTheNextRequest(): void
    {
        $this->app();
        $session = [
            UserManager::SESSION_FIELD_LOGGED_IN    => true,
            UserManager::SESSION_FIELD_USER_ID      => 3,
            UserManager::SESSION_FIELD_EMAIL        => 'writer@example.com',
            UserManager::SESSION_FIELD_ROLES        => Role::EDITOR,
            UserManager::SESSION_FIELD_FORCE_LOGOUT => 0,
            UserManager::SESSION_FIELD_LAST_RESYNC  => time(),
        ];
        // The app's own Auth (BootsApp replaces it), as the next request builds it.
        $next = function () use ($session): bool {
            $config = $this->site->config();
            $roles  = require dirname(__DIR__, 2) . '/config/roles.php';
            $c = Bootstrap::container($config, $roles, dirname(__DIR__, 2), Bootstrap::plugins($config, $this->container->get(\Monolog\Logger::class)));
            $_SESSION = $session;
            return $c->get(Auth::class)->isLoggedIn();
        };
        self::assertTrue($next());
        $this->container->get(UserRepository::class)->setSuspended(3, true);
        self::assertFalse($next(), 'not five minutes later');
    }

    // ── Delete ──────────────────────────────────────────────────────────────

    public function testAdminDeleteLeavesNothingBehindAndFiresTheEvent(): void
    {
        $app = $this->app();
        $this->traces(4, 'reader@example.com');
        $res = $this->act($app, 4, 'delete');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/users?deleted=1', $res->getHeaderLine('Location'));
        $this->assertNoTraces(4);
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM station0_throttle WHERE key LIKE '%reader@example.com%'")->fetchColumn());
        self::assertSame([[
            'event' => 'user.deleted', 'user_id' => 4, 'email' => 'reader@example.com', 'username' => 'reader', 'roles' => ['member'], 'by' => 'admin',
        ]], $this->deleted);
        foreach ($this->log->getRecords() as $record) {
            self::assertStringNotContainsString('reader@example.com', json_encode($record->toArray()) ?: '');
        }
    }

    public function testATaskGetsTheAddressButTheRunRecordDoesNotKeepIt(): void
    {
        $app = $this->app(Role::ADMIN, fn ($site) => $site->write('site/tasks/erase.php', <<<'PHP'
            <?php return ['label' => 'Erase', 'on' => ['user.deleted'], 'background' => false,
                'run' => function ($task): int {
                    file_put_contents($task->path('logs') . '/erased.txt', $task->event('email'));
                    return 0;
                }];
            PHP));
        $this->act($app, 4, 'delete');
        self::assertSame('reader@example.com', file_get_contents($this->site->config()['paths']['logs'] . '/erased.txt'));
        $runs = glob($this->site->config()['paths']['logs'] . '/tasks/runs/erase--*.json') ?: [];
        self::assertCount(1, $runs);
        $meta = (string) file_get_contents($runs[0]);
        self::assertStringContainsString('user.deleted', $meta);
        self::assertStringNotContainsString('reader', $meta);
    }

    // ── Member self-delete ──────────────────────────────────────────────────

    /** A request on the site with the member's pass cookie; POST takes the CSRF fields from the sign-in page. */
    private function site(App $app, string $method, string $path, array $data = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withCookieParams($this->pass !== '' ? [Visitor::COOKIE => $this->pass] : []);
        if ($method === 'POST') {
            $html = (string) $this->site($app, 'GET', '/login')->getBody();
            preg_match('/name="csrf_name" value="([^"]+)"/', $html, $name);
            preg_match('/name="csrf_value" value="([^"]+)"/', $html, $value);
            $request = $request->withParsedBody($data + ['csrf_name' => $name[1] ?? '', 'csrf_value' => $value[1] ?? '']);
        }
        return $app->handle($request);
    }

    private function memberIn(int $userId = 4, int $ago = 0): void
    {
        $made = $this->container->get(PassStore::class)->create(PassStore::KIND_MEMBER, "user:{$userId}", 86400, $userId, 'reader', ['email' => 'reader@example.com']);
        $this->pdo->exec('UPDATE station0_passes SET created = created - ' . $ago . ' WHERE id = ' . $made['pass']['id']);
        $this->pass = $made['token'];
    }

    public function testMemberDeletesTheirAccountWithThePassword(): void
    {
        $app = $this->app(null);
        $this->traces(4, 'reader@example.com');
        $this->memberIn(4, 3600);
        $page = (string) $this->site($app, 'GET', '/login')->getBody();
        self::assertStringContainsString('action="/login/delete"', $page);
        self::assertMatchesRegularExpression('#action="/login/delete".*type="password"#s', $page);

        $this->site($app, 'POST', '/login/delete', ['confirm' => '1', 'password' => 'wrong']);
        self::assertStringContainsString('Wrong password. The account was not deleted.', (string) $this->site($app, 'GET', '/login')->getBody());
        $this->site($app, 'POST', '/login/delete', ['password' => self::PASSWORD]);
        self::assertStringContainsString('Tick the box to confirm.', (string) $this->site($app, 'GET', '/login')->getBody());
        self::assertNotSame([], $this->row(4));

        $res = $this->site($app, 'POST', '/login/delete', ['confirm' => '1', 'password' => self::PASSWORD]);
        self::assertSame(303, $res->getStatusCode());
        self::assertStringContainsString('station0_pass=;', $res->getHeaderLine('Set-Cookie'));
        $this->assertNoTraces(4);
        self::assertSame(['self', 4], [$this->deleted[0]['by'], $this->deleted[0]['user_id']]);
        $this->pass = '';
        self::assertStringContainsString('Your account has been deleted.', (string) $this->site($app, 'GET', '/login')->getBody());
    }

    public function testAFreshSignInNeedsNoPassword(): void
    {
        $app = $this->app(null);
        $this->memberIn();
        self::assertDoesNotMatchRegularExpression('#action="/login/delete".*type="password"#s', (string) $this->site($app, 'GET', '/login')->getBody());
        $this->site($app, 'POST', '/login/delete', ['confirm' => '1']);
        self::assertSame([], $this->row(4));
    }

    public function testPasswordGuessesAreLimited(): void
    {
        $app = $this->app(null);
        $this->memberIn(4, 3600);
        for ($i = 0; $i < 5; $i++) {
            $this->site($app, 'POST', '/login/delete', ['confirm' => '1', 'password' => 'wrong']);
        }
        $this->site($app, 'POST', '/login/delete', ['confirm' => '1', 'password' => self::PASSWORD]);
        self::assertNotSame([], $this->row(4));
    }

    public function testStaffAndSignedOutVisitorsDeleteNothing(): void
    {
        $app = $this->app(null);
        $this->site($app, 'POST', '/login/delete', ['confirm' => '1']);
        self::assertStringContainsString('Sign in first.', (string) $this->site($app, 'GET', '/login')->getBody());
        $this->memberIn(3);
        self::assertStringNotContainsString('action="/login/delete"', (string) $this->site($app, 'GET', '/login')->getBody());
        $this->site($app, 'POST', '/login/delete', ['confirm' => '1']);
        self::assertNotSame([], $this->row(3));
        self::assertSame([], $this->deleted);
    }

    public function testAMemberPassFollowsTheNewAddress(): void
    {
        $this->app(null);
        $this->memberIn();
        $this->container->get(UserRepository::class)->update(4, 'reader', 'new@example.com');
        $visitor = $this->container->get(Visitor::class);
        $visitor->load([Visitor::COOKIE => $this->pass]);
        self::assertSame('new@example.com', $visitor->current()['email']);
    }
}
