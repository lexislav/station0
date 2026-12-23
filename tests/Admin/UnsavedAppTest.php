<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** The sign-in check before a save (GET /login/status) and the guard against another account's form. */
final class UnsavedAppTest extends TestCase
{
    use BootsApp;

    private const STATUS = '/admin/login/status';

    public function testSignedOutLearnsNothingElse(): void
    {
        foreach ([null, Role::SUBSCRIBER] as $role) {      // nobody, a member of the public site
            $res = $this->get($this->boot([], $role), self::STATUS);
            self::assertSame(200, $res->getStatusCode());
            self::assertSame('{"signedIn":false}', (string) $res->getBody());
            self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
            self::assertSame('application/json', $res->getHeaderLine('Content-Type'));
        }
    }

    /** 2FA required and not set up: a save would lead to the profile, so the form hears "signed out". */
    public function testAccountStoppedByTheTwoFactorPolicyCountsAsSignedOut(): void
    {
        $app = $this->boot([], prepare: fn (TestSite $site) => $site->configure(['admin' => ['require2fa' => true]]));
        self::assertSame(303, $this->get($app, '/admin/pages')->getStatusCode());
        self::assertSame('{"signedIn":false}', (string) $this->get($app, self::STATUS)->getBody());
    }

    public function testSignedInGetsTheTokenOfTheSession(): void
    {
        $app  = $this->boot([], Role::EDITOR);
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        $res  = $this->get($app, self::STATUS);
        $me   = json_decode((string) $res->getBody(), true);

        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        self::assertSame([true, 1, 'ed@example.com'], [$me['signedIn'], $me['user'], $me['email']]);
        self::assertStringContainsString('name="csrf_name" value="' . $me['csrf']['name'] . '"', $html);
        self::assertStringContainsString('data-user="1"', $html);
        self::assertStringContainsString('data-status-url="/admin/login/status"', $html);

        // The answer's token (its value is masked anew each time) saves the form.
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/pages/about/update')->withParsedBody([
            'title' => 'Saved', 'slug' => 'about', 'template' => 'page', 'form_user' => '1',
            'csrf_name' => $me['csrf']['name'], 'csrf_value' => $me['csrf']['value'],
        ]);
        self::assertSame(302, $app->handle($request)->getStatusCode());
    }

    public function testTheTokenIsStillRequired(): void
    {
        $app     = $this->boot([]);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/pages/about/update')
            ->withParsedBody(['title' => 'X', 'form_user' => '1']);
        self::assertSame(400, $app->handle($request)->getStatusCode());
    }

    /** The CSRF token outlives a sign-out: the account that opened the form decides. */
    public function testAFormOfAnotherAccountIsNotSaved(): void
    {
        foreach ([
            ['/admin/pages/about', 'pages/about/page.txt', ['title' => 'Foreign', 'slug' => 'about', 'template' => 'page']],
            ['/admin/collections/products/chair', 'collections/products/chair/item.txt', ['title' => 'Foreign', 'slug' => 'chair']],
        ] as [$url, $file, $data]) {
            $app    = $this->boot([]);
            $path   = $this->site->dir . '/site/content/' . $file;
            $before = file_get_contents($path);
            $res    = $this->post($app, $url . '/update', $data + ['form_user' => '2'], $url . '/edit');
            self::assertSame(409, $res->getStatusCode());
            self::assertStringContainsString('Another account is signed in', (string) $res->getBody());
            self::assertSame($before, file_get_contents($path));

            $res = $this->post($this->reboot(), $url . '/update', $data + ['form_user' => '1'], $url . '/edit');
            self::assertSame(302, $res->getStatusCode());
            self::assertStringContainsString('Title: Foreign', (string) file_get_contents($path));
        }
    }
}
