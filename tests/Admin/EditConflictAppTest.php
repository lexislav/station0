<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Support\ContentVersion;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Optimistic locking of the page and collection-item edit forms (ContentVersion). */
final class EditConflictAppTest extends TestCase
{
    use BootsApp;

    private function app(?\Closure $prepare = null): App
    {
        return $this->boot([], prepare: $prepare);
    }

    private function file(string $path): string
    {
        return $this->site->dir . '/site/content/' . $path;
    }

    /** The base_version the edit form at $formPage carries. */
    private function baseVersion(App $app, string $formPage): string
    {
        $html = (string) $this->get($app, $formPage)->getBody();
        self::assertSame(1, preg_match('/name="base_version" value="([^"]+)"/', $html, $m), 'the form carries base_version');
        return $m[1];
    }

    /** Someone else edits the file after the form was opened. */
    private function editBehind(string $path, string $search, string $replace): void
    {
        $file = $this->file($path);
        file_put_contents($file, str_replace($search, $replace, (string) file_get_contents($file)));
    }

    // ── Pages ────────────────────────────────────────────────────────────

    public function testMatchingVersionSaves(): void
    {
        $app  = $this->app();
        $base = $this->baseVersion($app, '/admin/pages/about/edit');
        self::assertSame(ContentVersion::of($this->file('pages/about/page.txt')), $base);

        $res = $this->post($app, '/admin/pages/about/update',
            ['title' => 'About us', 'slug' => 'about', 'template' => 'page', 'base_version' => $base], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Title: About us', (string) file_get_contents($this->file('pages/about/page.txt')));
    }

    public function testStaleVersionIsRefusedAndTheFileStaysUntouched(): void
    {
        $app  = $this->app();
        $base = $this->baseVersion($app, '/admin/pages/about/edit');
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout, edited elsewhere");
        $before = (string) file_get_contents($this->file('pages/about/page.txt'));

        $res = $this->post($app, '/admin/pages/about/update',
            ['title' => 'Mine', 'slug' => 'about', 'template' => 'page', 'base_version' => $base], '/admin/pages/about/edit');
        $html = (string) $res->getBody();

        self::assertSame(409, $res->getStatusCode());
        self::assertSame($before, (string) file_get_contents($this->file('pages/about/page.txt')));
        self::assertStringContainsString('edit-conflict', $html);
        self::assertStringContainsString('name="force_overwrite" value="1"', $html);
        self::assertStringContainsString('href="/admin/pages/about/edit"', $html);
        self::assertStringContainsString('value="Mine"', $html, "the editor's input is kept");
        self::assertStringContainsString('name="base_version" value="' . $base . '"', $html, 'a plain re-save conflicts again');
    }

    public function testTheConflictNamesTheChangedFieldOfABlock(): void
    {
        $app = $this->app(function (TestSite $site) {
            $site->write('site/templates/blocks/quote/schema.yaml', "label: Quotation\nfields:\n  text: { type: text, label: Words }\n  author: { type: text, label: Author }\n");
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n- type: quote\n  text: 'a: b'\n  author: Tom\n");
        });
        $base = $this->baseVersion($app, '/admin/pages/about/edit');
        $this->editBehind('pages/about/page.txt', 'author: Tom', 'author: Eve');
        // The next request reads the file again.
        $html = (string) $this->post($this->reboot(), '/admin/pages/about/update', ['title' => 'About', 'slug' => 'about', 'template' => 'page', 'base_version' => $base,
            'body' => "- type: quote\n  author: Tom\n  text: 'a: b'\n"], '/admin/pages/about/edit')->getBody();
        self::assertStringContainsString('<del>Eve</del><ins>Tom</ins>', $html);
        self::assertSame(1, preg_match('~<dl class="revision-diff">.*?</details>~s', $html, $m));
        self::assertStringContainsString('Block 1 · Quotation', $m[0]);
        self::assertStringNotContainsString('Words', $m[0], 'unchanged fields are left out');
    }

    public function testForcedOverwriteSaves(): void
    {
        $app  = $this->app();
        $base = $this->baseVersion($app, '/admin/pages/about/edit');
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout, edited elsewhere");

        $res = $this->post($app, '/admin/pages/about/update',
            ['title' => 'Mine', 'slug' => 'about', 'template' => 'page', 'base_version' => $base, 'force_overwrite' => '1'],
            '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Title: Mine', (string) file_get_contents($this->file('pages/about/page.txt')));
    }

    public function testFormsWithoutAVersionAreNotChecked(): void
    {
        $app = $this->app();
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout, edited elsewhere");
        $res = $this->post($app, '/admin/pages/about/update', ['title' => 'Mine', 'slug' => 'about', 'template' => 'page'], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
    }

    public function testValidationErrorKeepsTheOpenedVersion(): void
    {
        $app  = $this->app();
        $base = $this->baseVersion($app, '/admin/pages/about/edit');
        $res  = $this->post($app, '/admin/pages/about/update', [
            'title' => 'Mine', 'slug' => 'about', 'template' => 'page', 'base_version' => $base,
            'visibility_status' => 'published', 'visibility_publish_at' => '2026-12-10T10:00', 'visibility_expire_at' => '2026-12-01T10:00',
        ], '/admin/pages/about/edit');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('name="base_version" value="' . $base . '"', (string) $res->getBody());
    }

    public function testTranslationTab(): void
    {
        $app = $this->app(function (TestSite $site) {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/content/pages/about/page.en.txt', "Title: About\n---\nAbout EN\n");
        });
        $base = $this->baseVersion($app, '/admin/pages/about/edit?lang=en');
        self::assertSame(ContentVersion::of($this->file('pages/about/page.en.txt')), $base);

        // A change to the default file does not block the translation.
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout CS");
        $res = $this->post($app, '/admin/pages/about/update?lang=en', ['title' => 'About 2', 'base_version' => $base], '/admin/pages/about/edit?lang=en');
        self::assertSame(302, $res->getStatusCode());

        // A change to the translation does.
        $base = ContentVersion::of($this->file('pages/about/page.en.txt'));
        $this->editBehind('pages/about/page.en.txt', 'About 2', 'About 3');
        $res = $this->post($app, '/admin/pages/about/update?lang=en', ['title' => 'Mine', 'base_version' => $base], '/admin/pages/about/edit?lang=en');
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('href="/admin/pages/about/edit?lang=en"', (string) $res->getBody());
    }

    public function testTranslationCreatedElsewhere(): void
    {
        $app = $this->app(fn (TestSite $site) => $site->configure(['languages' => ['cs' => [], 'en' => []]]));
        $base = $this->baseVersion($app, '/admin/pages/about/edit?lang=en');
        self::assertSame(ContentVersion::NONE, $base);

        file_put_contents($this->file('pages/about/page.en.txt'), "Title: Theirs\n---\nTheirs\n");
        $app = $this->reboot();   // the save is the next request
        $res = $this->post($app, '/admin/pages/about/update?lang=en', ['title' => 'Mine', 'base_version' => $base], '/admin/pages/about/edit?lang=en');
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('Title: Theirs', (string) file_get_contents($this->file('pages/about/page.en.txt')));
    }

    // ── Collection items ─────────────────────────────────────────────────

    public function testCollectionItems(): void
    {
        $app  = $this->app();
        $form = '/admin/collections/products/chair/edit';
        $base = $this->baseVersion($app, $form);
        $this->editBehind('collections/products/chair/item.txt', 'Title: Chair', 'Title: Chair (theirs)');
        $before = (string) file_get_contents($this->file('collections/products/chair/item.txt'));

        $res = $this->post($app, '/admin/collections/products/chair/update', ['title' => 'Mine', 'slug' => 'chair', 'base_version' => $base], $form);
        $html = (string) $res->getBody();
        self::assertSame(409, $res->getStatusCode());
        self::assertSame($before, (string) file_get_contents($this->file('collections/products/chair/item.txt')));
        self::assertStringContainsString('name="force_overwrite" value="1"', $html);
        self::assertStringContainsString('href="/admin/collections/products/chair/edit"', $html);
        self::assertStringContainsString('value="Mine"', $html);

        $res = $this->post($app, '/admin/collections/products/chair/update',
            ['title' => 'Mine', 'slug' => 'chair', 'base_version' => $base, 'force_overwrite' => '1'], $form);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Title: Mine', (string) file_get_contents($this->file('collections/products/chair/item.txt')));

        $base = $this->baseVersion($app, $form);
        $res  = $this->post($app, '/admin/collections/products/chair/update', ['title' => 'Mine 2', 'slug' => 'chair', 'base_version' => $base], $form);
        self::assertSame(302, $res->getStatusCode());
    }

    // ── Deletes ──────────────────────────────────────────────────────────

    /** The base_version the delete form #$formId at $formPage carries. */
    private function deleteVersion(App $app, string $formPage, string $formId): string
    {
        $html = (string) $this->get($app, $formPage)->getBody();
        self::assertSame(1, preg_match('/<form[^>]*id="' . $formId . '"[^>]*>\s*<input type="hidden" name="base_version" value="([^"]+)"/', $html, $m), 'the delete form carries base_version');
        return $m[1];
    }

    public function testStalePageDeleteIsRefused(): void
    {
        $app  = $this->app();
        $base = $this->deleteVersion($app, '/admin/pages/about/edit', 'delete-page-form');
        self::assertSame(ContentVersion::of($this->file('pages/about/page.txt')), $base);
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout, edited elsewhere");

        $res = $this->post($app, '/admin/pages/about/delete', ['base_version' => $base], '/admin/pages/about/edit');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/pages/about/edit?conflict=delete', $res->getHeaderLine('Location'));
        self::assertFileExists($this->file('pages/about/page.txt'));
        self::assertStringContainsString('delete-conflict', (string) $this->get($app, '/admin/pages/about/edit?conflict=delete')->getBody());

        // From the reloaded form (current version) the delete goes through.
        $base = $this->deleteVersion($app, '/admin/pages/about/edit', 'delete-page-form');
        $res  = $this->post($app, '/admin/pages/about/delete', ['base_version' => $base], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertDirectoryDoesNotExist($this->file('pages/about'));
    }

    public function testDeleteWithoutAVersionIsNotChecked(): void
    {
        $app = $this->app();
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout, edited elsewhere");
        $res = $this->post($app, '/admin/pages/about/delete', [], '/admin/pages');
        self::assertSame(302, $res->getStatusCode());
        self::assertDirectoryDoesNotExist($this->file('pages/about'));
    }

    public function testStaleTranslationDeleteIsRefused(): void
    {
        $app = $this->app(function (TestSite $site) {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/content/pages/about/page.en.txt', "Title: About\n---\nAbout EN\n");
        });
        $form = '/admin/pages/about/edit?lang=en';
        $base = $this->deleteVersion($app, $form, 'delete-translation-form');
        self::assertSame(ContentVersion::of($this->file('pages/about/page.en.txt')), $base);

        // A change to the default text does not block deleting the translation.
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout CS");
        $this->editBehind('pages/about/page.en.txt', 'About EN', 'About EN, theirs');
        $res = $this->post($app, '/admin/pages/about/delete?lang=en', ['base_version' => $base], $form);
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/pages/about/edit?lang=en&conflict=delete', $res->getHeaderLine('Location'));
        self::assertFileExists($this->file('pages/about/page.en.txt'));

        $res = $this->post($app, '/admin/pages/about/delete?lang=en',
            ['base_version' => ContentVersion::of($this->file('pages/about/page.en.txt'))], $form);
        self::assertSame(302, $res->getStatusCode());
        self::assertFileDoesNotExist($this->file('pages/about/page.en.txt'));
        self::assertFileExists($this->file('pages/about/page.txt'));
    }

    public function testStaleItemDeletesAreRefused(): void
    {
        $app = $this->app(function (TestSite $site) {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/content/collections/products/chair/item.en.txt', "Title: Chair EN\n---\n");
        });
        $form = '/admin/collections/products/chair/edit';

        $base = $this->deleteVersion($app, $form . '?lang=en', 'delete-translation-form');
        $this->editBehind('collections/products/chair/item.en.txt', 'Chair EN', 'Chair EN (theirs)');
        $res = $this->post($app, '/admin/collections/products/chair/delete?lang=en', ['base_version' => $base], $form);
        self::assertSame(303, $res->getStatusCode());
        self::assertSame($form . '?lang=en&conflict=delete', $res->getHeaderLine('Location'));
        self::assertFileExists($this->file('collections/products/chair/item.en.txt'));

        $base = $this->deleteVersion($app, $form, 'delete-item-form');
        $this->editBehind('collections/products/chair/item.txt', 'Title: Chair', 'Title: Chair (theirs)');
        $res = $this->post($app, '/admin/collections/products/chair/delete', ['base_version' => $base], $form);
        self::assertSame(303, $res->getStatusCode());
        self::assertSame($form . '?conflict=delete', $res->getHeaderLine('Location'));
        self::assertFileExists($this->file('collections/products/chair/item.txt'));
        self::assertStringContainsString('delete-conflict', (string) $this->get($app, $form . '?conflict=delete')->getBody());

        $base = $this->deleteVersion($app, $form, 'delete-item-form');
        $res  = $this->post($app, '/admin/collections/products/chair/delete', ['base_version' => $base], $form);
        self::assertSame(302, $res->getStatusCode());
        self::assertFileDoesNotExist($this->file('collections/products/chair/item.txt'));
    }

    // ── Drag & drop (reorder / move) ─────────────────────────────────────

    /** data-version of each tree row on the Pages screen, by URL path. */
    private function treeVersions(App $app): array
    {
        $html = (string) $this->get($app, '/admin/pages')->getBody();
        preg_match_all('/<li data-slug="[^"]*"\s+data-url="([^"]+)"[^>]*?data-version="([0-9a-f]+|none)"/', $html, $m, PREG_SET_ORDER);
        return array_column($m, 2, 1);
    }

    private function reorder(App $app, array $data): array
    {
        $res = $this->post($app, '/admin/pages/reorder', $data, '/admin/pages');
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true)];
    }

    public function testReorderWithAStaleVersionIsRefused(): void
    {
        $app = $this->app();
        $v   = $this->treeVersions($app);
        self::assertSame(ContentVersion::of($this->file('pages/about/page.txt')), $v['/about'] ?? null, 'tree rows carry their version');
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout, edited elsewhere");
        $before = (string) file_get_contents($this->file('pages/quiet/page.txt'));

        $versions = ['quiet' => $v['/quiet'], 'about' => $v['/about'], 'blog' => $v['/blog']];
        [$status, $json] = $this->reorder($app, ['parent' => '/', 'order' => ['quiet', 'about', 'blog'], 'versions' => $versions]);
        self::assertSame(409, $status);
        self::assertTrue($json['conflict']);
        self::assertSame(['/about'], $json['pages']);
        self::assertSame($before, (string) file_get_contents($this->file('pages/quiet/page.txt')), 'nothing written');
        self::assertStringContainsString('id="reorder-conflict"', (string) $this->get($app, '/admin/pages')->getBody());

        // Current versions: written, and the new versions come back.
        $v = $this->treeVersions($app);
        [$status, $json] = $this->reorder($app, ['parent' => '/', 'order' => ['quiet', 'about', 'blog'],
            'versions' => ['quiet' => $v['/quiet'], 'about' => $v['/about'], 'blog' => $v['/blog']]]);
        self::assertSame(200, $status);
        self::assertStringContainsString('Sort: 10', (string) file_get_contents($this->file('pages/quiet/page.txt')));
        self::assertSame(ContentVersion::of($this->file('pages/quiet/page.txt')), $json['versions']['quiet']);
    }

    public function testMoveWithAStaleVersionIsRefused(): void
    {
        $app = $this->app();
        $v   = $this->treeVersions($app);
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout, edited elsewhere");

        [$status, $json] = $this->reorder($app, ['parent' => '/blog', 'order' => ['post', 'about'],
            'moved' => ['from' => '/about', 'slug' => 'about'], 'versions' => ['post' => $v['/blog/post'], 'about' => $v['/about']]]);
        self::assertSame(409, $status);
        self::assertTrue($json['conflict']);
        self::assertFileExists($this->file('pages/about/page.txt'));

        // A tree older than a move by someone else: the source is gone.
        rename($this->file('pages/about'), $this->file('pages/blog/about'));
        $app = $this->reboot();
        [$status, $json] = $this->reorder($app, ['parent' => '/', 'order' => ['about'], 'moved' => ['from' => '/about', 'slug' => 'about']]);
        self::assertSame(409, $status);
        self::assertTrue($json['conflict']);
    }

    // ── Saves to a moved / renamed page ──────────────────────────────────

    public function testSaveOfAPageMovedMeanwhile(): void
    {
        $app  = $this->app();
        $base = $this->baseVersion($app, '/admin/pages/about/edit');
        // Someone drags /about under /blog while the form is open (no Sort:
        // written, so the file stays as the form saw it).
        [$status] = $this->reorder($app, ['parent' => '/blog', 'order' => [], 'moved' => ['from' => '/about', 'slug' => 'about']]);
        self::assertSame(200, $status);

        $res  = $this->post($app, '/admin/pages/about/update',
            ['title' => 'Mine', 'slug' => 'about', 'template' => 'page', 'base_version' => $base], '/admin/pages');
        $html = (string) $res->getBody();
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('edit-moved', $html);
        self::assertStringContainsString('/blog/about', $html);
        self::assertStringContainsString('href="/admin/pages/blog/about/edit"', $html);
        self::assertStringContainsString('action="/admin/pages/blog/about/update', $html, 'the form now saves to the new address');
        self::assertStringContainsString('value="Mine"', $html, "the editor's input is kept");
        self::assertStringNotContainsString('name="force_overwrite"', $html, 'the file itself is unchanged');
        self::assertStringNotContainsString('Title: Mine', (string) file_get_contents($this->file('pages/blog/about/page.txt')));

        // Saved again from there (the move left the file as it was).
        $res = $this->post($app, '/admin/pages/blog/about/update',
            ['title' => 'Mine', 'slug' => 'about', 'template' => 'page', 'base_version' => $base], '/admin/pages');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Title: Mine', (string) file_get_contents($this->file('pages/blog/about/page.txt')));
    }

    public function testSaveOfARenamedPageAndItsSubpage(): void
    {
        $app  = $this->app();
        $base     = $this->baseVersion($app, '/admin/pages/blog/post/edit');
        $blogBase = $this->baseVersion($app, '/admin/pages/blog/edit');
        // Someone renames /blog to /news; the editor of /blog/post saves.
        $res = $this->post($app, '/admin/pages/blog/update', ['title' => 'Blog', 'slug' => 'news', 'template' => 'page'], '/admin/pages/blog/edit');
        self::assertSame(302, $res->getStatusCode());

        $res  = $this->post($app, '/admin/pages/blog/post/update',
            ['title' => 'Post 2', 'slug' => 'post', 'template' => 'page', 'base_version' => $base], '/admin/pages');
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('href="/admin/pages/news/post/edit"', (string) $res->getBody());

        // The renamed page's own old form: moved, and its file changed with
        // the rename's save ⇒ the conflict notice too.
        $res  = $this->post($app, '/admin/pages/blog/update',
            ['title' => 'Mine', 'slug' => 'blog', 'template' => 'page', 'base_version' => $blogBase], '/admin/pages');
        $html = (string) $res->getBody();
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('edit-moved', $html);
        self::assertStringContainsString('name="force_overwrite" value="1"', $html);

        // A page deleted (not moved) is still a 404.
        $this->post($app, '/admin/pages/quiet/delete', [], '/admin/pages');
        $res = $this->post($app, '/admin/pages/quiet/update', ['title' => 'Q', 'slug' => 'quiet', 'template' => 'page'], '/admin/pages');
        self::assertSame(404, $res->getStatusCode());
    }

    public function testTranslationSaveOfAPageMovedMeanwhile(): void
    {
        $app = $this->app(function (TestSite $site) {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/content/pages/about/page.en.txt', "Title: About\n---\nAbout EN\n");
        });
        $base = $this->baseVersion($app, '/admin/pages/about/edit?lang=en');
        $this->post($app, '/admin/pages/about/update', ['title' => 'About', 'slug' => 'team', 'template' => 'page'], '/admin/pages/about/edit');

        $res = $this->post($app, '/admin/pages/about/update?lang=en', ['title' => 'Mine', 'base_version' => $base], '/admin/pages');
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('href="/admin/pages/team/edit?lang=en"', (string) $res->getBody());
    }

    public function testSaveOfAnItemRenamedMeanwhile(): void
    {
        $app = $this->app(function (TestSite $site) {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/content/collections/products/chair/item.en.txt', "Title: Chair EN\n---\n");
        });
        $url    = '/admin/collections/products/chair';
        $base   = $this->baseVersion($app, $url . '/edit');
        $baseEn = $this->baseVersion($app, $url . '/edit?lang=en');
        $res    = $this->post($app, $url . '/update', ['title' => 'Chair', 'slug' => 'seat'], $url . '/edit');
        self::assertSame(302, $res->getStatusCode());

        $res  = $this->post($app, $url . '/update', ['title' => 'Mine', 'slug' => 'chair', 'body' => 'My long text', 'base_version' => $base]);
        $html = (string) $res->getBody();
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('edit-moved', $html);
        self::assertStringContainsString('renamed from chair to seat', $html);
        self::assertStringContainsString('href="/admin/collections/products/seat/edit"', $html);
        self::assertStringContainsString('action="/admin/collections/products/seat/update"', $html);
        self::assertStringContainsString('name="slug" value="seat"', $html, 'saving again does not rename it back');
        self::assertStringContainsString('value="Mine"', $html);
        self::assertStringContainsString('My long text', $html);
        self::assertStringContainsString('name="force_overwrite" value="1"', $html, "the rename's save changed the file too");
        self::assertStringContainsString('Title: Chair', (string) file_get_contents($this->file('collections/products/seat/item.txt')));

        // The translation tab: its file only moved along.
        $res  = $this->post($app, $url . '/update?lang=en', ['title' => 'Mine EN', 'base_version' => $baseEn]);
        $html = (string) $res->getBody();
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('href="/admin/collections/products/seat/edit?lang=en"', $html);
        self::assertStringNotContainsString('name="force_overwrite"', $html);

        // Deleted, not renamed: still a 404. A new item at the old slug is that item.
        $this->post($app, '/admin/collections/products/seat/delete', []);
        self::assertSame(404, $this->post($app, $url . '/update', ['title' => 'Mine'])->getStatusCode());
        $this->post($app, '/admin/collections/products/create', ['title' => 'Chair', 'slug' => 'chair']);
        self::assertSame(302, $this->post($app, $url . '/update', ['title' => 'Mine', 'slug' => 'chair'])->getStatusCode());
    }

    public function testVersionHelper(): void
    {
        self::assertSame(ContentVersion::NONE, ContentVersion::of(null));
        self::assertSame(ContentVersion::NONE, ContentVersion::of('/no/such/file'));
        self::assertFalse(ContentVersion::conflicts([], '/no/such/file'));
        self::assertFalse(ContentVersion::conflicts(['base_version' => 'none'], '/no/such/file'));
        self::assertTrue(ContentVersion::conflicts(['base_version' => 'abc'], '/no/such/file'));
        self::assertFalse(ContentVersion::conflicts(['base_version' => 'abc', 'force_overwrite' => '1'], '/no/such/file'));
    }
}
