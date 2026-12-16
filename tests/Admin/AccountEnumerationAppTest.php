<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\InvalidEmailException;
use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Station0\Controller\Admin\AuthController;
use Station0\Service\MailerService;
use Station0\Service\PasswordReset;
use Station0\Support\AfterResponse;
use Station0\Tests\Plugin\BootsApp;

/**
 * Admin forgot-password and the member sign-in link never tell a known
 * address from an unknown one: same status, headers and page; the lookup and
 * the e-mail run after the response; mail goes only to real accounts.
 */
final class AccountEnumerationAppTest extends TestCase
{
    use BootsApp;

    /** @var list<array{to: string, subject: string, body: string}> */
    private array $mails = [];
    private AfterResponse $after;

    /** Signed out, deferred jobs held back, mail captured, a fake Delight forgotPassword(). */
    private function app(array $config = []): App
    {
        $app = $this->boot([], null, null, $config === [] ? null : fn ($site) => $site->configure($config));
        $this->wire();
        return $app;
    }

    private function wire(): void
    {
        $c = $this->container;
        $this->after = new AfterResponse(null, manual: true);
        $c->set(AfterResponse::class, $this->after);
        $c->set(MailerService::class, new MailerService([], function (string $to, string $subject, string $body): void {
            $this->mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        }));
        // Delight's forgotPassword(): a token for the one known account, InvalidEmailException otherwise.
        $c->set(PasswordReset::class, fn () => new PasswordReset(
            static function (string $email, callable $callback): void {
                if (strtolower($email) !== 'ed@example.com') {
                    throw new InvalidEmailException();
                }
                $callback('sel', 'tok');
            },
            $c->get(MailerService::class),
            $c->get(\Monolog\Logger::class),
            'https://example.com',
            '/admin',
            $c->get('lang'),
        ));
    }

    private function forgot(App $app, string $email, string $ip = '203.0.113.7'): ResponseInterface
    {
        return $this->post($app, '/admin/forgot-password', ['email' => $email], '/admin/forgot-password', [], $ip);
    }

    /** Status, headers (minus Set-Cookie, nonce masked) and body, for comparing two answers. */
    private function shape(ResponseInterface $res): array
    {
        $headers = $res->getHeaders();
        unset($headers['Set-Cookie']);
        // The CSP nonce is new on every response, telling nothing about the account.
        $headers = array_map(fn (array $v) => preg_replace("#'nonce-[^']+'#", "'nonce-…'", $v), $headers);
        ksort($headers);
        return [$res->getStatusCode(), $headers, (string) $res->getBody()];
    }

    public function testKnownAndUnknownAddressGetTheSameAnswer(): void
    {
        $app     = $this->app();
        $known   = $this->forgot($app, 'ed@example.com', '203.0.113.1');
        $unknown = $this->forgot($app, 'nobody@example.com', '203.0.113.2');

        self::assertSame(303, $known->getStatusCode());
        self::assertSame('/admin/forgot-password?sent=1', $known->getHeaderLine('Location'));
        self::assertSame($this->shape($known), $this->shape($unknown));
        self::assertSame([], $this->mails, 'nothing is sent inside the request');
        self::assertSame(2, $this->after->pending());

        $page = (string) $this->get($app, '/admin/forgot-password?sent=1')->getBody();
        self::assertStringContainsString('If that e-mail exists', $page);
    }

    public function testMailGoesOnlyToARealAccountAndOutcomesAreLogged(): void
    {
        $app = $this->app();
        $this->forgot($app, 'ed@example.com', '203.0.113.1');
        $this->forgot($app, 'nobody@example.com', '203.0.113.2');
        $this->after->run();

        self::assertCount(1, $this->mails);
        self::assertSame('ed@example.com', $this->mails[0]['to']);
        self::assertStringContainsString('https://example.com/admin/reset-password?selector=sel&amp;token=tok', $this->mails[0]['body']);
        self::assertTrue($this->log->hasInfoThatContains('Password reset link sent.'));
        self::assertTrue($this->log->hasInfoThatContains('unknown address; nothing sent'));
        foreach ($this->log->getRecords() as $record) {
            self::assertStringNotContainsString('tok', json_encode($record->toArray()) ?: '', 'no token in the log');
        }
    }

