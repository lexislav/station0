<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Auth;
use Delight\Auth\PasswordHash;
use Delight\Auth\Role;
use Delight\Auth\UserManager;
use Delight\Otp\Otp;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Station0\Bootstrap;
use Station0\Service\MailerService;
use Station0\Service\UserRepository;
use Station0\Service\RateLimiter;
use Station0\Support\SecretBox;
use Station0\Tests\Plugin\BootsApp;

/**
 * Two-factor sign-in end to end on a real Delight Auth: setup on the
 * profile, the code step after the password, recovery codes, the policy
 * `admin.require2fa`, an admin's reset, the public member sign-in.
 */
final class TwoFactorAppTest extends TestCase
{
    use BootsApp;

    private \PDO $pdo;

    /** @var list<array{to: string, subject: string, body: string}> */
    private array $mails = [];

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $this->site?->remove();
        unset($_SESSION);
    }

    /**
     * Signed in as user 1 with $role (null = signed out). Accounts: 1 = ed
     * ($role), 2 = boss (admin), 3 = writer (editor), 4 = reader (member).
     * Password of all: old-secret-1.
     */
    private function app(?int $role = Role::ADMIN, array $config = []): App
    {
        $app = $this->boot([], $role, null, $config === [] ? null : fn ($site) => $site->configure($config));
        $this->pdo = $this->container->get(\PDO::class);
        $this->container->set(Auth::class, new Auth($this->pdo, '127.0.0.1', null, false));
        $this->signIn($role);   // Auth's constructor started a fresh session
        $this->mails = [];
        $this->container->set(MailerService::class, new MailerService([], function (string $to, string $subject, string $body): void {
            $this->mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        }));

        $stmt = $this->pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (?, ?, ?, ?, 1, ?, ?)');
        $hash = PasswordHash::from('old-secret-1');
        $stmt->execute([1, 'ed@example.com', $hash, 'ed', $role ?? Role::ADMIN, 1700000000]);
        $stmt->execute([2, 'boss@example.com', $hash, 'boss', Role::ADMIN, 1700000000]);
        $stmt->execute([3, 'writer@example.com', $hash, 'writer', Role::EDITOR, 1700000000]);
        $stmt->execute([4, 'reader@example.com', $hash, 'reader', Role::SUBSCRIBER, 1700000000]);
        return $app;
    }

    /** The account's TOTP secret, decrypted with the site's key ('' = none). */
    private function seedOf(int $userId, bool $pending = false): string
    {
        $stored = $this->storedSeed($userId, $pending);
        if ($stored === '' || !SecretBox::isSealed($stored)) {
            return $stored;
        }
        return (string) Bootstrap::twoFactorBox($this->site->config())?->open($stored);
    }

    /** The seed column as stored. */
    private function storedSeed(int $userId, bool $pending = false): string
    {
        $stmt = $this->pdo->prepare('SELECT seed FROM users_2fa WHERE user_id = ? AND expires_at IS ' . ($pending ? 'NOT ' : '') . 'NULL');
        $stmt->execute([$userId]);
        return (string) $stmt->fetchColumn();
    }

    private function enabled(int $userId): bool
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM users_2fa WHERE user_id = {$userId} AND expires_at IS NULL")->fetchColumn() > 0;
    }

    /** Set up 2FA for the signed-in user 1 through the profile; returns [secret, recovery codes]. */
    private function enrol(App $app): array
    {
        $res = $this->post($app, '/admin/profile/2fa/start', [], '/admin/profile');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/profile#two-factor', $res->getHeaderLine('Location'));
        $secret = $this->seedOf(1, true);
        self::assertNotSame('', $secret);

        $html = (string) $this->post($app, '/admin/profile/2fa/confirm', ['current_password' => 'old-secret-1', 'code' => Otp::generateTotp($secret)], '/admin/profile')->getBody();
        preg_match_all('#<li><code>([A-Z2-7]{4}(?:-[A-Z2-7]{4}){3})</code></li>#', $html, $m);
        self::assertCount(6, $m[1], $html);
        return [$secret, $m[1]];
    }

    /** A fresh signed-out request cycle: the session holds nothing. */
    private function signedOut(): void
    {
        $_SESSION = [];
    }

    private function login(App $app, string $user = 'ed', string $password = 'old-secret-1'): ResponseInterface
    {
        return $this->post($app, '/admin/login', ['username' => $user, 'password' => $password], '/admin/login');
    }

    private function code(App $app, string $code): ResponseInterface
    {
        return $this->post($app, '/admin/login/2fa', ['code' => $code], '/admin/login/2fa');
    }

    private function signedInUser(): ?int
    {
        return !empty($_SESSION[UserManager::SESSION_FIELD_LOGGED_IN]) ? (int) $_SESSION[UserManager::SESSION_FIELD_USER_ID] : null;
    }

    /**
     * A code user 1 has not signed in with yet. Asks the denylist instead of
     * working out the used codes again: "the current code" is another one
     * once a 30 s step has passed in the middle of a test. One step ahead
     * comes before one step back, which expires at the next step.
     */
    private function freshCode(string $secret): string
    {
        $used = $this->pdo->prepare('SELECT COUNT(*) FROM users_otps WHERE user_id = 1 AND selector = ?');
        foreach ([0, 30, -30] as $shift) {
            $code = Otp::generateTotp($secret, time() + $shift);
            $used->execute([substr(sha1('1#' . $code), 0, 24)]);   // TwoFactor::selector()
            if ((int) $used->fetchColumn() === 0) {
                return $code;
            }
        }
        self::fail('no unused code in the window');
    }

    public function testSetupShowsAQrCodeAndConfirmsWithACode(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/profile')->getBody();
        self::assertStringContainsString('id="two-factor"', $html);
        self::assertStringContainsString('action="/admin/profile/2fa/start"', $html);

        $this->post($app, '/admin/profile/2fa/start', [], '/admin/profile');
        $html   = (string) $this->get($app, '/admin/profile')->getBody();
        $secret = $this->seedOf(1, true);
        self::assertStringContainsString('<svg role="img" class="qr-code"', $html, 'QR code rendered inline');
        self::assertStringContainsString(implode(' ', str_split($secret, 4)), $html, 'secret for manual entry');
        self::assertStringNotContainsString('otpauth://', $html, 'the key URI is only in the QR code');

        // Starting again keeps the secret in progress (Delight throttles new ones).
        $this->post($app, '/admin/profile/2fa/start', [], '/admin/profile');
        self::assertSame($secret, $this->seedOf(1, true));

        // A right code is not enough: the password too (a stolen session must not lock the owner out).
        foreach ([[], ['current_password' => 'wrong-password']] as $password) {
            $res = $this->post($app, '/admin/profile/2fa/confirm', $password + ['code' => Otp::generateTotp($secret)], '/admin/profile');
            self::assertSame(422, $res->getStatusCode());
            self::assertStringContainsString('The current password is not correct.', (string) $res->getBody());
            self::assertFalse($this->enabled(1));
        }
        self::assertSame($secret, $this->seedOf(1, true), 'the setup is still in progress');
        self::assertStringContainsString('id="tf-confirm-password"', (string) $this->get($app, '/admin/profile')->getBody());

        $wrong = $this->post($app, '/admin/profile/2fa/confirm', ['current_password' => 'old-secret-1', 'code' => Otp::generateTotp($secret, time() - 120)], '/admin/profile');
        self::assertSame(422, $wrong->getStatusCode());
        self::assertStringContainsString('The code is not correct', (string) $wrong->getBody());
        self::assertFalse($this->enabled(1));

        $res  = $this->post($app, '/admin/profile/2fa/confirm', ['current_password' => 'old-secret-1', 'code' => Otp::generateTotp($secret)], '/admin/profile');
        $html = (string) $res->getBody();
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('private, no-store', $res->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('Save your recovery codes now.', $html);
        self::assertSame(6, preg_match_all('#<li><code>[A-Z2-7-]{19}</code></li>#', $html));
        self::assertTrue($this->enabled(1));

        $html = (string) $this->get($app, '/admin/profile')->getBody();
        self::assertStringContainsString('Recovery codes left: 6.', $html);
        self::assertStringNotContainsString('<li><code>', $html, 'recovery codes are shown once');
        self::assertStringContainsString('action="/admin/profile/2fa/disable"', $html);
    }

    public function testCancelDropsTheSetupInProgress(): void
    {
        $app = $this->app();
        $this->post($app, '/admin/profile/2fa/start', [], '/admin/profile');
        self::assertNotSame('', $this->seedOf(1, true));
        $this->post($app, '/admin/profile/2fa/cancel', [], '/admin/profile');
        self::assertSame('', $this->seedOf(1, true));
        self::assertStringContainsString('action="/admin/profile/2fa/start"', (string) $this->get($app, '/admin/profile')->getBody());
    }

    public function testSignInAsksForTheCodeAfterThePassword(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $this->signedOut();

        $res = $this->login($app);
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/login/2fa', $res->getHeaderLine('Location'));
        self::assertNull($this->signedInUser(), 'not signed in after the password alone');

        // The admin stays closed while the code is pending.
        self::assertSame('/admin/login', $this->get($app, '/admin/pages')->getHeaderLine('Location'));

        $form = (string) $this->get($app, '/admin/login/2fa')->getBody();
        self::assertStringContainsString('autocomplete="one-time-code"', $form);

        $wrong = $this->code($app, Otp::generateTotp($secret, time() - 300));
        self::assertSame(422, $wrong->getStatusCode());
        self::assertStringContainsString('not correct or was already used', (string) $wrong->getBody());
        self::assertNull($this->signedInUser());

        $code = Otp::generateTotp($secret);
        $ok   = $this->code($app, $code);
        self::assertSame(302, $ok->getStatusCode());
        self::assertSame('/admin', $ok->getHeaderLine('Location'));
        self::assertSame(1, $this->signedInUser());

        // The same code does not sign in a second time.
        $this->signedOut();
        $this->login($app);
        self::assertSame(422, $this->code($app, $code)->getStatusCode());
        self::assertNull($this->signedInUser());
    }

    public function testCodesTwoStepsOldAreRefused(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $this->signedOut();
        $this->login($app);
        self::assertSame(422, $this->code($app, Otp::generateTotp($secret, time() - 60))->getStatusCode(), 'Delight alone would take ±2 steps');
        self::assertSame(302, $this->code($app, Otp::generateTotp($secret, time() - 30))->getStatusCode(), 'one step back is fine');
    }

    public function testRecoveryCodeSignsInOnce(): void
    {
        $app = $this->app();
        [, $codes] = $this->enrol($app);
        $this->signedOut();

        $this->login($app);
        $ok = $this->code($app, strtolower($codes[0]));
        self::assertSame(302, $ok->getStatusCode());
        self::assertSame('/admin/profile?saved=recovery#two-factor', $ok->getHeaderLine('Location'));
        self::assertSame(1, $this->signedInUser());
        self::assertStringContainsString('You signed in with a recovery code. Recovery codes left: 5.', (string) $this->get($app, '/admin/profile?saved=recovery')->getBody());

        $this->signedOut();
        $this->login($app);
        self::assertSame(422, $this->code($app, $codes[0])->getStatusCode());
        self::assertNull($this->signedInUser());
    }

    public function testCodeAttemptsAreLimited(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $this->signedOut();
        $this->login($app);
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(422, $this->code($app, '000000' === Otp::generateTotp($secret) ? '111111' : '000000')->getStatusCode());
        }
        $res = $this->code($app, Otp::generateTotp($secret));
        self::assertSame(429, $res->getStatusCode(), 'even the right code waits');
        self::assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'));
        self::assertNull($this->signedInUser());
    }

    public function testCodeStepWithoutAPasswordGoesBackToTheLogin(): void
    {
        $app = $this->app(null);
        self::assertSame('/admin/login', $this->get($app, '/admin/login/2fa')->getHeaderLine('Location'));
        $res = $this->post($app, '/admin/login/2fa', ['code' => '123456'], '/admin/login');
        self::assertSame('/admin/login', $res->getHeaderLine('Location'));
    }

    public function testEnablingEndsOtherSessionsAndRememberCookies(): void
    {
        $app = $this->app();
        // A "remember me" sign-in from before 2FA, on another device.
        $this->pdo->prepare('INSERT INTO users_remembered ("user", selector, token, expires) VALUES (1, ?, ?, ?)')
            ->execute(['oldselector', password_hash('x', PASSWORD_DEFAULT), time() + 86400]);
        $this->enrol($app);
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM users_remembered WHERE selector = 'oldselector'")->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query('SELECT force_logout FROM users WHERE id = 1')->fetchColumn());
    }

    public function testRememberMeIsOnlyIssuedAfterTheCode(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $this->signedOut();
        $this->pdo->exec('DELETE FROM users_remembered');

        $this->login($app);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM users_remembered')->fetchColumn(), 'no cookie for the password alone');
        $res = $this->code($app, Otp::generateTotp($secret));
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(1, $this->signedInUser());
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM users_remembered WHERE "user" = 1')->fetchColumn());
    }

    /** "Remember me" is a convenience: when Delight's cookie can't be made, the sign-in still finishes. */
    public function testSignInFinishesWhenTheRememberCookieFails(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $this->signedOut();
        $this->login($app);
        $this->pdo->exec('DROP TABLE users_remembered');   // createRememberDirective() throws
        $res = $this->code($app, Otp::generateTotp($secret));
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(1, $this->signedInUser());
        self::assertTrue($this->log->hasWarningThatContains('no "remember me" cookie'));
    }

    public function testDisableNeedsPasswordAndCode(): void
    {
        $app = $this->app();
        [$secret, $codes] = $this->enrol($app);

        $res = $this->post($app, '/admin/profile/2fa/disable', ['current_password' => 'nope', 'code' => Otp::generateTotp($secret)], '/admin/profile');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('The current password is not correct.', (string) $res->getBody());

        $res = $this->post($app, '/admin/profile/2fa/disable', ['current_password' => 'old-secret-1', 'code' => '12'], '/admin/profile');
        self::assertSame(422, $res->getStatusCode());
        self::assertTrue($this->enabled(1));

        $res = $this->post($app, '/admin/profile/2fa/disable', ['current_password' => 'old-secret-1', 'code' => $codes[1]], '/admin/profile');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/profile?saved=2fa-off#two-factor', $res->getHeaderLine('Location'));
        self::assertFalse($this->enabled(1));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM users_otps WHERE user_id = 1')->fetchColumn(), 'recovery codes are gone too');
        self::assertTrue($this->log->hasWarningThatContains('Two-factor sign-in turned off'));

        $this->signedOut();
        self::assertSame(302, $this->login($app)->getStatusCode(), 'password alone again');
        self::assertSame(1, $this->signedInUser());
    }

    public function testPasswordResetKeepsTwoFactor(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $this->signedOut();

        $auth = $this->container->get(Auth::class);
        $link = [];
        $auth->forgotPassword('ed@example.com', function ($selector, $token) use (&$link) {
            $link = ['selector' => $selector, 'token' => $token];
        });
        $form = '/admin/reset-password?selector=' . $link['selector'] . '&token=' . $link['token'];
        self::assertSame(302, $this->post($app, '/admin/reset-password', $link + ['password' => 'new-secret-2'], $form)->getStatusCode());
        self::assertTrue($this->enabled(1));

        self::assertSame('/admin/login/2fa', $this->login($app, 'ed', 'new-secret-2')->getHeaderLine('Location'));
        self::assertNull($this->signedInUser());
        $this->code($app, Otp::generateTotp($secret));
        self::assertSame(1, $this->signedInUser());
    }

    public function testPolicySendsAccountsToTheSetup(): void
    {
        $app = $this->app(Role::ADMIN, ['admin' => ['require2fa' => ['chief-editor']]]);
        $res = $this->get($app, '/admin/pages');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/profile?2fa=required#two-factor', $res->getHeaderLine('Location'));
        $profile = (string) $this->get($app, '/admin/profile?2fa=required')->getBody();
        self::assertStringContainsString('This site requires two-factor sign-in for your account.', $profile);

        [$secret, $codes] = $this->enrol($app);
        self::assertSame(200, $this->get($app, '/admin/pages')->getStatusCode());

        $res = $this->post($app, '/admin/profile/2fa/disable', ['current_password' => 'old-secret-1', 'code' => $codes[0]], '/admin/profile');
        self::assertSame(422, $res->getStatusCode(), 'the policy keeps it on');
        self::assertTrue($this->enabled(1));
    }

    public function testPolicyLeavesOtherRolesAlone(): void
    {
        $app = $this->app(Role::EDITOR, ['admin' => ['require2fa' => ['admin']]]);
        self::assertSame(200, $this->get($app, '/admin/pages')->getStatusCode());
    }

    public function testAdminResetsAnotherAccount(): void
    {
        $app = $this->app();
        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (?, 1, ?, ?, NULL)')
            ->execute([3, Otp::createSecret(), time()]);
        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (?, 1, ?, ?, NULL)')
            ->execute([1, Otp::createSecret(), time()]);

        $list = (string) $this->get($app, '/admin/users')->getBody();
        self::assertStringContainsString('action="/admin/users/3/2fa-reset"', $list);
        self::assertStringNotContainsString('action="/admin/users/1/2fa-reset"', $list, 'not for oneself');
        self::assertStringNotContainsString('action="/admin/users/2/2fa-reset"', $list, 'only accounts with 2FA on');

        $res = $this->post($app, '/admin/users/3/2fa-reset', [], '/admin/users');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/users?reset2fa=3', $res->getHeaderLine('Location'));
        self::assertFalse($this->enabled(3));
        self::assertTrue($this->log->hasWarningThatContains('Two-factor sign-in turned off'));
        self::assertStringContainsString('Two-factor sign-in turned off for writer@example.com.', (string) $this->get($app, '/admin/users?reset2fa=3')->getBody());

        self::assertSame(422, $this->post($app, '/admin/users/1/2fa-reset', [], '/admin/users')->getStatusCode());
        self::assertTrue($this->enabled(1));
    }

    public function testChiefEditorCannotResetAnAdmin(): void
    {
        $app = $this->app(Role::SUPER_EDITOR);   // chief-editor in config/roles.php
        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (2, 1, ?, ?, NULL)')
            ->execute([Otp::createSecret(), time()]);
        self::assertSame(403, $this->post($app, '/admin/users/2/2fa-reset', [], '/admin/users')->getStatusCode());
        self::assertTrue($this->enabled(2));
        self::assertStringNotContainsString('/admin/users/2/2fa-reset', (string) $this->get($app, '/admin/users')->getBody());
    }

    public function testStaffWithTwoFactorCannotUseThePublicMemberSignIn(): void
    {
        $app = $this->app(Role::ADMIN, ['access' => ['mode' => 'public', 'loginPath' => '/login']]);
        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (2, 1, ?, ?, NULL)')
            ->execute([Otp::createSecret(), time()]);
        $this->signedOut();

        $res = $this->post($app, '/login', ['email' => 'boss@example.com', 'password' => 'old-secret-1'], '/login');
        self::assertSame(303, $res->getStatusCode());
        $page = (string) $this->get($app, '/login')->getBody();
        self::assertStringContainsString('This account uses two-factor sign-in.', $page);
        self::assertSame([], $this->container->get(\Station0\Service\PassStore::class)->active(), 'no visitor pass');

        // An account without 2FA signs in as before.
        $this->post($app, '/login', ['email' => 'writer@example.com', 'password' => 'old-secret-1'], '/login');
        self::assertCount(1, $this->container->get(\Station0\Service\PassStore::class)->active());
    }

    public function testConsoleResetsTwoFactor(): void
    {
        $this->app();
        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (3, 1, ?, ?, NULL)')
            ->execute([Otp::createSecret(), time()]);
        $root = dirname(__DIR__, 2);
        $cmd  = 'cd ' . escapeshellarg($this->site->dir) . ' && SITE_PATH=' . escapeshellarg($this->site->dir . '/site')
            . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/console') . ' user:2fa-reset writer 2>&1';
        exec($cmd, $out, $exit);
        self::assertSame(0, $exit, implode("\n", $out));
        self::assertStringContainsString('writer@example.com', implode("\n", $out));
        self::assertFalse($this->enabled(3));
    }

    // --- 0.42: secret at rest -------------------------------------------

    public function testSecretIsStoredEncrypted(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $stored = $this->storedSeed(1);
        self::assertStringStartsWith('s0e1:', $stored);
        self::assertStringNotContainsString($secret, $stored);
        $key = $this->site->dir . '/writable/2fa.key';
        self::assertFileExists($key, 'key generated next to thumbs.key');
        self::assertSame('0600', substr(sprintf('%o', fileperms($key)), -4));

        // The setup in progress is sealed too.
        $this->post($app, '/admin/profile/2fa/disable', ['current_password' => 'old-secret-1', 'code' => $this->freshCode($secret)], '/admin/profile');
        $this->post($app, '/admin/profile/2fa/start', [], '/admin/profile');
        self::assertStringStartsWith('s0e1:', $this->storedSeed(1, true));
    }

    public function testPlainSecretsFromBeforeAreSealedAndKeepWorking(): void
    {
        $app    = $this->app();
        $secret = Otp::createSecret();
        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (1, 1, ?, ?, NULL)')
            ->execute([$secret, time()]);
        self::assertSame($secret, $this->storedSeed(1));

        $this->container->get(\Station0\Service\TwoFactor::class);   // built per request: seals what is plain
        self::assertStringStartsWith('s0e1:', $this->storedSeed(1));
        self::assertTrue($this->log->hasInfoThatContains('Two-factor secrets encrypted'));

        $this->signedOut();
        $this->login($app);
        self::assertSame(302, $this->code($app, Otp::generateTotp($secret))->getStatusCode());
        self::assertSame(1, $this->signedInUser());
    }

    public function testEnvKeyWinsAndALostKeyLeavesRecoveryCodes(): void
    {
        putenv('TWO_FACTOR_KEY=' . str_repeat('ab', 32));
        try {
            $app = $this->app();
            [$secret, $codes] = $this->enrol($app);
            self::assertFileDoesNotExist($this->site->dir . '/writable/2fa.key', 'env key used, no file');
        } finally {
            putenv('TWO_FACTOR_KEY');
        }
        // Without the env key the file key is another key: the seed cannot be opened.
        $app = $this->reboot(null);
        $this->pdo = $this->container->get(\PDO::class);
        $this->container->set(Auth::class, new Auth($this->pdo, '127.0.0.1', null, false));
        $this->signedOut();

        $this->login($app);
        self::assertSame(422, $this->code($app, Otp::generateTotp($secret))->getStatusCode());
        self::assertTrue($this->log->hasErrorThatContains('Two-factor secret cannot be decrypted'));
        self::assertSame(302, $this->code($app, $codes[0])->getStatusCode(), 'a recovery code still signs in');
        self::assertSame(1, $this->signedInUser());
    }

    // --- 0.42: new recovery codes ----------------------------------------

    public function testNewRecoveryCodesNeedPasswordAndCode(): void
    {
        $app = $this->app();
        [$secret, $old] = $this->enrol($app);
        $this->mails = [];
        $html = (string) $this->get($app, '/admin/profile')->getBody();
        self::assertStringContainsString('action="/admin/profile/2fa/recovery"', $html);

        $res = $this->post($app, '/admin/profile/2fa/recovery', ['current_password' => 'nope', 'code' => Otp::generateTotp($secret)], '/admin/profile');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('The current password is not correct.', (string) $res->getBody());
        $res = $this->post($app, '/admin/profile/2fa/recovery', ['current_password' => 'old-secret-1', 'code' => '123'], '/admin/profile');
        self::assertSame(422, $res->getStatusCode());

        $res  = $this->post($app, '/admin/profile/2fa/recovery', ['current_password' => 'old-secret-1', 'code' => Otp::generateTotp($secret)], '/admin/profile');
        $html = (string) $res->getBody();
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('private, no-store', $res->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('New recovery codes are ready', $html);
        preg_match_all('#<li><code>([A-Z2-7]{4}(?:-[A-Z2-7]{4}){3})</code></li>#', $html, $m);
        self::assertCount(6, $m[1]);
        self::assertSame([], array_intersect($old, $m[1]));
        self::assertSame(6, $this->container->get(\Station0\Service\TwoFactor::class)->recoveryLeft(1));
        self::assertTrue($this->log->hasInfoThatContains('Two-factor recovery codes renewed'));
        self::assertCount(1, $this->mails);
        self::assertStringContainsString('New recovery codes', $this->mails[0]['subject']);
        foreach ($m[1] as $code) {
            self::assertStringNotContainsString($code, $this->mails[0]['body'], 'no codes in the e-mail');
        }

        $this->signedOut();
        $this->login($app);
        self::assertSame(422, $this->code($app, $old[2])->getStatusCode(), 'old codes stop working');
        self::assertSame(302, $this->code($app, $m[1][0])->getStatusCode());
        self::assertSame(1, $this->signedInUser());
    }

    public function testNewRecoveryCodeAttemptsAreLimited(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        for ($i = 0; $i < 5; $i++) {
            $this->post($app, '/admin/profile/2fa/recovery', ['current_password' => 'nope', 'code' => '000000'], '/admin/profile');
        }
        $res = $this->post($app, '/admin/profile/2fa/recovery', ['current_password' => 'old-secret-1', 'code' => Otp::generateTotp($secret)], '/admin/profile');
        self::assertSame(429, $res->getStatusCode());
        self::assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'));
    }

    public function testSetupCodeAttemptsAreLimited(): void
    {
        $app = $this->app();
        $this->post($app, '/admin/profile/2fa/start', [], '/admin/profile');
        $secret = $this->seedOf(1, true);
        for ($i = 0; $i < 5; $i++) {
            $res = $this->post($app, '/admin/profile/2fa/confirm', ['current_password' => 'nope', 'code' => '000000'], '/admin/profile');
            self::assertSame(422, $res->getStatusCode());
            self::assertFalse($res->hasHeader('Retry-After'));
        }
        $res = $this->post($app, '/admin/profile/2fa/confirm', ['current_password' => 'old-secret-1', 'code' => Otp::generateTotp($secret)], '/admin/profile');
        self::assertSame(429, $res->getStatusCode());
        self::assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'));
        self::assertFalse($this->enabled(1));
    }

    public function testTurningOffAttemptsAreLimited(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        for ($i = 0; $i < 5; $i++) {
            $res = $this->post($app, '/admin/profile/2fa/disable', ['current_password' => 'nope', 'code' => '000000'], '/admin/profile');
            self::assertSame(422, $res->getStatusCode());
            self::assertFalse($res->hasHeader('Retry-After'));
        }
        $res = $this->post($app, '/admin/profile/2fa/disable', ['current_password' => 'old-secret-1', 'code' => Otp::generateTotp($secret)], '/admin/profile');
        self::assertSame(429, $res->getStatusCode());
        self::assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'));
        self::assertTrue($this->enabled(1));
    }

    /**
     * Requests sent at the same time: each attempt is already counted while
     * the password is being checked, so they cannot all pass the limit.
     */
    public function testProfileAttemptsAreCountedBeforeTheCheck(): void
    {
        $app = $this->app();
        // The repository's own connection notes the counters at each password check.
        $probe = new class('sqlite:' . $this->site->dir . '/writable/station0.sqlite') extends \PDO {
            /** @var list<array<string, int>> */
            public array $seen = [];

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_starts_with($query, 'SELECT password FROM users')) {
                    $this->seen[] = array_map('intval', $this->query('SELECT key, hits FROM station0_throttle')->fetchAll(self::FETCH_KEY_PAIR));
                }
                return parent::prepare($query, $options);
            }
        };
        $this->container->set(UserRepository::class, new UserRepository($this->container->get(Auth::class), $probe, []));
        $this->enrol($app);

        $wrong = ['current_password' => 'nope', 'code' => '000000', 'new_password' => 'x', 'new_password_repeat' => 'x'];
        foreach (['password' => 'admin-password:1', '2fa/recovery' => 'admin-2fa-codes:1', '2fa/disable' => 'admin-2fa-off:1'] as $path => $key) {
            foreach ([1, 2] as $n) {
                $probe->seen = [];
                self::assertSame(422, $this->post($app, '/admin/profile/' . $path, $wrong, '/admin/profile')->getStatusCode());
                self::assertSame($n, $probe->seen[0][$key] ?? 0, "$path, attempt $n");
            }
        }

        $this->pdo->exec('DELETE FROM users_2fa');
        $this->post($app, '/admin/profile/2fa/start', [], '/admin/profile');
        $probe->seen = [];
        self::assertSame(422, $this->post($app, '/admin/profile/2fa/confirm', $wrong, '/admin/profile')->getStatusCode());
        self::assertSame(1, $probe->seen[0]['admin-2fa-setup:1'] ?? 0);
    }

    public function testFewRecoveryCodesLeftIsAWarning(): void
    {
        $app = $this->app();
        [, $codes] = $this->enrol($app);
        $tf = $this->container->get(\Station0\Service\TwoFactor::class);
        self::assertStringNotContainsString('id="recovery-low"', (string) $this->get($app, '/admin/profile')->getBody());
        foreach (array_slice($codes, 0, 4) as $code) {
            self::assertTrue($tf->verify(1, $code));
        }
        $html = (string) $this->get($app, '/admin/profile')->getBody();
        self::assertStringContainsString('id="recovery-low"', $html);
        self::assertStringContainsString('Recovery codes left: only 2.', $html);
    }

    // --- 0.42: notices to the owner --------------------------------------

    public function testOwnerIsMailedWhenTwoFactorChanges(): void
    {
        $app = $this->app();
        [$secret, $codes] = $this->enrol($app);
        self::assertCount(1, $this->mails);
        self::assertSame('ed@example.com', $this->mails[0]['to']);
        self::assertStringContainsString('Two-factor sign-in turned on', $this->mails[0]['subject']);
        self::assertStringContainsString('If this was not you', $this->mails[0]['body']);
        self::assertStringNotContainsString($secret, $this->mails[0]['body']);

        $this->post($app, '/admin/profile/2fa/disable', ['current_password' => 'old-secret-1', 'code' => $codes[0]], '/admin/profile');
        self::assertCount(2, $this->mails);
        self::assertStringContainsString('Two-factor sign-in turned off', $this->mails[1]['subject']);
        self::assertStringContainsString('needs only your password', $this->mails[1]['body']);
    }

    public function testOwnerIsMailedWhenAnAdminResetsTwoFactor(): void
    {
        $app = $this->app();
        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (3, 1, ?, ?, NULL)')
            ->execute([Otp::createSecret(), time()]);
        $this->post($app, '/admin/users/3/2fa-reset', [], '/admin/users');
        self::assertCount(1, $this->mails);
        self::assertSame('writer@example.com', $this->mails[0]['to']);
        self::assertStringContainsString('An administrator (ed@example.com) turned two-factor sign-in off', $this->mails[0]['body']);
    }

    public function testAMailFailureNeverBreaksTheChange(): void
    {
        $app = $this->app();
        $this->container->set(MailerService::class, new MailerService([], function (): void {
            throw new \RuntimeException('SMTP down');
        }));
        [, $codes] = $this->enrol($app);
        self::assertTrue($this->enabled(1));
        self::assertTrue($this->log->hasWarningThatContains('Two-factor notice not sent'));
        self::assertSame(303, $this->post($app, '/admin/profile/2fa/disable', ['current_password' => 'old-secret-1', 'code' => $codes[0]], '/admin/profile')->getStatusCode());
        self::assertFalse($this->enabled(1));
    }

    // --- 0.42: password change ends other sessions -------------------------

    public function testPasswordChangeEndsOtherSessionsAndRememberCookies(): void
    {
        $app = $this->app();
        $this->pdo->prepare('INSERT INTO users_remembered ("user", selector, token, expires) VALUES (1, ?, ?, ?)')
            ->execute(['otherdevice', password_hash('x', PASSWORD_DEFAULT), time() + 86400]);
        $res = $this->post($app, '/admin/profile/password', [
            'current_password' => 'old-secret-1', 'new_password' => 'new-secret-22', 'new_password_repeat' => 'new-secret-22',
        ], '/admin/profile');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM users_remembered WHERE selector = 'otherdevice'")->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query('SELECT force_logout FROM users WHERE id = 1')->fetchColumn());
        self::assertSame(1, $this->signedInUser(), 'this session stays signed in');
        self::assertSame(200, $this->get($app, '/admin/profile')->getStatusCode());
        self::assertStringContainsString('Changing the password signs you out on your other devices.', (string) $this->get($app, '/admin/profile')->getBody());
    }

    // --- 0.44: trusted devices --------------------------------------------

    /** Sign in with password + code + "trust this device"; returns the cookie value. */
    private function trust(App $app, string $secret): string
    {
        $this->signedOut();
        self::assertSame('/admin/login/2fa', $this->login($app)->getHeaderLine('Location'));
        $res = $this->post($app, '/admin/login/2fa', ['code' => $this->freshCode($secret), 'trust' => '1'], '/admin/login/2fa',
            ['User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15']);
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $set = $res->getHeaderLine('Set-Cookie');
        self::assertMatchesRegularExpression('#station0_trusted=([0-9a-f]{24}\.[0-9a-f]{64}); Path=/admin; HttpOnly; Expires=[^;]+; Max-Age=2592000; SameSite=Strict#', $set);
        preg_match('#station0_trusted=([^;]+)#', $set, $m);
        return $m[1];
    }

    private function loginWith(App $app, string $cookie, string $user = 'ed', string $password = 'old-secret-1'): ResponseInterface
    {
        $this->signedOut();
        return $this->post($app, '/admin/login', ['username' => $user, 'password' => $password], '/admin/login', ['Cookie' => 'station0_trusted=' . $cookie]);
    }

    private function trustedRows(int $userId = 1): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM station0_trusted_devices WHERE user_id = {$userId}")->fetchColumn();
    }

    public function testTrustedDeviceSkipsTheCodeButNotThePassword(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $this->signedOut();
        $this->login($app);
        $form = (string) $this->get($app, '/admin/login/2fa')->getBody();
        self::assertStringContainsString('name="trust" value="1"', $form);
        self::assertStringContainsString('Trust this device for 30 days', $form);

        // Without the box: no cookie.
        $res = $this->code($app, Otp::generateTotp($secret));
        self::assertSame(302, $res->getStatusCode());
        self::assertStringNotContainsString('station0_trusted', $res->getHeaderLine('Set-Cookie'));

        $cookie = $this->trust($app, $secret);
        [, $token] = explode('.', $cookie);
        $row = $this->pdo->query('SELECT * FROM station0_trusted_devices')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(1, (int) $row['user_id']);
        self::assertSame(hash('sha256', $token), $row['token'], 'stored hashed');
        self::assertSame('Safari · macOS', $row['agent']);
        self::assertEqualsWithDelta(time() + 30 * 86400, (int) $row['expires_at'], 5);
        self::assertTrue($this->log->hasInfoThatContains('Trusted device added'));
        foreach ($this->log->getRecords() as $record) {
            self::assertStringNotContainsString($token, $record->message . json_encode($record->context), 'no token in the log');
        }

        // The password is still asked for.
        $wrong = $this->loginWith($app, $cookie, 'ed', 'nope');
        self::assertSame(401, $wrong->getStatusCode());
        self::assertNull($this->signedInUser());

        $ok = $this->loginWith($app, $cookie);
        self::assertSame(302, $ok->getStatusCode());
        self::assertSame('/admin', $ok->getHeaderLine('Location'));
        self::assertSame(1, $this->signedInUser());
        self::assertNotNull($this->pdo->query('SELECT last_used_at FROM station0_trusted_devices')->fetchColumn());
        self::assertTrue($this->log->hasInfoThatContains('Two-factor sign-in skipped on a trusted device'));

        // A forged token for the same selector is refused.
        $forged = explode('.', $cookie)[0] . '.' . str_repeat('a', 64);
        self::assertSame('/admin/login/2fa', $this->loginWith($app, $forged)->getHeaderLine('Location'));
        self::assertNull($this->signedInUser());
    }

    public function testAnotherAccountsTrustedCookieIsIgnored(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $cookie = $this->trust($app, $secret);
        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (2, 1, ?, ?, NULL)')
            ->execute([Otp::createSecret(), time()]);

        $res = $this->loginWith($app, $cookie, 'boss');
        self::assertSame('/admin/login/2fa', $res->getHeaderLine('Location'));
        self::assertNull($this->signedInUser());
        self::assertStringNotContainsString('station0_trusted', $res->getHeaderLine('Set-Cookie'), "ed's cookie stays for ed");
        self::assertSame(1, $this->trustedRows());
    }

    public function testExpiredOrChangedTrustAsksForTheCode(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $cookie = $this->trust($app, $secret);
        $this->pdo->exec('UPDATE station0_trusted_devices SET expires_at = ' . (time() - 1));
        $res = $this->loginWith($app, $cookie);
        self::assertSame('/admin/login/2fa', $res->getHeaderLine('Location'));
        self::assertStringContainsString('station0_trusted=; Path=/admin; HttpOnly; Expires=Thu, 01 Jan 1970', $res->getHeaderLine('Set-Cookie'));
        self::assertSame(0, $this->trustedRows());

        // A password set outside the admin (console, another tool) ends it too.
        $cookie = $this->trust($app, $secret);
        $this->pdo->prepare('UPDATE users SET password = ? WHERE id = 1')->execute([PasswordHash::from('old-secret-1')]);
        self::assertSame('/admin/login/2fa', $this->loginWith($app, $cookie)->getHeaderLine('Location'));
    }

    public function testTrustIsRevokedByPasswordChange(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $cookie = $this->trust($app, $secret);
        $this->post($app, '/admin/profile/password', [
            'current_password' => 'old-secret-1', 'new_password' => 'new-secret-22', 'new_password_repeat' => 'new-secret-22',
        ], '/admin/profile');
        self::assertSame(0, $this->trustedRows());
        self::assertTrue($this->log->hasInfoThatContains('Trusted devices forgotten'));
        self::assertSame('/admin/login/2fa', $this->loginWith($app, $cookie, 'ed', 'new-secret-22')->getHeaderLine('Location'));
    }

    public function testTrustIsRevokedByPasswordReset(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $cookie = $this->trust($app, $secret);
        $this->signedOut();
        $link = [];
        $this->container->get(Auth::class)->forgotPassword('ed@example.com', function ($selector, $token) use (&$link) {
            $link = ['selector' => $selector, 'token' => $token];
        });
        $form = '/admin/reset-password?selector=' . $link['selector'] . '&token=' . $link['token'];
        self::assertSame(302, $this->post($app, '/admin/reset-password', $link + ['password' => 'new-secret-2'], $form)->getStatusCode());
        self::assertSame(0, $this->trustedRows());
        self::assertSame('/admin/login/2fa', $this->loginWith($app, $cookie, 'ed', 'new-secret-2')->getHeaderLine('Location'));
    }

    public function testTrustIsRevokedWhenTwoFactorGoesOffOrCodesAreRenewed(): void
    {
        $app = $this->app();
        [$secret, $codes] = $this->enrol($app);
        $this->trust($app, $secret);
        $res = $this->post($app, '/admin/profile/2fa/recovery', ['current_password' => 'old-secret-1', 'code' => $codes[0]], '/admin/profile');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(0, $this->trustedRows(), 'new recovery codes');

        $this->trust($app, $secret);
        self::assertSame(1, $this->trustedRows());
        $this->container->get(\Station0\Service\TwoFactor::class)->disable(1, 'boss@example.com', 'users-reset');
        self::assertSame(0, $this->trustedRows(), '2FA off / reset');
    }

    public function testAdminResetAndConsoleRevokeTrust(): void
    {
        $app = $this->app();
        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (3, 1, ?, ?, NULL)')
            ->execute([Otp::createSecret(), time()]);
        $devices = $this->container->get(\Station0\Service\TrustedDevices::class);
        $devices->issue(3);
        $this->post($app, '/admin/users/3/2fa-reset', [], '/admin/users');
        self::assertSame(0, $this->trustedRows(3));

        $this->pdo->prepare('INSERT INTO users_2fa (user_id, mechanism, seed, created_at, expires_at) VALUES (3, 1, ?, ?, NULL)')
            ->execute([Otp::createSecret(), time()]);
        $devices->issue(3);
        $root = dirname(__DIR__, 2);
        exec('cd ' . escapeshellarg($this->site->dir) . ' && SITE_PATH=' . escapeshellarg($this->site->dir . '/site')
            . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/console') . ' user:2fa-reset writer 2>&1', $out, $exit);
        self::assertSame(0, $exit, implode("\n", $out));
        self::assertSame(0, $this->trustedRows(3));
    }

    public function testProfileListsAndForgetsTrustedDevices(): void
    {
        $app = $this->app();
        [$secret] = $this->enrol($app);
        $other = $this->trust($app, $secret);
        $mine  = $this->trust($app, $secret);
        self::assertSame(2, $this->trustedRows());

        $html = (string) $this->get($app, '/admin/profile', ['Cookie' => 'station0_trusted=' . $mine])->getBody();
        self::assertStringContainsString('id="trusted-devices"', $html);
        self::assertSame(2, substr_count($html, 'Safari · macOS'));
        self::assertSame(1, substr_count($html, 'This browser'));
        preg_match_all('#name="device" value="(\d+)"#', $html, $ids);
        self::assertCount(2, $ids[1]);

        // Forget the other one: this browser keeps its cookie.
        $otherId = (int) $this->pdo->query('SELECT id FROM station0_trusted_devices ORDER BY id LIMIT 1')->fetchColumn();
        $res = $this->post($app, '/admin/profile/2fa/trusted/forget', ['device' => (string) $otherId], '/admin/profile', ['Cookie' => 'station0_trusted=' . $mine]);
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/profile?saved=trusted&n=1#trusted-devices', $res->getHeaderLine('Location'));
        self::assertSame('', $res->getHeaderLine('Set-Cookie'));
        self::assertSame(1, $this->trustedRows());
        self::assertStringContainsString('Trusted devices forgotten: 1.', (string) $this->get($app, '/admin/profile?saved=trusted&n=1')->getBody());
        self::assertSame('/admin/login/2fa', $this->loginWith($app, $other)->getHeaderLine('Location'));

        // Forget all: this browser's cookie goes too.
        $this->loginWith($app, $mine);
        self::assertSame(1, $this->signedInUser());
        $res = $this->post($app, '/admin/profile/2fa/trusted/forget', [], '/admin/profile', ['Cookie' => 'station0_trusted=' . $mine]);
        self::assertStringContainsString('station0_trusted=; Path=/admin', $res->getHeaderLine('Set-Cookie'));
        self::assertSame(0, $this->trustedRows());
        self::assertStringContainsString('No trusted devices.', (string) $this->get($app, '/admin/profile')->getBody());
    }

    public function testTrustCanBeTurnedOffAndFollowsSessionSecure(): void
    {
        $app = $this->app(Role::ADMIN, ['admin' => ['trustDays' => 0]]);
        [$secret] = $this->enrol($app);
        $this->signedOut();
        $this->login($app);
        self::assertStringNotContainsString('name="trust"', (string) $this->get($app, '/admin/login/2fa')->getBody());
        $res = $this->post($app, '/admin/login/2fa', ['code' => Otp::generateTotp($secret), 'trust' => '1'], '/admin/login/2fa');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringNotContainsString('station0_trusted', $res->getHeaderLine('Set-Cookie'));
        self::assertStringNotContainsString('id="trusted-devices"', (string) $this->get($app, '/admin/profile')->getBody());

        $devices = new \Station0\Service\TrustedDevices($this->pdo, 7, '/office', true);
        $set = (string) $devices->issue(1);
        self::assertStringContainsString('Path=/office', $set);
        self::assertStringContainsString('Max-Age=604800; Secure; SameSite=Strict', $set);
    }
}
