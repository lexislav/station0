<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Auth;
use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Station0\Controller\Admin\UserController;
use Station0\Service\AccountLinks;
use Station0\Service\MailerService;
use Station0\Service\PassStore;
use Station0\Tests\Plugin\BootsApp;

/**
 * An admin (or a chief editor, within their reach) mails another account a
 * password-reset link, a member a sign-in link, and a new account an
 * invitation instead of a password (`AccountLinks`, `UserController`).
 */
final class AccountLinksAppTest extends TestCase
{
    use BootsApp;

    /** @var list<array{to: string, subject: string, body: string}> */
    private array $mails = [];
    private \PDO $pdo;
    private bool $mailFails = false;

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $this->site?->remove();
        unset($_SESSION);
    }

    /**
     * Signed in as user 1 with $role; a real Delight Auth on the site's
     * database (accounts are created, reset tokens checked), mail captured.
     * Accounts: 1 = signed-in user, 2 = admin, 3 = editor, 4 = member.
     */
    private function app(int $role = Role::ADMIN, array $config = []): App
    {
        $app = $this->boot([], $role, null, $config === [] ? null : fn ($site) => $site->configure($config));
        $c = $this->container;
        $this->pdo = $c->get(\PDO::class);
        $c->set(Auth::class, new Auth($this->pdo, '127.0.0.1', null, false));
        $this->signIn($role);   // Auth's constructor started a fresh session
        $c->set(MailerService::class, new MailerService([], function (string $to, string $subject, string $body): void {
            if ($this->mailFails) {
                throw new \RuntimeException('SMTP down');
            }
            $this->mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        }));

        $stmt = $this->pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (?, ?, ?, ?, 1, ?, ?)');
        $hash = \Delight\Auth\PasswordHash::from('old-secret-1');
        $stmt->execute([1, 'ed@example.com', $hash, 'ed', $role, 1700000000]);
        $stmt->execute([2, 'boss@example.com', $hash, 'boss', Role::ADMIN, 1700000000]);
        $stmt->execute([3, 'writer@example.com', $hash, 'writer', Role::EDITOR, 1700000000]);
        $stmt->execute([4, 'reader@example.com', $hash, 'reader', Role::SUBSCRIBER, 1700000000]);
        return $app;
    }

    private function sendLink(App $app, int $id): ResponseInterface
    {
        return $this->post($app, "/admin/users/{$id}/reset-link", [], '/admin/users');
    }

    /** @return array{selector: string, token: string} from the last mail */
    private function linkFrom(string $path): array
    {
        $body = html_entity_decode(end($this->mails)['body']);
        self::assertSame(1, preg_match('#https?://[^/\s"]+' . preg_quote($path, '#') . '\?selector=([\w-]+)&token=([\w-]+)#', $body, $m), $body);
        return ['selector' => $m[1], 'token' => $m[2]];
    }

    private function passwordOf(int $id): string
    {
        return (string) $this->pdo->query("SELECT password FROM users WHERE id = {$id}")->fetchColumn();
    }

    public function testAdminSendsAResetLinkThatSetsANewPassword(): void
    {
        $app = $this->app();
        $list = (string) $this->get($app, '/admin/users/3/edit')->getBody();
        self::assertStringContainsString('/admin/users/3/reset-link', $list);
        self::assertStringContainsString('data-confirm="Send a password reset link to writer@example.com?"', $list);

        $res = $this->sendLink($app, 3);
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/users/3/edit?done=sent', $res->getHeaderLine('Location'));
        self::assertCount(1, $this->mails);
        self::assertSame('writer@example.com', $this->mails[0]['to']);
        self::assertSame('Set a new password – Station0', $this->mails[0]['subject']);
        self::assertStringContainsString('valid for 6 hours', $this->mails[0]['body']);
        self::assertStringContainsString('Link sent to writer@example.com.', (string) $this->get($app, '/admin/users/3/edit?done=sent')->getBody());

        $expires = (int) $this->pdo->query('SELECT expires FROM users_resets WHERE user = 3')->fetchColumn();
        self::assertEqualsWithDelta(time() + AccountLinks::RESET_TTL, $expires, 5);

        $link = $this->linkFrom('/admin/reset-password');
        $passes = $this->container->get(PassStore::class);
        $passes->create(PassStore::KIND_MEMBER, 'writer@example.com', 3600, 3);

        // The existing reset form accepts the link (signed out, like the recipient).
        $this->signIn(null);
        $form = $this->get($app, '/admin/reset-password?selector=' . $link['selector'] . '&token=' . $link['token']);
        self::assertSame(200, $form->getStatusCode());
        self::assertStringNotContainsString('class="error"', (string) $form->getBody());

        $res = $this->post($app, '/admin/reset-password', $link + ['password' => 'new-secret-2'], '/admin/reset-password?selector=' . $link['selector'] . '&token=' . $link['token']);
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('/admin/login?reset=1', $res->getHeaderLine('Location'));
        self::assertTrue(\Delight\Auth\PasswordHash::verify('new-secret-2', $this->passwordOf(3)));
        self::assertFalse(\Delight\Auth\PasswordHash::verify('old-secret-1', $this->passwordOf(3)), 'the old password stops working');
        self::assertSame([], $passes->active(), 'the account\'s visitor passes end with the reset');
        self::assertSame(1, (int) $this->pdo->query('SELECT force_logout FROM users WHERE id = 3')->fetchColumn(), 'other sessions end');

        // Single use.
        $again = $this->get($app, '/admin/reset-password?selector=' . $link['selector'] . '&token=' . $link['token']);
        self::assertStringContainsString('invalid or has expired', (string) $again->getBody());
    }

    public function testTheLogNamesSenderAndRecipientButNoToken(): void
    {
        $app = $this->app();
        $this->sendLink($app, 3);
        $link = $this->linkFrom('/admin/reset-password');
        self::assertTrue($this->log->hasInfoThatContains('Password reset link sent by an admin.'));
        foreach ($this->log->getRecords() as $record) {
            $json = json_encode($record->toArray()) ?: '';
            self::assertStringNotContainsString($link['token'], $json);
            if (str_contains($record->message, 'sent by an admin')) {
                self::assertSame('ed@example.com', $record->context['by']);
                self::assertSame('writer@example.com', $record->context['email']);
            }
        }
    }

    public function testChiefEditorCannotSendALinkToAnAdmin(): void
    {
        $app  = $this->app(Role::SUPER_EDITOR);
        self::assertSame(403, $this->get($app, '/admin/users/2/edit')->getStatusCode());
        self::assertStringContainsString('/admin/users/3/reset-link', (string) $this->get($app, '/admin/users/3/edit')->getBody());

        $res = $this->sendLink($app, 2);
        self::assertSame(403, $res->getStatusCode());
        self::assertStringContainsString('Only an administrator can send this account a link.', (string) $res->getBody());
        self::assertSame([], $this->mails);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM users_resets')->fetchColumn());

        self::assertSame(303, $this->sendLink($app, 3)->getStatusCode());
    }

    public function testEditorHasNoAccessToTheRoute(): void
    {
        $app = $this->app(Role::EDITOR);
        self::assertSame(403, $this->post($app, '/admin/users/3/reset-link', [], '/admin')->getStatusCode());
        self::assertSame([], $this->mails);
    }

    public function testRouteNeedsTheCsrfToken(): void
    {
        $app = $this->app();
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/users/3/reset-link')
            ->withParsedBody([]);
        $res = $app->handle($request);
        self::assertSame(400, $res->getStatusCode());
        self::assertSame([], $this->mails);
    }

    public function testMemberGetsASignInLinkOnTheSite(): void
    {
        $app  = $this->app(Role::ADMIN, ['access' => ['mode' => 'public', 'loginPath' => '/login']]);
        $list = (string) $this->get($app, '/admin/users/4/edit')->getBody();
        self::assertStringContainsString('data-confirm="Send a one-time sign-in link to reader@example.com?"', $list);

        self::assertSame(303, $this->sendLink($app, 4)->getStatusCode());
        self::assertSame('reader@example.com', $this->mails[0]['to']);
        self::assertStringContainsString('valid for 6 hours', $this->mails[0]['body']);
        $link = $this->linkFrom('/login/link');

        $this->signIn(null);
        $app = $this->reboot(null);
        $res = $this->get($app, '/login/link?selector=' . $link['selector'] . '&token=' . $link['token']);
        self::assertSame(303, $res->getStatusCode());
        self::assertNotSame('/login', $res->getHeaderLine('Location'));
        self::assertStringContainsString('station0_pass=', $res->getHeaderLine('Set-Cookie'), 'the member is signed in');
    }

    public function testMemberWithoutASignInPageGetsNoLink(): void
    {
        $app  = $this->app();
        $list = (string) $this->get($app, '/admin/users/4/edit')->getBody();
        self::assertStringNotContainsString('/admin/users/4/reset-link', $list);
        $res = $this->sendLink($app, 4);
        self::assertSame(422, $res->getStatusCode());
        self::assertSame([], $this->mails);
    }

    public function testRateLimitPerAccount(): void
    {
        $app = $this->app();
        for ($i = 0; $i < UserController::LINK_MAX; $i++) {
            self::assertSame(303, $this->sendLink($app, 3)->getStatusCode());
        }
        $res = $this->sendLink($app, 3);
        self::assertSame(429, $res->getStatusCode());
        self::assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'));
        self::assertCount(UserController::LINK_MAX, $this->mails);
        self::assertSame(303, $this->sendLink($app, 2)->getStatusCode(), 'other accounts are not affected');
    }

    public function testMailFailureIsShownAndTheLinkWithdrawn(): void
    {
        $app = $this->app();
        $this->mailFails = true;
        $res = $this->sendLink($app, 3);
        self::assertSame(502, $res->getStatusCode());
        self::assertStringContainsString('The e-mail to writer@example.com could not be sent.', (string) $res->getBody());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM users_resets')->fetchColumn());
        self::assertTrue($this->log->hasErrorThatContains('Account link e-mail failed: SMTP down'));
    }

    public function testInviteCreatesAnAccountThatOpensOnlyWithTheLink(): void
    {
        $app  = $this->app();
        $form = (string) $this->get($app, '/admin/users/new')->getBody();
        self::assertStringContainsString('name="invite" value="1"', $form);
        self::assertMatchesRegularExpression('#<script nonce="[^"]+">#', $form);

        $res = $this->post($app, '/admin/users',
            ['username' => 'newbie', 'email' => 'new@example.com', 'role' => 'editor', 'invite' => '1'], '/admin/users/new');
        self::assertSame(303, $res->getStatusCode());
        $id = (int) $this->pdo->query("SELECT id FROM users WHERE email = 'new@example.com'")->fetchColumn();
        self::assertSame('/admin/users?invited=' . $id, $res->getHeaderLine('Location'));
        self::assertStringContainsString('The invitation was sent to new@example.com.', (string) $this->get($app, $res->getHeaderLine('Location'))->getBody());

        self::assertSame('Your account – Station0', $this->mails[0]['subject']);
        self::assertStringContainsString('valid for 72 hours', $this->mails[0]['body']);
        $expires = (int) $this->pdo->query("SELECT expires FROM users_resets WHERE user = {$id}")->fetchColumn();
        self::assertEqualsWithDelta(time() + AccountLinks::INVITE_TTL, $expires, 5);
        $body = html_entity_decode($this->mails[0]['body']);
        self::assertStringContainsString('&invite=1', $body);
        $link = $this->linkFrom('/admin/reset-password');

        // Nobody knows the password it was created with.
        self::assertNotSame('', $this->passwordOf($id));

        $this->signIn(null);
        $page = (string) $this->get($app, '/admin/reset-password?selector=' . $link['selector'] . '&token=' . $link['token'] . '&invite=1')->getBody();
        self::assertStringContainsString('Choose your password', $page);
        self::assertStringContainsString('name="invite" value="1"', $page);

        $res = $this->post($app, '/admin/reset-password', $link + ['password' => 'chosen-pass-1', 'invite' => '1'],
            '/admin/reset-password?selector=' . $link['selector'] . '&token=' . $link['token'] . '&invite=1');
        self::assertSame(302, $res->getStatusCode());
        self::assertTrue(\Delight\Auth\PasswordHash::verify('chosen-pass-1', $this->passwordOf($id)));
    }

    public function testInviteForAMemberNeedsTheSignInPage(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/users',
            ['username' => 'm', 'email' => 'm@example.com', 'role' => 'member', 'invite' => '1'], '/admin/users/new');
        self::assertSame(422, $res->getStatusCode());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE email = 'm@example.com'")->fetchColumn());

        $app = $this->app(Role::ADMIN, ['access' => ['mode' => 'public', 'loginPath' => '/login']]);
        $this->mails = [];
        $res = $this->post($app, '/admin/users',
            ['username' => 'm', 'email' => 'm@example.com', 'role' => 'member', 'invite' => '1'], '/admin/users/new');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('Your account – ' . $this->site->config()['name'], $this->mails[0]['subject']);
        self::assertStringContainsString('valid for 72 hours', $this->mails[0]['body']);
        $this->linkFrom('/login/link');
    }

    public function testInviteMailFailureKeepsTheAccountAndSaysSo(): void
    {
        $app = $this->app();
        $this->mailFails = true;
        $res = $this->post($app, '/admin/users',
            ['username' => 'newbie', 'email' => 'new@example.com', 'role' => 'editor', 'invite' => '1'], '/admin/users/new');
        self::assertSame(303, $res->getStatusCode());
        self::assertStringContainsString('done=invite_failed', $res->getHeaderLine('Location'));
        $page = (string) $this->get($app, $res->getHeaderLine('Location'))->getBody();
        self::assertStringContainsString('the invitation to new@example.com could not be sent', $page);
    }

    public function testCreatingWithAPasswordStillWorks(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/users',
            ['username' => 'pw', 'email' => 'pw@example.com', 'role' => 'editor', 'password' => 'typed-pass-1'], '/admin/users/new');
        self::assertSame(302, $res->getStatusCode());
        self::assertSame([], $this->mails);
        $id = (int) $this->pdo->query("SELECT id FROM users WHERE email = 'pw@example.com'")->fetchColumn();
        self::assertTrue(\Delight\Auth\PasswordHash::verify('typed-pass-1', $this->passwordOf($id)));
    }

    public function testLogTransportWritesMailToTheLogDirectory(): void
    {
        $app = $this->boot([], Role::ADMIN, null, fn ($site) => $site->configure(['mail' => ['from' => 'site@example.com', 'transport' => 'log']]));
        $this->container->get(MailerService::class)->send('x@example.com', 'Hello', '<p>Body</p>');
        $log = (string) file_get_contents($this->site->config()['paths']['logs'] . '/mail.log');
        self::assertStringContainsString("To: x@example.com\nSubject: Hello\n\n<p>Body</p>", $log);
    }
}