    public function testMailFailureIsLoggedNotShown(): void
    {
        $app = $this->app();
        $this->container->set(MailerService::class, new MailerService([], static function (): void {
            throw new \RuntimeException('SMTP down');
        }));
        $res = $this->forgot($app, 'ed@example.com');
        self::assertSame(303, $res->getStatusCode());
        $this->after->run();
        self::assertTrue($this->log->hasErrorThatContains('Password reset e-mail failed: SMTP down'));
    }

    public function testMalformedInputIs422ForEveryone(): void
    {
        $res = $this->forgot($this->app(), 'not-an-address');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('Please enter a valid e-mail address.', (string) $res->getBody());
        self::assertSame(0, $this->after->pending());
    }

    public function testRateLimitPerAddressAppliesToUnknownAddressesToo(): void
    {
        $app = $this->app();
        foreach (['ed@example.com', 'nobody@example.com'] as $i => $email) {
            for ($n = 0; $n < AuthController::FORGOT_MAIL_MAX; $n++) {
                self::assertSame(303, $this->forgot($app, $email, "198.51.100.{$i}{$n}")->getStatusCode());
            }
        }
        $known   = $this->forgot($app, 'ED@example.com', '198.51.100.200');
        $unknown = $this->forgot($app, 'nobody@example.com', '198.51.100.201');
        self::assertSame(429, $known->getStatusCode());
        self::assertGreaterThan(0, (int) $known->getHeaderLine('Retry-After'));
        self::assertStringContainsString('Too many attempts', (string) $known->getBody());
        self::assertSame(429, $unknown->getStatusCode());
        self::assertSame(2 * AuthController::FORGOT_MAIL_MAX, $this->after->pending(), 'throttled requests queue nothing');
    }

    public function testRateLimitPerIp(): void
    {
        $app = $this->app();
        for ($n = 0; $n < AuthController::FORGOT_IP_MAX; $n++) {
            self::assertSame(303, $this->forgot($app, "user{$n}@example.com")->getStatusCode());
        }
        self::assertSame(429, $this->forgot($app, 'other@example.com')->getStatusCode());
        self::assertSame(303, $this->forgot($app, 'other@example.com', '192.0.2.9')->getStatusCode(), 'another IP is not locked');
    }

    public function testRateLimitPerClientBehindATrustedProxy(): void
    {
        $app = $this->app(['proxy' => ['trusted' => 'auto']]);
        $via = fn (string $email, string $xff) => $this->post($app, '/admin/forgot-password', ['email' => $email],
            '/admin/forgot-password', ['X-Forwarded-For' => $xff], '10.0.0.1');
        for ($n = 0; $n < AuthController::FORGOT_IP_MAX; $n++) {
            self::assertSame(303, $via("user{$n}@example.com", '198.51.100.7')->getStatusCode());
        }
        self::assertSame(429, $via('other@example.com', '198.51.100.7')->getStatusCode());
        // A made-up address prepended by the client changes nothing: the proxy's own entry counts.
        self::assertSame(429, $via('other@example.com', '1.2.3.4, 198.51.100.7')->getStatusCode());
        // Another visitor behind the same proxy is not locked out.
        self::assertSame(303, $via('other@example.com', '192.0.2.9')->getStatusCode());
    }

    // ── Member sign-in link ─────────────────────────────────────────────

    private function memberApp(): App
    {
        $app = $this->app(['access' => ['mode' => 'public', 'loginPath' => '/login']]);
        $this->get($app, '/login'); // creates the database
        $pdo = new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
        $pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (7, ?, ?, ?, 1, ?, ?)')
            ->execute(['member@example.com', password_hash('secret-123', PASSWORD_DEFAULT), 'member', Role::SUBSCRIBER, 1700000000]);
        return $app;
    }

    public function testMemberLinkAnswersTheSameAndMailsOnlyMembers(): void
    {
        $app     = $this->memberApp();
        $known   = $this->post($app, '/login/link', ['email' => 'member@example.com'], '/login', [], '203.0.113.1');
        $unknown = $this->post($app, '/login/link', ['email' => 'stranger@example.com'], '/login', [], '203.0.113.2');

        self::assertSame(303, $known->getStatusCode());
        self::assertSame($this->shape($known), $this->shape($unknown));
        self::assertSame([], $this->mails, 'nothing is looked up or sent inside the request');

        $this->after->run();
        self::assertCount(1, $this->mails);
        self::assertSame('member@example.com', $this->mails[0]['to']);
        self::assertStringContainsString('http://localhost/login/link?selector=', $this->mails[0]['body']);
    }
}
