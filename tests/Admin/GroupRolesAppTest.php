<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Roles of menu groups enforced for pages (not only the tab), plus own roles:
 * `roles:` in _collection.yaml and `Roles:` in page front matter (inherited
 * by the subtree). NavGroups::canAccessPage() / canAccessCollection().
 */
final class GroupRolesAppTest extends TestCase
{
    use BootsApp;

    private const TEMPLATE = '<h1>{{ page.title }}</h1>{{ content|raw }}';

    private function app(?int $role = Role::EDITOR, ?\Closure $more = null, array $plugins = []): App
    {
        return $this->boot($plugins, $role, self::TEMPLATE, function (TestSite $site) use ($more): void {
            $site->write('site/content/_groups.yaml', <<<'YAML'
                taxonomy: { label: Taxonomy, roles: [editor] }
                sections: { label: Sections, roles: [chief-editor] }
                YAML);
            $site->write('site/templates/page.blocks.yaml', <<<'YAML'
                fields:
                  genre: { type: select, label: Genre, options_from: collection:genres }
                  rubric: { type: select, label: Rubric, options_from: collection:rubrics }
                YAML);
            $pages = [
                'sections'           => "Title: Sections root\nStatus: published\nGroup: Sections\n",
                'sections/news'      => "Title: Section news\nStatus: published\nGenre: drama\n",
                'sections/draft'     => "Title: Section draft\nStatus: draft\n",
                'mag'                => "Title: Magazine\nStatus: published\nGroup: Taxonomy\n",
                'mag/secret'         => "Title: Secret\nStatus: published\nRoles: chief-editor\n",
                'mag/secret/deep'    => "Title: Deep\nStatus: published\n",
                'locked'             => "Title: Locked parent\nStatus: published\nGroup: Sections\n",
                'locked/open'        => "Title: Open child\nStatus: published\nGroup: Taxonomy\n",
                'about'              => "Title: About\nStatus: published\nGenre: drama\nRubric: lead\n",
            ];
            foreach ($pages as $path => $front) {
                @mkdir($site->dir . '/site/content/pages/' . $path, 0775, true);
                $site->write('site/content/pages/' . $path . '/page.txt', $front . "---\nBody of {$path}\n");
            }
            $site->write('site/content/collections/genres/_collection.yaml', "label: Genres\ngroup: Taxonomy\n");
            $site->write('site/content/collections/rubrics/_collection.yaml', "label: Rubrics\ngroup: Taxonomy\nroles: [chief-editor]\n");
            foreach (['genres/drama' => 'Drama', 'rubrics/lead' => 'Lead story'] as $path => $title) {
                @mkdir($site->dir . '/site/content/collections/' . $path, 0775, true);
                $site->write('site/content/collections/' . $path . '/item.txt', "Title: {$title}\nStatus: published\n---\n");
            }
            if ($more !== null) {
                $more($site);
            }
        });
    }

    private function file(string $path): string
    {
        return (string) file_get_contents($this->site->dir . '/site/content/pages/' . $path . '/page.txt');
    }

    // ─── Part 1: group roles enforced for pages ───

