<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Redirects;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\Redirects\Store;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Deleting a page with the redirects plugin: redirect to the parent, 410 or 404 (`on_delete`). */
final class DeleteRedirectsAppTest extends TestCase
{
    use BootsApp;

    private const RULES = "- from: /old-post\n  to: /blog/post\n- from: /about-alias\n  to: /about\n";

    private function app(array $options = [], ?string $rules = self::RULES, ?\Closure $prepare = null): App
    {
        return $this->boot(['redirects' => $options], Role::ADMIN, null, function (TestSite $site) use ($rules, $prepare): void {
            if ($rules !== null) {
                $site->write('site/content/_redirects.yaml', $rules);
            }
            $site->write('site/content/pages/blog/post/more/page.txt', "Title: More\nStatus: published\n---\n");
            $site->write('site/content/pages/blog/draft/page.txt', "Title: Draft\nStatus: draft\n---\n");
            $prepare?->__invoke($site);
        });
    }

    private function delete(App $app, string $path, array $data = []): void
    {
        $res = $this->post($app, '/admin/pages' . $path . '/delete', $data, '/admin/pages');
        self::assertSame(302, $res->getStatusCode());
        self::assertFileDoesNotExist($this->site->dir . '/site/content/pages' . $path . '/page.txt');
    }

    private function answer(string $path): array
    {
        $res = $this->get($this->reboot(null), $path);
        return [$res->getStatusCode(), $res->getHeaderLine('Location')];
    }

