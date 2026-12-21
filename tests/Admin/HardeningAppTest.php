<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PDO;
use PHPUnit\Framework\TestCase;
use Station0\Service\LoginLinks;
use Station0\Service\PassStore;
use Station0\Service\Visitor;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Checks that hold whatever the spelling of a request (0.60.4): admin
 * headers on an encoded admin path, a page's content file under /media,
 * the password minimum on the server, passes after a password change,
 * single-use sign-in links.
 */
final class HardeningAppTest extends TestCase
{
    use BootsApp;

    private function app(?int $role = Role::ADMIN): \Slim\App
    {
        return $this->boot([], $role, null, function (TestSite $site): void {
            $site->write('site/content/pages/quiet/page.txt', "Title: Quiet\nStatus: draft\n---\nsecret draft\n");
            $site->write('site/content/pages/quiet/photo.png', 'png');
        });
    }

    public function testEncodedAdminPathGetsTheAdminHeaders(): void
    {
        $app = $this->app();
        foreach (['/admin/pages', '/%61dmin/pages', '/a%64min/pages'] as $path) {
            $res = $this->get($app, $path);
            self::assertSame(200, $res->getStatusCode(), $path);
            self::assertStringContainsString("script-src 'self' 'nonce-", $res->getHeaderLine('Content-Security-Policy'), $path);
            self::assertSame('DENY', $res->getHeaderLine('X-Frame-Options'), $path);
        }
    }

    public function testPageContentFileIsNeverServedInAnyCase(): void
    {
        $app = $this->app(null);
        foreach (['page.txt', 'PAGE.TXT', 'Page.txt'] as $file) {
            self::assertSame(404, $this->get($app, '/media/quiet/' . $file)->getStatusCode(), $file);
        }
        self::assertSame(200, $this->get($app, '/media/quiet/photo.png')->getStatusCode());
    }

    public function testPasswordMinimumIsCheckedOnTheServer(): void
    {
        $app = $this->app(null);
        $res = $this->post($app, '/admin/reset-password', ['selector' => 'x', 'token' => 'y', 'password' => 'a'], '/admin/login');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('at least 8 characters', (string) $res->getBody(), 'checked before the link');

        $admin = $this->app();
        $res = $this->post($admin, '/admin/users', ['username' => 'shorty', 'email' => 'shorty@example.com', 'password' => '1', 'role' => 'editor'], '/admin/users/new');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('at least 8 characters', (string) $res->getBody());
        $count = (new PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite'))
            ->query("SELECT COUNT(*) FROM users WHERE email = 'shorty@example.com'")->fetchColumn();
        self::assertSame(0, (int) $count, 'no account made');
    }

    public function testPasswordChangeEndsTheOtherPassesOnly(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $passes = new PassStore($pdo);
        $mine   = $passes->create(PassStore::KIND_MEMBER, 'user:7', 3600, 7);
        $passes->create(PassStore::KIND_MEMBER, 'user:7', 3600, 7);   // a stolen / forgotten one
        $passes->create(PassStore::KIND_MEMBER, 'user:8', 3600, 8);   // someone else

        $visitor = new Visitor($passes);
        $visitor->load([Visitor::COOKIE => $mine['token']]);
        self::assertSame(1, $visitor->signOutElsewhere(7));
        self::assertNotNull($passes->findByToken($mine['token']), 'this browser stays signed in');
        self::assertCount(1, array_filter($passes->active(), fn (array $p) => $p['userId'] === 8));
    }

    public function testSignInLinkIsSpentByOneRequestOnly(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $links = new LoginLinks($pdo);
        $link  = $links->create(5);
        self::assertSame(5, $links->consume($link['selector'], $link['token']));
        self::assertNull($links->consume($link['selector'], $link['token']));
    }
}