    public function testEditorIsRefusedEveryActionOnAPageOfARestrictedGroup(): void
    {
        $app    = $this->app();
        $before = $this->file('sections/news');

        self::assertSame(403, $this->get($app, '/admin/pages/sections/edit')->getStatusCode());
        self::assertSame(403, $this->get($app, '/admin/pages/sections/news/edit')->getStatusCode(), 'subtree');

        $res = $this->post($app, '/admin/pages/sections/news/update', ['title' => 'Hacked', 'slug' => 'news'], '/admin/pages/about/edit');
        self::assertSame(403, $res->getStatusCode());
        self::assertSame($before, $this->file('sections/news'));

        $res = $this->post($app, '/admin/pages/sections/news/delete', [], '/admin/pages/about/edit');
        self::assertSame(403, $res->getStatusCode());
        self::assertFileExists($this->site->dir . '/site/content/pages/sections/news/page.txt');

        // New child of a page in the group.
        self::assertSame(403, $this->get($app, '/admin/pages/new?parent=%2Fsections')->getStatusCode());
        $res = $this->post($app, '/admin/pages/create', ['title' => 'Sneaky', 'parent' => '/sections'], '/admin/pages/about/edit');
        self::assertSame(403, $res->getStatusCode());
        self::assertDirectoryDoesNotExist($this->site->dir . '/site/content/pages/sections/sneaky');
        self::assertSame(403, $this->get($app, '/admin/pages/templates?parent=%2Fsections')->getStatusCode());

        // Move out of the group (source) and into it (target).
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/', 'order' => [], 'moved' => ['from' => '/sections/news', 'slug' => 'news']], '/admin/pages');
        self::assertSame(403, $res->getStatusCode());
        self::assertSame('application/json', $res->getHeaderLine('Content-Type'));
        self::assertFalse(json_decode((string) $res->getBody(), true)['ok']);
        self::assertFileExists($this->site->dir . '/site/content/pages/sections/news/page.txt');

        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/sections', 'order' => [], 'moved' => ['from' => '/about', 'slug' => 'about']], '/admin/pages');
        self::assertSame(403, $res->getStatusCode());
        self::assertFileExists($this->site->dir . '/site/content/pages/about/page.txt');

        // Reordering the group's children (records view, "Move to position").
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/sections', 'place' => 'news', 'position' => 2], '/admin/pages');
        self::assertSame(403, $res->getStatusCode());

        // Media of the page.
        $res = $this->post($app, '/admin/upload', ['pagePath' => '/sections/news'], '/admin/pages/about/edit');
        self::assertSame(403, $res->getStatusCode(), 'access is checked before the file (0.29: every chunk too)');
    }

