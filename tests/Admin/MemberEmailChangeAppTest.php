<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Auth;
use Delight\Auth\PasswordHash;
use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Station0\Service\EmailChanges;
use Station0\Service\MailerService;
use Station0\Service\Members;
use Station0\Service\PassStore;
use Station0\Service\UserRepository;
use Station0\Service\Visitor;
use Station0\Support\AfterResponse;
use Station0\Tests\Plugin\BootsApp;

/**
 * A member changes their own e-mail address on the site: the new address
 * confirms it with a button, the old one is told, and nobody learns which
 * addresses have an account.
 */
final class MemberEmailChangeAppTest extends TestCase
{
    use BootsApp;

    private const PASSWORD = 'old-secret-1';
    private const SENT     = 'If the new address can be used';
    private const INVALID  = 'The confirmation link is invalid';

    private \PDO $pdo;
    /** @var list<array{to: string, subject: string, body: string}> */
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

    /** Accounts: 2 = boss (admin), 3 = writer (editor), 4 = reader, 5 = other (members). */
    private function app(?\Closure $prepare = null): App
    {
        $app = $this->boot([], null, null, function ($site) use ($prepare): void {
            $site->configure(['access' => ['mode' => 'public', 'loginPath' => '/login']]);
            if ($prepare !== null) {
                $prepare($site);
            }
        });
        $this->pdo = $this->container->get(\PDO::class);
        $this->container->set(Auth::class, new Auth($this->pdo, '127.0.0.1', null, false, 0));
        $this->container->set(AfterResponse::class, new AfterResponse(null, manual: true));
        $this->container->set(MailerService::class, new MailerService([], function (string $to, string $subject, string $body): void {
            $this->mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        }));
        $stmt = $this->pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (?, ?, ?, ?, 1, ?, 1700000000)');
        $hash = PasswordHash::from(self::PASSWORD);
        $stmt->execute([2, 'boss@example.com', $hash, 'boss', Role::ADMIN]);
        $stmt->execute([3, 'writer@example.com', $hash, 'writer', Role::EDITOR]);
        $stmt->execute([4, 'reader@example.com', $hash, 'reader', Role::SUBSCRIBER]);
        $stmt->execute([5, 'other@example.com', $hash, null, Role::SUBSCRIBER]);
        return $app;
    }

    private function site(App $app, string $method, string $path, array $data = []): ResponseInterface
    {
        [$bare, $query] = explode('?', $path, 2) + [1 => ''];
        parse_str($query, $params);
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withQueryParams($params)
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
        $made = $this->container->get(PassStore::class)->create(PassStore::KIND_MEMBER, "user:{$userId}", 86400, $userId, 'reader');
        $this->pdo->exec('UPDATE station0_passes SET created = created - ' . $ago . ' WHERE id = ' . $made['pass']['id']);
        $this->pass = $made['token'];
    }

    private function email(int $id = 4): string
    {
        return (string) $this->pdo->query("SELECT email FROM users WHERE id = {$id}")->fetchColumn();
    }

    private function runJobs(): void
    {
        $this->container->get(AfterResponse::class)->run();
    }

    private function page(App $app): string
    {
        return (string) $this->site($app, 'GET', '/login')->getBody();
    }

    /** Ask for $email; the path + query of the mailed link ('' = no mail). */
    private function ask(App $app, string $email = 'new@example.com', array $data = []): string
    {
        $this->mails = [];
        $this->site($app, 'POST', '/login/email', ['email' => $email] + $data);
        $this->runJobs();
        if ($this->mails === []) {
            return '';
        }
        self::assertSame($email, $this->mails[0]['to']);
        preg_match('#href="[^"]*(/login/email/confirm\?[^"]+)"#', $this->mails[0]['body'], $m);
        return html_entity_decode($m[1] ?? '');
    }