    private function yaml(): string
    {
        $file = $this->site->dir . '/site/content/_redirects.yaml';
        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    public function testRedirectToTheParent(): void
    {
        $this->delete($this->app(), '/blog/post', ['on_delete' => 'parent']);
        self::assertSame([301, '/blog'], $this->answer('/blog/post'));
        self::assertSame([301, '/blog'], $this->answer('/blog/post/more'), 'the subtree follows');
        self::assertSame([301, '/blog'], $this->answer('/old-post'), 'an incoming rule is retargeted');
        self::assertSame([301, '/about'], $this->answer('/about-alias'), 'other rules stay');
        self::assertStringContainsString("from: '/blog/post/{path*}'", $this->yaml());
        self::assertStringContainsString('Deleted in admin by ed@example.com', $this->yaml());
    }

    public function testAnswer410(): void
    {
        $this->delete($this->app(), '/blog/post', ['on_delete' => 'gone']);
        self::assertSame(410, $this->answer('/blog/post')[0]);
        self::assertSame(410, $this->answer('/blog/post/more')[0]);
        self::assertSame(410, $this->answer('/old-post')[0]);
    }

    public function testKeepAs404(): void
    {
        $this->delete($this->app(), '/blog/post', ['on_delete' => 'keep']);
        self::assertSame(404, $this->answer('/blog/post')[0]);
        self::assertSame(self::RULES, preg_replace('/^#.*\n/m', '', $this->yaml()));
    }

    public function testWithoutAnAnswerOnlyTheConfiguredChoiceApplies(): void
    {
        // Asking (default): no answer posted = nothing changes.
        $this->delete($this->app(), '/blog/post');
        self::assertSame(404, $this->answer('/blog/post')[0]);

        // Not asking: `onDelete` applies (default: parent).
        $this->delete($this->app(['askOnDelete' => false]), '/blog/post');
        self::assertSame([301, '/blog'], $this->answer('/blog/post'));
        $this->delete($this->app(['askOnDelete' => false, 'onDelete' => 'gone']), '/blog/post');
        self::assertSame(410, $this->answer('/blog/post')[0]);
    }

    public function testDraftsAreNeitherAskedAboutNorRedirected(): void
    {
        $app = $this->app();
        $info = json_decode((string) $this->get($app, '/admin/redirects/delete-info?path=/blog/draft')->getBody(), true);
        self::assertFalse($info['ask']);
        $this->delete($app, '/blog/draft', ['on_delete' => 'parent']);
        self::assertSame(404, $this->answer('/blog/draft')[0]);
        self::assertStringNotContainsString('/blog/draft', $this->yaml());
    }

    public function testTheDialogAndItsInfo(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages')->getBody();
        self::assertStringContainsString('id="delete-redirect-dialog"', $html);
        self::assertStringContainsString('data-page-delete="/blog/post"', $html);
        self::assertMatchesRegularExpression('/value="parent" class="btn primary"/', $html);
        self::assertStringContainsString('page-delete.js', $html);

        $edit = (string) $this->get($this->reboot(), '/admin/pages/blog/post/edit')->getBody();
        self::assertStringContainsString('id="delete-redirect-dialog"', $edit);

        $res  = $this->get($this->reboot(), '/admin/redirects/delete-info?path=/blog/post');
        self::assertSame('application/json', $res->getHeaderLine('Content-Type'));
        self::assertSame(['ask' => true, 'live' => true, 'incoming' => 1, 'parent' => '/blog'], json_decode((string) $res->getBody(), true));

        $gone = (string) $this->get($this->app(['onDelete' => 'gone']), '/admin/pages')->getBody();
        self::assertMatchesRegularExpression('/value="gone" class="btn primary"/', $gone);
        $off = (string) $this->get($this->app(['askOnDelete' => false]), '/admin/pages')->getBody();
        self::assertStringNotContainsString('id="delete-redirect-dialog"', $off);
    }

    public function testContributorsGetNoInfo(): void
    {
        $this->app();
        self::assertSame(403, $this->get($this->reboot(Role::CONTRIBUTOR), '/admin/redirects/delete-info?path=/blog/post')->getStatusCode());
    }

    public function testInvalidOnDeleteOptionIsRefused(): void
    {
        $this->app(['onDelete' => 'nope']);
        self::assertStringContainsString('onDelete must be one of', implode("\n", array_map(fn ($r) => $r->message, $this->log->getRecords())));
    }

    public function testWithoutThePluginDeletingIsPlain(): void
    {
        $app  = $this->boot([], Role::ADMIN, null, fn (TestSite $s) => $s->write('site/content/_redirects.yaml', self::RULES));
        $html = (string) $this->get($app, '/admin/pages')->getBody();
        self::assertStringNotContainsString('id="delete-redirect-dialog"', $html);
        self::assertStringNotContainsString('page-delete.js', $html);
        $this->delete($app, '/blog/post', ['on_delete' => 'parent']);
        self::assertSame(404, $this->answer('/blog/post')[0]);
        self::assertSame(self::RULES, $this->yaml());
    }

    public function testTranslatedSlugsGetLanguageRules(): void
    {
        $app = $this->app([], "- from: /company\n  to: /about-us/team\n  lang: en\n- from: /old-team\n  to: /o-nas/tym\n",
            function (TestSite $site): void {
                $site->configure(['languages' => ['cs' => [], 'en' => []]]);
                $site->write('site/content/pages/o-nas/page.txt', "Title: O nás\nStatus: published\n---\n");
                $site->write('site/content/pages/o-nas/page.en.txt', "Title: About us\nSlug: about-us\n---\n");
                $site->write('site/content/pages/o-nas/tym/page.txt', "Title: Tým\nStatus: published\n---\n");
                $site->write('site/content/pages/o-nas/tym/page.en.txt', "Title: Team\nSlug: team\n---\n");
            });
        $info = json_decode((string) $this->get($app, '/admin/redirects/delete-info?path=/o-nas/tym')->getBody(), true);
        self::assertSame(2, $info['incoming'], 'the neutral and the English rule');

        $this->delete($app, '/o-nas/tym', ['on_delete' => 'parent']);
        self::assertSame([301, '/o-nas'], $this->answer('/o-nas/tym'));
        self::assertSame([301, '/en/about-us'], $this->answer('/en/about-us/team'));
        self::assertSame([301, '/en/about-us'], $this->answer('/en/company'));
        self::assertSame([301, '/o-nas'], $this->answer('/old-team'));
        $rules = $this->reboot()->getContainer()->get(Store::class)->load()['rules'];
        self::assertSame(['/company', '/old-team', '/o-nas/tym/{path*}', '/about-us/team/{path*}'], array_column($rules, 'from'));
        self::assertSame(['en', null, null, 'en'], array_column($rules, 'lang'));
    }
}