    public function testUploadToAPageOfARestrictedGroupIsRefused(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        preg_match('/name="csrf_name" value="([^"]+)"/', $html, $name);
        preg_match('/name="csrf_value" value="([^"]+)"/', $html, $value);
        $tmp = tempnam(sys_get_temp_dir(), 's0');
        file_put_contents($tmp, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $file = new \Slim\Psr7\UploadedFile($tmp, 'x.png', 'image/png', (int) filesize($tmp), UPLOAD_ERR_OK);
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/upload')
            ->withParsedBody(['pagePath' => '/sections/news', 'csrf_name' => $name[1], 'csrf_value' => $value[1]])
            ->withUploadedFiles(['image' => $file]);
        $res = $app->handle($request);

        self::assertSame(403, $res->getStatusCode());
        self::assertFileDoesNotExist($this->site->dir . '/site/content/pages/sections/news/x.png');
    }

    /** Upload of a 1×1 PNG to $pagePath; the file name the page folder would get. */
    private function uploadTo(App $app, string $pagePath): \Psr\Http\Message\ResponseInterface
    {
        $html = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        preg_match('/name="csrf_name" value="([^"]+)"/', $html, $name);
        preg_match('/name="csrf_value" value="([^"]+)"/', $html, $value);
        $tmp = tempnam(sys_get_temp_dir(), 's0');
        file_put_contents($tmp, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $file = new \Slim\Psr7\UploadedFile($tmp, 'x.png', 'image/png', (int) filesize($tmp), UPLOAD_ERR_OK);
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/upload')
            ->withParsedBody(['pagePath' => $pagePath, 'csrf_name' => $name[1], 'csrf_value' => $value[1]])
            ->withUploadedFiles(['image' => $file]);
        return $app->handle($request);
    }

    public function testUnnormalizedPagePathsGetTheSameCheck(): void
    {
        $app = $this->app();
        // find() reads ` /sections/news` and `/sections//news` as /sections/news,
        // so the group check must too (0.60.4).
        foreach ([' /sections/news', '/sections//news', '//sections/news/', "/sections/news\t"] as $path) {
            $res = $this->uploadTo($app, $path);
            self::assertContains($res->getStatusCode(), [403, 404], json_encode($path));
        }
        self::assertFileDoesNotExist($this->site->dir . '/site/content/pages/sections/news/x.png');
        self::assertSame(200, $this->uploadTo($app, '/about')->getStatusCode(), 'an open page still takes files');

        $seo = $this->app(Role::EDITOR, null, ['seo' => []]);
        foreach (['%20%2Fsections%2Fnews', '%2Fsections%2F%2Fnews', '%2F%2Fmag%2F%2Fsecret'] as $q) {
            self::assertSame(403, $this->get($seo, '/admin/seo/resolve?path=' . $q)->getStatusCode(), $q);
        }
    }

    public function testHomepageTokenUploadFollowsTheHomepageRoles(): void
    {
        $app = $this->app(Role::EDITOR, function (TestSite $site): void {
            $site->write('site/content/pages/page.txt', "Title: Home\nStatus: published\nRoles: chief-editor\n---\nHome\n");
        });
        self::assertSame(403, $this->uploadTo($app, '/')->getStatusCode());
        self::assertSame(403, $this->uploadTo($app, '~')->getStatusCode(), '`~` is the homepage (as in /media)');
        self::assertFileDoesNotExist($this->site->dir . '/site/content/pages/x.png');
    }

    public function testCollectionNameSpellingsGetTheGroupRoles(): void
    {
        $app = $this->app(Role::EDITOR, function (TestSite $site): void {
            $site->write('site/content/_groups.yaml', "shop: { label: Shop, roles: [chief-editor] }\n");
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\ngroup: Shop\n");
            @mkdir($site->dir . '/site/content/collections/products/chair', 0775, true);
            $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\n---\n");
        });
        // The repository reads every spelling as `products`; so does the check (0.60.4).
        foreach (['products', 'PRODUCTS', 'Products', 'products-', 'products_'] as $name) {
            self::assertSame(403, $this->get($app, '/admin/collections/' . $name)->getStatusCode(), $name);
            self::assertSame(403, $this->get($app, '/admin/collections/' . $name . '/chair/edit')->getStatusCode(), $name);
        }
        $res = $this->post($app, '/admin/collections/PRODUCTS/chair/delete', [], '/admin/pages/about/edit');
        self::assertSame(403, $res->getStatusCode());
        self::assertFileExists($this->site->dir . '/site/content/collections/products/chair/item.txt');
    }

    public function testChiefEditorAndAdminPass(): void
    {
        foreach ([Role::SUPER_EDITOR, Role::ADMIN] as $role) {
            $app = $this->app($role);
            self::assertSame(200, $this->get($app, '/admin/pages/sections/news/edit')->getStatusCode());
            self::assertSame(200, $this->get($app, '/admin/groups/sections')->getStatusCode());
            $res = $this->post($app, '/admin/pages/sections/news/update', ['title' => 'Section news 2', 'slug' => 'news'], '/admin/pages/sections/news/edit');
            self::assertSame(302, $res->getStatusCode());
            self::assertStringContainsString('Title: Section news 2', $this->file('sections/news'));
        }
    }

    public function testPageWithoutGroupIsUnchanged(): void
    {
        $app = $this->app();
        self::assertSame(200, $this->get($app, '/admin/pages/about/edit')->getStatusCode());
        $res = $this->post($app, '/admin/pages/about/update', ['title' => 'About us', 'slug' => 'about'], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Title: About us', $this->file('about'));
        self::assertSame(200, $this->get($app, '/admin/pages/new?parent=%2Fabout')->getStatusCode());
    }

    public function testStructureTreeHidesPagesTheEditorMayNotOpen(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages')->getBody();

        self::assertStringNotContainsString('Sections root', $html);
        self::assertStringNotContainsString('/admin/pages/sections/edit', $html);
        self::assertStringNotContainsString('Secret', $html);
        // A page the user may not open stays as a locked row for an open sub-page.
        self::assertMatchesRegularExpression('#<li[^>]*data-url="/locked"[^>]*data-locked="1"#', $html);
        self::assertStringContainsString('<span class="locked-title"', $html);
        self::assertStringNotContainsString('/admin/pages/locked/edit', $html);
        self::assertStringContainsString('/admin/pages/locked/open/edit', $html);
        self::assertStringContainsString('/admin/pages/about/edit', $html);
        // The "Parent" choice of a new page offers no page of the group.
        $form = (string) $this->get($this->app(), '/admin/pages/new')->getBody();
        self::assertStringNotContainsString('value="/sections"', $form);
        self::assertStringContainsString('value="/about"', $form);
    }

    public function testTreeForChiefEditorShowsEverything(): void
    {
        $html = (string) $this->get($this->app(Role::SUPER_EDITOR), '/admin/pages')->getBody();
        self::assertStringContainsString('/admin/pages/sections/edit', $html);
        self::assertStringContainsString('/admin/pages/locked/edit', $html);
        self::assertStringNotContainsString('data-locked="1"', $html);
    }

    public function testPreviewOfANonLivePageFollowsTheGroupRoles(): void
    {
        self::assertSame(404, $this->get($this->app(), '/sections/draft')->getStatusCode());
        $res = $this->get($this->app(Role::SUPER_EDITOR), '/sections/draft');
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('Section draft', (string) $res->getBody());
    }

    public function testAdminSearchLeavesOutPagesTheEditorMayNotOpen(): void
    {
        $app  = $this->app();
        $body = json_decode((string) $this->get($app, '/admin/search?q=Section')->getBody(), true);
        if (!($body['available'] ?? false)) {
            self::markTestSkipped('SQLite without FTS5');
        }
        self::assertSame([], $body['results']);

        $chief = json_decode((string) $this->get($this->app(Role::SUPER_EDITOR), '/admin/search?q=Section')->getBody(), true);
        self::assertContains('Section news', array_column($chief['results'], 'title'));
    }

    public function testSeoPreviewEndpointFollowsThePageAccess(): void
    {
        $app = $this->app(Role::EDITOR, null, ['seo' => []]);
        self::assertSame(403, $this->get($app, '/admin/seo/resolve?path=%2Fsections%2Fnews')->getStatusCode());
        self::assertSame(200, $this->get($app, '/admin/seo/resolve?path=%2Fabout')->getStatusCode());
    }

    // ─── Part 2: own roles of a collection and a page subtree ───

    public function testCollectionRolesOnTopOfTheGroup(): void
    {
        $app = $this->app();
        self::assertSame(200, $this->get($app, '/admin/collections/genres')->getStatusCode());
        self::assertSame(403, $this->get($app, '/admin/collections/rubrics')->getStatusCode());
        self::assertSame(403, $this->get($app, '/admin/collections/rubrics/lead/edit')->getStatusCode());

        // The group tab lists only the members the editor may open.
        $group = (string) $this->get($app, '/admin/groups/taxonomy')->getBody();
        self::assertStringContainsString('/admin/collections/genres', $group);
        self::assertStringNotContainsString('/admin/collections/rubrics', $group);
        $nav = (string) $this->get($app, '/admin')->getBody();
        self::assertStringContainsString('data-nav="group-taxonomy"', $nav);
        self::assertStringNotContainsString('data-nav="group-sections"', $nav);
        self::assertSame(403, $this->get($app, '/admin/groups/sections')->getStatusCode());

        $chief = $this->app(Role::SUPER_EDITOR);
        self::assertSame(200, $this->get($chief, '/admin/collections/rubrics')->getStatusCode());
        self::assertStringContainsString('/admin/collections/rubrics', (string) $this->get($chief, '/admin/groups/taxonomy')->getBody());
    }

    public function testCollectionRolesAloneWithoutAGroup(): void
    {
        $app = $this->app(Role::EDITOR, function (TestSite $site): void {
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\nroles: admin\n");
        });
        self::assertSame(403, $this->get($app, '/admin/collections/products')->getStatusCode());
        self::assertStringNotContainsString('/admin/collections/products', (string) $this->get($app, '/admin/collections')->getBody());
        self::assertSame(200, $this->get($this->app(Role::ADMIN, function (TestSite $site): void {
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\nroles: admin\n");
        }), '/admin/collections/products')->getStatusCode());
    }

    public function testPageRolesAreInheritedBySubPages(): void
    {
        $app = $this->app();
        self::assertSame(200, $this->get($app, '/admin/pages/mag/edit')->getStatusCode());
        self::assertSame(403, $this->get($app, '/admin/pages/mag/secret/edit')->getStatusCode());
        self::assertSame(403, $this->get($app, '/admin/pages/mag/secret/deep/edit')->getStatusCode());
        // A page with a sub-page the editor may not open cannot be deleted or renamed.
        self::assertSame(403, $this->post($app, '/admin/pages/mag/delete', [], '/admin/pages/mag/edit')->getStatusCode());
        self::assertFileExists($this->site->dir . '/site/content/pages/mag/page.txt');
        self::assertSame(403, $this->post($app, '/admin/pages/mag/update', ['title' => 'Magazine', 'slug' => 'magazine'], '/admin/pages/mag/edit')->getStatusCode());
        self::assertDirectoryExists($this->site->dir . '/site/content/pages/mag');

        $chief = $this->app(Role::SUPER_EDITOR);
        self::assertSame(200, $this->get($chief, '/admin/pages/mag/secret/deep/edit')->getStatusCode());
    }

    public function testHomepageRolesAreNotInherited(): void
    {
        $app = $this->app(Role::EDITOR, function (TestSite $site): void {
            $site->write('site/content/pages/page.txt', "Title: Home\nStatus: published\nRoles: chief-editor\n---\nHome\n");
        });
        self::assertSame(403, $this->get($app, '/admin/pages/~/edit')->getStatusCode());
        self::assertSame(200, $this->get($app, '/admin/pages/about/edit')->getStatusCode());
        self::assertSame(200, $this->get($app, '/admin/pages/new?parent=%2F')->getStatusCode());
        // The homepage stays in the tree as a locked row above the open pages.
        self::assertMatchesRegularExpression('#<li[^>]*data-url="/"[^>]*data-locked="1"#', (string) $this->get($app, '/admin/pages')->getBody());
    }

    public function testRolesIsAStructureKeyNotAPageField(): void
    {
        $app = $this->app(Role::SUPER_EDITOR);
        $res = $this->post($app, '/admin/pages/mag/secret/update', ['title' => 'Secret 2', 'slug' => 'secret'], '/admin/pages/mag/secret/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString("Roles: chief-editor", $this->file('mag/secret'), 'kept on save');
        self::assertContains('roles', \Station0\Service\TemplateBlocks::RESERVED_FIELD_NAMES);
        self::assertContains('roles', \Station0\Service\ContentRepository::SHARED_KEYS);
    }

    public function testSelectFromACollectionTheEditorMayNotOpenStillWorks(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/about/edit')->getBody();
        self::assertMatchesRegularExpression('#<option value="lead"[^>]*selected[^>]*>Lead story</option>#', $html);

        $app = $this->app();
        $res = $this->post($app, '/admin/pages/about/update', [
            'title' => 'About', 'slug' => 'about',
            'fields' => json_encode(['genre' => 'drama', 'rubric' => 'lead']),
        ], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Rubric: lead', $this->file('about'));
    }

    public function testUsedByHidesReferrersTheEditorMayNotOpen(): void
    {
        $html = (string) $this->get($this->app(), '/admin/collections/genres/drama/edit')->getBody();
        self::assertStringContainsString('id="used-by"', $html);
        self::assertStringContainsString('<span class="used-by-count">2</span>', $html);
        self::assertStringContainsString('Content you cannot open', $html);
        self::assertStringNotContainsString('Section news', $html);
        self::assertStringNotContainsString('/admin/pages/sections/news/edit', $html);
        self::assertStringContainsString('/admin/pages/about/edit', $html);

        $chief = (string) $this->get($this->app(Role::SUPER_EDITOR), '/admin/collections/genres/drama/edit')->getBody();
        self::assertStringContainsString('Section news', $chief);
        self::assertStringNotContainsString('Content you cannot open', $chief);
    }
}