    /** Press the button on the link's page. */
    private function confirm(App $app, string $link): void
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
        $this->mails = [];
        self::assertSame(303, $this->site($app, 'POST', '/login/email/confirm', $q)->getStatusCode());
        $this->runJobs();
    }

    public function testTheNewAddressConfirmsAndTheOldOneIsTold(): void
    {
        $app = $this->app();
        $this->memberIn(4, 3600);
        self::assertMatchesRegularExpression('#action="/login/email".*reader@example\.com.*name="password"#s', $this->page($app));

        self::assertSame('', $this->ask($app, data: ['password' => 'wrong']));
        self::assertStringContainsString('Wrong password. The address was not changed.', $this->page($app));

        $link = $this->ask($app, data: ['password' => self::PASSWORD]);
        self::assertStringContainsString(self::SENT, $this->page($app));
        self::assertSame('reader@example.com', $this->email(), 'nothing changes before the confirmation');

        // On another device, not signed in. Opening the link — twice, as a mail scanner does — changes nothing.
        $this->pass = '';
        foreach ([1, 2] as $_) {
            $res = $this->site($app, 'GET', $link);
            self::assertSame(200, $res->getStatusCode());
            self::assertSame('no-referrer', $res->getHeaderLine('Referrer-Policy'));
            self::assertStringContainsString('no-store', $res->getHeaderLine('Cache-Control'));
        }
        $html = (string) $res->getBody();
        self::assertStringContainsString('action="/login/email/confirm"', $html);
        self::assertStringContainsString('<strong>new@example.com</strong>', $html);
        self::assertSame('reader@example.com', $this->email());

        $this->confirm($app, $link);
        self::assertSame('new@example.com', $this->email());
        self::assertSame(['reader@example.com'], array_column($this->mails, 'to'));
        self::assertStringContainsString('new@example.com', $this->mails[0]['body']);
        self::assertStringContainsString('Your e-mail address has been changed.', $this->page($app));
        $members = $this->container->get(Members::class);
        self::assertSame(4, $members->verify('new@example.com', self::PASSWORD)['id']);
        self::assertSame('reader', $members->findById(4)['username']);

        // Works once.
        $this->pdo->exec("UPDATE users SET email = 'reader@example.com' WHERE id = 4");
        $this->confirm($app, $link);
        self::assertStringContainsString(self::INVALID, $this->page($app));
        self::assertSame('reader@example.com', $this->email());
    }

    public function testAFreshSignInNeedsNoPassword(): void
    {
        $app = $this->app();
        $this->memberIn(5);
        self::assertDoesNotMatchRegularExpression('#action="/login/email"(?:(?!</form>).)*name="password"#s', $this->page($app));
        $this->confirm($app, $this->ask($app));
        self::assertSame('new@example.com', $this->email(5));
        self::assertNull($this->container->get(Members::class)->findById(5)['username'], 'no user name stays none');
    }

    public function testATakenAddressAnswersTheSameAndGetsNoMail(): void
    {
        $app = $this->app();
        $this->memberIn();
        self::assertSame('', $this->ask($app, 'Other@example.com'));
        self::assertStringContainsString(self::SENT, $this->page($app));

        // Taken only after the link was sent.
        $link = $this->ask($app);
        $this->pdo->exec("UPDATE users SET email = 'NEW@example.com' WHERE id = 5");
        $this->confirm($app, $link);
        self::assertStringContainsString(self::INVALID, $this->page($app));
        self::assertSame('reader@example.com', $this->email());
        self::assertSame([], $this->mails);
    }

    public function testInvalidAndUnchangedAddresses(): void
    {
        $app = $this->app();
        $this->memberIn();
        foreach (['nonsense' => 'Enter a valid e-mail address.', '' => 'Enter a valid e-mail address.', 'READER@example.com' => 'That is already your address.'] as $email => $text) {
            self::assertSame('', $this->ask($app, (string) $email));
            self::assertStringContainsString($text, $this->page($app));
        }
    }

    public function testExpiredReplacedAndForgedLinks(): void
    {
        $app = $this->app();
        $this->memberIn();
        $old  = $this->ask($app, 'first@example.com');
        $link = $this->ask($app, 'second@example.com');
        foreach ([$old, $link . 'x', '/login/email/confirm', '/login/email/confirm?selector[]=a&token[]=b'] as $bad) {
            self::assertSame(303, $this->site($app, 'GET', $bad)->getStatusCode(), $bad);
            self::assertStringContainsString(self::INVALID, $this->page($app));
            $this->confirm($app, $bad);
        }
        self::assertSame(200, $this->site($app, 'GET', $link)->getStatusCode(), 'a wrong token does not spend the link');
        $this->pdo->exec('UPDATE station0_email_changes SET expires = ' . time());
        $this->confirm($app, $link);
        self::assertStringContainsString(self::INVALID, $this->page($app));
        self::assertSame('reader@example.com', $this->email());
    }

    /** Whatever happens to the account meanwhile ends the change. */
    public function testTheChangeEndsWithASuspensionANewPasswordOrAnotherAddress(): void
    {
        $app   = $this->app();
        $users = $this->container->get(UserRepository::class);
        foreach ([
            'suspended'  => fn () => $users->setSuspended(4, true),
            'address'    => fn () => $users->update(4, 'reader', 'admin-set@example.com'),
            'updatePass' => fn () => $users->updatePassword(4, 'another-secret'),
            'setPass'    => fn () => $users->setPassword(4, 'another-secret'),
            'site'       => fn () => $this->site($app, 'POST', '/login/password', ['password' => 'another-secret']),
            'deleted'    => fn () => $users->delete(4),
        ] as $case => $change) {
            $users->setSuspended(4, false);
            $this->memberIn();
            $this->container->get(EmailChanges::class)->create(4, 'new@example.com');
            $change();
            self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM station0_email_changes')->fetchColumn(), $case);
        }
    }

    public function testStaffAndSignedOutVisitorsAreRefused(): void
    {
        $app = $this->app();
        self::assertSame('', $this->ask($app));
        self::assertStringContainsString('Sign in first.', $this->page($app));

        $this->memberIn(3);
        self::assertStringNotContainsString('action="/login/email"', $this->page($app));
        self::assertSame('', $this->ask($app));
        self::assertStringContainsString('This account also enters the administration.', $this->page($app));

        // Let into the admin after the link was sent.
        $this->memberIn();
        $link = $this->ask($app);
        $this->pdo->exec('UPDATE users SET roles_mask = ' . Role::EDITOR . ' WHERE id = 4');
        $this->confirm($app, $link);
        self::assertSame('reader@example.com', $this->email());
        $this->pdo->exec('UPDATE users SET roles_mask = ' . Role::SUBSCRIBER . ' WHERE id = 4');
    }

    public function testRequestsAreLimited(): void
    {
        $app = $this->app();
        $this->memberIn(4, 3600);
        for ($i = 0; $i < 5; $i++) {
            $this->ask($app, data: ['password' => 'wrong']);
        }
        self::assertSame('', $this->ask($app, data: ['password' => self::PASSWORD]));
        self::assertStringContainsString('Too many attempts.', $this->page($app));
    }

    public function testOneAddressIsNotFloodedWithLinks(): void
    {
        $app = $this->app();
        $this->memberIn();
        for ($i = 0; $i < 3; $i++) {
            self::assertNotSame('', $this->ask($app));
        }
        $this->memberIn(5);
        self::assertSame('', $this->ask($app, 'NEW@example.com'));
        self::assertNotSame('', $this->ask($app, 'free@example.com'));
    }

    public function testTheSiteWordsItsOwnMails(): void
    {
        $app = $this->app(function ($site): void {
            $site->write('site/templates/emails/email-change.twig', '{% block subject %}Nova adresa{% endblock %}{% block body %}<a href="{{ url }}">{{ email }} {{ minutes }}</a>{% endblock %}');
            $site->write('site/templates/emails/email-changed.twig', '{% block subject %}Zmena{% endblock %}{% block body %}{{ member.email }} > {{ email }}{% endblock %}');
        });
        $this->memberIn();
        $link = $this->ask($app);
        self::assertSame('Nova adresa', $this->mails[0]['subject']);
        self::assertStringContainsString('new@example.com 60', $this->mails[0]['body']);
        $this->confirm($app, $link);
        self::assertSame(['Zmena', 'reader@example.com > new@example.com'], [$this->mails[0]['subject'], html_entity_decode($this->mails[0]['body'])]);
    }
}
