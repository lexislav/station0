<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\MailerService;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Settings → E-mail: how mail is sent, the test send, `console mail:test`. */
final class MailTestAppTest extends TestCase
{
    use BootsApp;

    /** @var list<array{to: string, subject: string, body: string}> */
    private array $mails = [];

    private function app(array $mail = [], int $role = Role::ADMIN, bool $capture = false): App
    {
        $app = $this->boot([], $role, null, $mail === [] ? null : fn (TestSite $site) => $site->configure(['mail' => $mail]));
        if ($capture) {
            $this->container->set(MailerService::class, new MailerService(['from' => 'site@example.com'], function (string $to, string $subject, string $body): void {
                $this->mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
            }));
        }
        return $app;
    }

    private static function smtp(array $over = []): array
    {
        return $over + [
            'host' => '127.0.0.1', 'port' => 1, 'username' => 'mailer', 'password' => 's3cret-pw',
            'from' => 'site@example.com', 'fromName' => 'Test site', 'encryption' => 'tls', 'transport' => 'smtp',
        ];
    }

    public function testSettingsShowPhpMailWhenNoSmtpIsSet(): void
    {
        $html = (string) $this->get($this->app([
            'host' => 'localhost', 'port' => 587, 'username' => '', 'password' => '',
            'from' => 'noreply@localhost', 'fromName' => 'Station0', 'encryption' => 'tls', 'transport' => 'smtp',
        ]), '/admin/settings')->getBody();

        self::assertStringContainsString('id="mail"', $html);
        self::assertStringContainsString('PHP mail()', $html);
        self::assertStringContainsString('Not a valid address', $html, 'noreply@localhost is refused by PHPMailer');
        self::assertStringContainsString('name="to" value="ed@example.com"', $html);
        self::assertStringContainsString('action="/admin/settings/test-mail#mail"', $html);
    }

    public function testAnEmptyHostMeansPhpMail(): void
    {
        foreach (['', ' ', 'localhost', null] as $host) {
            $mailer = new MailerService(self::smtp(['host' => $host, 'username' => '']));
            self::assertSame('mail', $mailer->describe()['method'], var_export($host, true));
        }

        $html = (string) $this->get($this->app(self::smtp(['host' => '', 'username' => ''])), '/admin/settings')->getBody();
        self::assertStringContainsString('PHP mail()', $html);
    }

    public function testAUsernameWithoutAHostSaysWhatIsMissing(): void
    {
        $res = $this->post($this->app(self::smtp(['host' => ''])), '/admin/settings/test-mail', ['to' => 'ed@example.com'], '/admin/settings');

        self::assertSame(502, $res->getStatusCode());
        self::assertStringContainsString('MAIL_HOST is empty', (string) $res->getBody());

        $this->expectException(\RuntimeException::class);
        (new MailerService(self::smtp(['host' => ''])))->send('ed@example.com', 'Subject', 'Body');
    }

    public function testSettingsShowTheSmtpServerButNeverThePassword(): void
    {
        $html = (string) $this->get($this->app(self::smtp()), '/admin/settings')->getBody();

        self::assertStringContainsString('<code>127.0.0.1:1</code>', $html);
        self::assertStringContainsString('<code>mailer</code>', $html);
        self::assertStringNotContainsString('s3cret-pw', $html);
        self::assertStringNotContainsString('Not a valid address', $html);
    }

    public function testTestMailIsSentToTheGivenAddress(): void
    {
        $app = $this->app([], Role::ADMIN, true);
        $res = $this->post($app, '/admin/settings/test-mail', ['to' => 'someone@example.org'], '/admin/settings');

        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('Test e-mail sent to someone@example.org', (string) $res->getBody());
        self::assertCount(1, $this->mails);
        self::assertSame('someone@example.org', $this->mails[0]['to']);
        self::assertSame('Test e-mail from Test site', $this->mails[0]['subject']);
        self::assertStringContainsString('ed@example.com', $this->mails[0]['body']);
    }

    public function testFailedSmtpShowsTheErrorAndConversationWithoutThePassword(): void
    {
        $res  = $this->post($this->app(self::smtp()), '/admin/settings/test-mail', ['to' => 'ed@example.com'], '/admin/settings');
        $html = (string) $res->getBody();

        self::assertSame(502, $res->getStatusCode());
        self::assertStringContainsString('The test e-mail could not be sent.', $html);
        self::assertStringContainsString('Could not connect to SMTP host', $html);
        self::assertStringContainsString('SMTP conversation', $html);
        self::assertStringNotContainsString('s3cret-pw', $html);
    }

    public function testLogTransportWritesTheMailLog(): void
    {
        $app  = $this->app(['from' => 'site@example.com', 'transport' => 'log']);
        $html = (string) $this->post($app, '/admin/settings/test-mail', ['to' => 'ed@example.com'], '/admin/settings')->getBody();

        self::assertStringContainsString('written to writable/logs/mail.log', $html);
        self::assertStringContainsString('Subject: Test e-mail from Test site', (string) file_get_contents($this->site->dir . '/writable/logs/mail.log'));
    }

    public function testInvalidAddressAndThrottle(): void
    {
        $app = $this->app([], Role::ADMIN, true);
        $res = $this->post($app, '/admin/settings/test-mail', ['to' => 'nope'], '/admin/settings');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('Enter a valid e-mail address.', (string) $res->getBody());

        for ($i = 0; $i < \Station0\Controller\Admin\SettingsController::TEST_MAX; $i++) {
            self::assertSame(200, $this->post($app, '/admin/settings/test-mail', ['to' => 'ed@example.com'], '/admin/settings')->getStatusCode());
        }
        $res = $this->post($app, '/admin/settings/test-mail', ['to' => 'ed@example.com'], '/admin/settings');
        self::assertSame(429, $res->getStatusCode());
        self::assertCount(\Station0\Controller\Admin\SettingsController::TEST_MAX, $this->mails);
    }

    public function testOnlyAdminsMaySendATestMail(): void
    {
        $app = $this->app([], Role::EDITOR, true);
        $res = $this->post($app, '/admin/settings/test-mail', ['to' => 'ed@example.com'], '/admin');
        self::assertSame(403, $res->getStatusCode());
        self::assertSame([], $this->mails);
    }

    public function testConsoleMailTest(): void
    {
        $this->site = new TestSite([]);
        $this->site->configure(['mail' => ['from' => 'site@example.com', 'fromName' => 'Test site', 'transport' => 'log']]);
        [$code, $out] = $this->console('mail:test', 'ed@example.com');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('writable/logs/mail.log', $out);
        self::assertStringContainsString('To: ed@example.com', (string) file_get_contents($this->site->dir . '/writable/logs/mail.log'));

        $this->site->configure(['mail' => self::smtp()]);
        [$code, $out] = $this->console('mail:test', 'ed@example.com');
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('Odesílání: SMTP 127.0.0.1:1 (tls), uživatel mailer', $out);
        self::assertStringContainsString('Could not connect to SMTP host', $out);
        self::assertStringNotContainsString('s3cret-pw', $out);

        [$code] = $this->console('mail:test', 'nope');
        self::assertSame(1, $code);
    }

    /** @return array{int, string} exit code, stdout + stderr */
    private function console(string ...$args): array
    {
        $root = dirname(__DIR__, 2);
        $cmd  = 'SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' ' . escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg($root . '/bin/console') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        $out = [];
        exec('cd ' . escapeshellarg($root) . ' && ' . $cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }
}
