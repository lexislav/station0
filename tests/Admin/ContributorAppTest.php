<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use Delight\Auth\UserManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;
use Station0\Service\MailerService;
use Station0\Support\Events;
use Station0\Tests\Plugin\BootsApp;

/**
 * Role `contributor` (0.52): writes own drafts and submits them for review,
 * never makes anything live by any route; an editor publishes or returns.
 */
final class ContributorAppTest extends TestCase
{
    use BootsApp;

    private const WRITER = 1;   // contributor
    private const EDITOR = 2;
    private const BOSS   = 3;   // admin
    private const OTHER  = 4;   // another contributor

    /** @var list<array{to: string, subject: string, body: string}> */
    private array $mails = [];
    /** @var list<array{string, array}> */
    private array $events = [];

    private function site(array $plugins = [], ?\Closure $prepare = null): App
    {
        $app = $this->boot($plugins, Role::ADMIN, null, function ($site) use ($prepare): void {
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: published\nAllowedChildTemplates: page\nChildOrder: custom\n---\nBlog\n");
            // Another contributor's draft, a legacy draft (no CreatedBy) and the writer's own draft.
            $site->write('site/content/pages/blog/theirs/page.txt', "Title: Their secret draft\nStatus: draft\nCreatedBy: 4\n---\nzlutoucky kun\n");
            $site->write('site/content/pages/legacy/page.txt', "Title: Legacy draft\nStatus: draft\n---\nOld\n");
            $site->write('site/content/pages/blog/mine/page.txt', "Title: My own draft\nStatus: draft\nCreatedBy: 1\n---\nMine\n");
            $site->write('site/content/collections/products/stool/item.txt', "Title: Stool\nStatus: draft\nCreatedBy: 1\n---\n");
            if ($prepare !== null) {
                $prepare($site);
            }
        });
        $this->get($app, '/admin/profile'); // creates the database
        $pdo  = new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
        $stmt = $pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (?, ?, ?, ?, 1, ?, ?)');
        $stmt->execute([self::WRITER, 'writer@example.com', 'x', 'writer', Role::CONTRIBUTOR, 1700000000]);
        $stmt->execute([self::EDITOR, 'ed@example.com', 'x', 'ed', Role::EDITOR, 1700000000]);
        $stmt->execute([self::BOSS, 'boss@example.com', 'x', 'boss', Role::ADMIN, 1700000000]);
        $stmt->execute([self::OTHER, 'other@example.com', 'x', 'other', Role::CONTRIBUTOR, 1700000000]);
        return $app;
    }

    /** The next request as account $id (a fresh container, like a new PHP request). */
    private function as(int $id, int $role): App
    {
        $app = $this->reboot($role);
        $_SESSION[UserManager::SESSION_FIELD_USER_ID] = $id;
        $_SESSION[UserManager::SESSION_FIELD_EMAIL]   = ['', 'writer@example.com', 'ed@example.com', 'boss@example.com', 'other@example.com'][$id];
        $this->container->set(MailerService::class, new MailerService([], function (string $to, string $subject, string $body): void {
            $this->mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        }));
        $this->container->get(Events::class)->on('*', function (array $payload, string $event): void {
            $this->events[] = [$event, $payload];
        });
        return $app;
    }

    private function writer(): App
    {
        return $this->as(self::WRITER, Role::CONTRIBUTOR);
    }

    private function editor(): App
    {
        return $this->as(self::EDITOR, Role::EDITOR);
    }

    private function file(string $path): string
    {
        return (string) @file_get_contents($this->site->dir . '/site/content/' . $path);
    }

    private function eventNames(): array
    {
        return array_map(fn (array $e): string => $e[0], $this->events);
    }

    private function upload(App $app, string $url, array $data): ResponseInterface
    {
        $html = (string) $this->get($app, '/admin')->getBody();
        preg_match('/name="csrf_name" value="([^"]+)"/', $html, $n);
        preg_match('/name="csrf_value" value="([^"]+)"/', $html, $v);
        $tmp = tempnam(sys_get_temp_dir(), 's0up');
        // 1×1 PNG
        file_put_contents($tmp, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $request = (new ServerRequestFactory())->createServerRequest('POST', $url)
            ->withParsedBody($data + ['csrf_name' => $n[1] ?? '', 'csrf_value' => $v[1] ?? ''])
            ->withUploadedFiles(['file' => new UploadedFile($tmp, 'photo.png', 'image/png', (int) filesize($tmp), UPLOAD_ERR_OK)]);
        return $app->handle($request);
    }

    // ── Creating and submitting ────────────────────────────────────────────

    public function testAContributorCreatesADraftWhateverTheFormPosts(): void
    {
        $this->site();
        $app = $this->writer();
        $res = $this->post($app, '/admin/pages/create', [
            'title' => 'Fresh article', 'parent' => '/blog', 'template' => 'page', 'body' => 'Hello',
            'visibility_status' => 'published', 'visibility_publish_at' => '2026-01-01T10:00',
            'visibility_expire_at' => '2030-01-01T10:00',
        ]);
        self::assertSame(302, $res->getStatusCode());
        $stored = $this->file('pages/blog/fresh-article/page.txt');
        self::assertStringContainsString('Status: draft', $stored);
        self::assertStringContainsString('CreatedBy: 1', $stored);
        self::assertStringNotContainsString('PublishAt', $stored, 'a contributor never schedules');
        self::assertStringNotContainsString('ExpireAt', $stored);
        self::assertSame(404, $this->get($this->reboot(null), '/blog/fresh-article')->getStatusCode());
    }

    public function testSubmittingForReviewMailsTheReviewersAndFiresTheEvent(): void
    {
        $this->site();
        $app = $this->writer();
        $res = $this->post($app, '/admin/pages/blog/mine/update', ['title' => 'My own draft', 'slug' => 'mine', 'review' => 'submit']);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Status: pending', $this->file('pages/blog/mine/page.txt'));
        self::assertContains('page.submitted', $this->eventNames());

        $to = array_column($this->mails, 'to');
        sort($to);
        self::assertSame(['boss@example.com', 'ed@example.com'], $to, 'editors and admins, not contributors, not the author');
        self::assertStringContainsString('Waiting for review: My own draft', $this->mails[0]['subject']);
        self::assertStringContainsString('/admin/pages/blog/mine/edit', $this->mails[0]['body']);

        // In review = not live anywhere.
        self::assertSame(404, $this->get($this->reboot(null), '/blog/mine')->getStatusCode());
    }

    public function testCmdSKeepsTheEntryInReviewAndSaveDraftTakesItBack(): void
    {
        $this->site(prepare: fn ($s) => $s->write('site/content/pages/blog/mine/page.txt', "Title: Mine\nStatus: pending\nCreatedBy: 1\n---\nMine\n"));
        $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Mine', 'slug' => 'mine', 'visibility_status' => 'published']);
        self::assertStringContainsString('Status: pending', $this->file('pages/blog/mine/page.txt'));
        $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Mine', 'slug' => 'mine', 'review' => 'draft']);
        self::assertStringContainsString('Status: draft', $this->file('pages/blog/mine/page.txt'));
        self::assertNotContains('page.returned', $this->eventNames(), 'taking it back is not a return');
    }

    public function testRequiredFieldsAreCheckedWhenSubmitted(): void
    {
        $this->site(prepare: function ($s): void {
            $s->write('site/templates/page.blocks.yaml', "fields:\n  perex: { type: text, label: Perex, required: true }\n");
        });
        $app = $this->writer();
        $res = $this->post($app, '/admin/pages/blog/mine/update', ['title' => 'My own draft', 'slug' => 'mine', 'review' => 'submit', 'fields' => '{}']);
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('Status: draft', $this->file('pages/blog/mine/page.txt'));
        // A draft saves incomplete.
        $res = $this->post($app, '/admin/pages/blog/mine/update', ['title' => 'My own draft', 'slug' => 'mine', 'review' => 'draft', 'fields' => '{}']);
        self::assertSame(302, $res->getStatusCode());
    }

    public function testTheContributorFormHasNoStatusSelectButReviewButtons(): void
    {
        $this->site();
        $html = (string) $this->get($this->writer(), '/admin/pages/blog/mine/edit')->getBody();
        self::assertStringNotContainsString('name="visibility_status"', $html);
        self::assertStringNotContainsString('name="visibility_publish_at"', $html);
        self::assertStringContainsString('name="review" value="submit"', $html);
        self::assertStringContainsString('name="review" value="draft"', $html);
        self::assertStringContainsString('<span class="sidebar-user-role">Contributor</span>', $html);

        // No status select: the client-side required check follows the
        // clicked button, else the stored status (Save draft saves incomplete).
        self::assertStringContainsString('id="visibility-contributor" data-status="draft"', $html);
        self::assertStringContainsString("button[name=\"review\"]", $html);

        $new = (string) $this->get($this->writer(), '/admin/pages/new?parent=/blog')->getBody();
        self::assertStringContainsString('Submit for review', $new);
        self::assertStringContainsString('id="visibility-contributor" data-status="draft"', $new);
    }

    public function testInReviewStaysOutOfSitemapSearchAndNavigation(): void
    {
        $this->site(['seo' => []], function ($s): void {
            $s->write('site/content/pages/blog/mine/page.txt', "Title: Pending zlutoucky\nStatus: pending\nCreatedBy: 1\n---\nzlutoucky\n");
            $s->write('site/content/pages/soon/page.txt', "Title: Soon\nStatus: pending\nPublishAt: 2000-01-01 00:00\nCreatedBy: 1\n---\nSoon\n");
        });
        $app = $this->reboot(null);
        self::assertSame(404, $this->get($app, '/blog/mine')->getStatusCode());
        self::assertSame(404, $this->get($app, '/soon')->getStatusCode(), 'a past PublishAt does not publish an entry in review');
        $sitemap = (string) $this->get($app, '/sitemap.xml')->getBody();
        self::assertStringContainsString('/about', $sitemap);
        self::assertStringNotContainsString('/blog/mine', $sitemap);
        self::assertStringNotContainsString('/soon', $sitemap);

        $pages = $this->container->get(\Station0\Service\ContentRepository::class);
        self::assertNotContains('/blog/mine', array_map(fn ($p) => $p->urlPath, $pages->children('/blog', true)));
        self::assertNotContains('/soon', array_map(fn ($p) => $p->urlPath, $pages->navChildren('/')));
        $search = $this->container->get(\Station0\Service\ContentSearch::class);
        self::assertGreaterThan(0, $search->site('Quiet')['total'], 'the index works');
        self::assertSame(0, $search->site('zlutoucky')['total']);
    }

    public function testTranslationsFollowTheSameRules(): void
    {
        $this->site(prepare: function ($s): void {
            $s->configure(['languages' => ['cs' => [], 'en' => []]]);
            $s->write('site/content/pages/blog/mine/page.en.txt', "Title: Mine EN\nStatus: draft\n---\nMine\n");
            $s->write('site/content/pages/blog/live/page.txt', "Title: Live CS\nStatus: draft\nCreatedBy: 1\n---\nx\n");
            $s->write('site/content/pages/blog/live/page.en.txt', "Title: Live EN\nStatus: published\n---\nx\n");
        });
        // Own draft: the translation saves as a draft or goes into review.
        $res = $this->post($this->writer(), '/admin/pages/blog/mine/update?lang=en', ['title' => 'Mine EN', 'visibility_status' => 'published', 'review' => 'submit']);
        self::assertSame(302, $res->getStatusCode());
        $en = $this->file('pages/blog/mine/page.en.txt');
        self::assertStringContainsString('Status: pending', $en);
        self::assertStringNotContainsString('CreatedBy', $en, 'the author is shared: default file only');
        self::assertContains('page.submitted', $this->eventNames());
        // One published language version makes the whole page an editor's:
        // the author's save becomes a pending revision (0.57), the file stays.
        $cs  = $this->file('pages/blog/live/page.txt');
        self::assertSame(302, $this->post($this->writer(), '/admin/pages/blog/live/update', ['title' => 'Live CS changed', 'slug' => 'live'])->getStatusCode());
        self::assertSame($cs, $this->file('pages/blog/live/page.txt'));
        self::assertStringContainsString('Title: Live CS changed', $this->file('pages/blog/live/page.pending.txt'));
        self::assertSame(403, $this->post($this->writer(), '/admin/pages/blog/live/delete?lang=en', [])->getStatusCode());
        self::assertFileExists($this->site->dir . '/site/content/pages/blog/live/page.en.txt');
    }

    // ── Nothing live by any route ──────────────────────────────────────────

    public function testLiveContentIsReadOnlyForAContributor(): void
    {
        $this->site();
        $about = $this->file('pages/about/page.txt');
        $chair = $this->file('collections/products/chair/item.txt');

        $html = (string) $this->get($this->writer(), '/admin/pages/about/edit')->getBody();
        self::assertStringContainsString('id="read-only-tag"', $html);
        self::assertStringNotContainsString('id="save-btn"', $html);
        self::assertStringNotContainsString('form="delete-page-form"', $html);

        foreach ([
            ['/admin/pages/about/update', ['title' => 'Hacked', 'review' => 'draft']],
            ['/admin/pages/about/update', ['title' => 'Hacked', 'force_overwrite' => '1']],
            ['/admin/pages/about/update', ['title' => 'Hacked', 'retemplate' => '1', 'template' => 'page']],
            ['/admin/pages/about/update', ['title' => 'About', 'slug' => 'renamed']],
            ['/admin/pages/about/delete', []],
            ['/admin/pages/legacy/update', ['title' => 'Not mine']],
            ['/admin/collections/products/chair/update', ['title' => 'Hacked']],
            ['/admin/collections/products/chair/delete', []],
        ] as [$url, $data]) {
            self::assertSame(403, $this->post($this->writer(), $url, $data)->getStatusCode(), $url);
        }
        self::assertSame($about, $this->file('pages/about/page.txt'));
        self::assertSame($chair, $this->file('collections/products/chair/item.txt'));
        self::assertDirectoryExists($this->site->dir . '/site/content/pages/about');
    }

    public function testAContributorCannotReorderMoveOrUploadIntoLiveContent(): void
    {
        $this->site();
        $res = $this->post($this->writer(), '/admin/pages/reorder', ['parent' => '/', 'order' => ['quiet', 'about', 'blog']]);
        self::assertSame(403, $res->getStatusCode());
        $res = $this->post($this->writer(), '/admin/pages/reorder', ['parent' => '/', 'order' => ['mine'], 'moved' => ['from' => '/blog/mine']]);
        self::assertSame(403, $res->getStatusCode());
        self::assertDirectoryExists($this->site->dir . '/site/content/pages/blog/mine');

        self::assertSame(403, $this->upload($this->writer(), '/admin/upload', ['pagePath' => '/about'])->getStatusCode());
        self::assertSame(403, $this->upload($this->writer(), '/admin/upload-collection', ['collectionName' => 'products', 'itemSlug' => 'chair'])->getStatusCode());
        self::assertFileDoesNotExist($this->site->dir . '/site/content/pages/about/photo.png');

        $res = $this->post($this->writer(), '/admin/paste/import', ['urls' => ['https://example.com/a.jpg'], 'pagePath' => '/about']);
        self::assertSame(403, $res->getStatusCode());

        file_put_contents($this->site->dir . '/site/content/pages/about/team.png', 'x');
        $res = $this->post($this->writer(), '/admin/media-meta', ['url' => '/media/about/team.png', 'values' => ['alt' => 'Hacked']]);
        self::assertSame(403, $res->getStatusCode());
        self::assertFileDoesNotExist($this->site->dir . '/site/content/pages/about/_media.yaml');
    }

    public function testUploadsGoIntoTheContributorsOwnDraft(): void
    {
        $this->site();
        $res = $this->upload($this->writer(), '/admin/upload', ['pagePath' => '/blog/mine']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertFileExists($this->site->dir . '/site/content/pages/blog/mine/photo.png');
        $res = $this->upload($this->writer(), '/admin/upload-collection', ['collectionName' => 'products', 'itemSlug' => 'stool']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    public function testAContributorCannotPublishScheduleOrArchiveOwnDrafts(): void
    {
        $this->site();
        foreach ([
            ['visibility_status' => 'published', 'review' => 'publish'],
            ['visibility_status' => 'archived'],
            ['visibility_status' => 'published', 'visibility_publish_at' => '2030-01-01T10:00', 'review' => 'return'],
        ] as $data) {
            $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'My own draft', 'slug' => 'mine'] + $data);
            $stored = $this->file('pages/blog/mine/page.txt');
            self::assertStringContainsString('Status: draft', $stored);
            self::assertStringNotContainsString('PublishAt', $stored);
        }
        $this->post($this->writer(), '/admin/collections/products/stool/update', ['title' => 'Stool', 'visibility_status' => 'published']);
        self::assertStringContainsString('Status: draft', $this->file('collections/products/stool/item.txt'));
    }

    public function testAContributorRenamesAndDeletesOwnDrafts(): void
    {
        $this->site();
        $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'My own draft', 'slug' => 'renamed']);
        self::assertDirectoryExists($this->site->dir . '/site/content/pages/blog/renamed');
        $res = $this->post($this->writer(), '/admin/pages/blog/renamed/delete', []);
        self::assertSame(302, $res->getStatusCode());
        self::assertDirectoryDoesNotExist($this->site->dir . '/site/content/pages/blog/renamed');
    }

    public function testOwnContentIsReadOnlyOnceAnEditorPublishedIt(): void
    {
        $this->site(prepare: fn ($s) => $s->write('site/content/pages/blog/mine/page.txt', "Title: Mine\nStatus: published\nCreatedBy: 1\n---\nMine\n"));
        // A save is a proposed change (0.57, RevisionAppTest), never a write of the live file.
        $live = $this->file('pages/blog/mine/page.txt');
        self::assertSame(302, $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Changed', 'slug' => 'renamed'])->getStatusCode());
        self::assertSame($live, $this->file('pages/blog/mine/page.txt'));
        self::assertDirectoryDoesNotExist($this->site->dir . '/site/content/pages/blog/renamed');
        self::assertSame(403, $this->post($this->writer(), '/admin/pages/blog/mine/delete', [])->getStatusCode());
        $html = (string) $this->get($this->writer(), '/admin/pages/blog/mine/edit')->getBody();
        self::assertStringNotContainsString('id="read-only-tag"', $html);
        self::assertStringContainsString('id="revision"', $html);
        self::assertStringNotContainsString('form="delete-page-form"', $html);
    }

    // ── Other people's drafts are hidden ───────────────────────────────────

    public function testOtherPeoplesDraftsAreHiddenFromAContributor(): void
    {
        $this->site();
        $app = $this->writer();
        self::assertSame(403, $this->get($app, '/admin/pages/blog/theirs/edit')->getStatusCode());
        self::assertSame(403, $this->get($app, '/admin/pages/legacy/edit')->getStatusCode());
        self::assertSame(200, $this->get($app, '/admin/pages/blog/mine/edit')->getStatusCode());
        self::assertSame(200, $this->get($app, '/admin/pages/about/edit')->getStatusCode());

        $tree = (string) $this->get($app, '/admin/pages')->getBody();
        self::assertStringNotContainsString('Legacy draft', $tree);
        self::assertStringContainsString('const noReorder = true;', $tree);
        self::assertStringContainsString('About', $tree);
        $records = (string) $this->get($app, '/admin/pages?view=streams&stream=/blog')->getBody();
        self::assertStringContainsString('My own draft', $records);
        self::assertStringNotContainsString('Their secret draft', $records);

        $search = json_decode((string) $this->get($app, '/admin/search?q=zlutoucky')->getBody(), true);
        self::assertSame([], $search['results']);
        $search = json_decode((string) $this->get($this->editor(), '/admin/search?q=zlutoucky')->getBody(), true);
        self::assertSame(['Their secret draft'], array_column($search['results'], 'title'));

        $items = (string) $this->get($this->writer(), '/admin/collections/products')->getBody();
        self::assertStringContainsString('Stool', $items);
        self::assertStringContainsString('Chair', $items);
    }

    public function testAContributorPreviewsOnlyOwnDrafts(): void
    {
        $this->site();
        self::assertSame(200, $this->get($this->writer(), '/blog/mine')->getStatusCode());
        self::assertSame(404, $this->get($this->writer(), '/blog/theirs')->getStatusCode());
        self::assertSame(200, $this->get($this->editor(), '/blog/theirs')->getStatusCode());
    }

    // ── The editor's side ──────────────────────────────────────────────────

    public function testAnEditorPublishesAPendingPageAndTheAuthorIsTold(): void
    {
        $this->site(prepare: fn ($s) => $s->write('site/content/pages/blog/mine/page.txt', "Title: My own draft\nStatus: pending\nCreatedBy: 1\n---\nMine\n"));
        $app  = $this->editor();
        $html = (string) $this->get($app, '/admin/pages/blog/mine/edit')->getBody();
        self::assertStringContainsString('id="review-card"', $html);
        self::assertStringContainsString('<option value="pending" selected>', $html);

        $res = $this->post($app, '/admin/pages/blog/mine/update', ['title' => 'My own draft', 'slug' => 'mine', 'visibility_status' => 'pending', 'review' => 'publish']);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Status: published', $this->file('pages/blog/mine/page.txt'));
        self::assertStringContainsString('CreatedBy: 1', $this->file('pages/blog/mine/page.txt'), 'the author stays');
        self::assertContains('page.approved', $this->eventNames());
        self::assertCount(1, $this->mails);
        self::assertSame('writer@example.com', $this->mails[0]['to']);
        self::assertStringContainsString('Published: My own draft', $this->mails[0]['subject']);
        self::assertSame(200, $this->get($this->reboot(null), '/blog/mine')->getStatusCode());
    }

    public function testAnEditorReturnsAPageWithANote(): void
    {
        $this->site(prepare: fn ($s) => $s->write('site/content/pages/blog/mine/page.txt', "Title: My own draft\nStatus: pending\nCreatedBy: 1\n---\nMine\n"));
        $this->post($this->editor(), '/admin/pages/blog/mine/update', [
            'title' => 'My own draft', 'slug' => 'mine', 'visibility_status' => 'pending', 'review' => 'return', 'review_note' => "Please add a photo.\n<b>Thanks</b>",
        ]);
        $stored = $this->file('pages/blog/mine/page.txt');
        self::assertStringContainsString('Status: draft', $stored);
        self::assertStringContainsString('ReviewNote: Please add a photo. <b>Thanks</b>', $stored);
        self::assertContains('page.returned', $this->eventNames());
        self::assertCount(1, $this->mails);
        self::assertStringContainsString('Returned for changes: My own draft', $this->mails[0]['subject']);
        self::assertStringContainsString('Please add a photo. &lt;b&gt;Thanks&lt;/b&gt;', $this->mails[0]['body']);

        // The author sees the note; submitting again clears it.
        $html = (string) $this->get($this->writer(), '/admin/pages/blog/mine/edit')->getBody();
        self::assertStringContainsString('Returned for changes:', $html);
        self::assertStringContainsString('Please add a photo. &lt;b&gt;Thanks&lt;/b&gt;', $html);
        $dash = (string) $this->get($this->writer(), '/admin')->getBody();
        self::assertStringContainsString('id="my-drafts"', $dash);
        self::assertStringContainsString('My own draft', $dash);
        $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'My own draft', 'slug' => 'mine', 'review' => 'submit']);
        self::assertStringNotContainsString('ReviewNote', $this->file('pages/blog/mine/page.txt'));
    }

    public function testTheReviewQueueOnTheDashboardAndInTheSidebar(): void
    {
        $this->site(prepare: function ($s): void {
            $s->write('site/content/pages/blog/mine/page.txt', "Title: My own draft\nStatus: pending\nCreatedBy: 1\n---\nMine\n");
            $s->write('site/content/collections/products/stool/item.txt', "Title: Stool\nStatus: pending\nCreatedBy: 1\n---\n");
        });
        $html = (string) $this->get($this->editor(), '/admin')->getBody();
        self::assertStringContainsString('id="review-queue"', $html);
        self::assertStringContainsString('/admin/pages/blog/mine/edit', $html);
        self::assertStringContainsString('/admin/collections/products/stool/edit', $html);
        self::assertMatchesRegularExpression('#<span class="sidebar-badge" id="review-count"[^>]*>2</span>#', $html);

        $mine = (string) $this->get($this->writer(), '/admin')->getBody();
        self::assertStringNotContainsString('id="review-count"', $mine);
        self::assertStringNotContainsString('id="review-queue"', $mine);
    }

    public function testCollectionItemsGoThroughTheSameReview(): void
    {
        $this->site();
        $res = $this->post($this->writer(), '/admin/collections/products/create', [
            'title' => 'Bench', 'visibility_status' => 'published', 'review' => 'submit',
        ]);
        self::assertSame(302, $res->getStatusCode());
        $stored = $this->file('collections/products/bench/item.txt');
        self::assertStringContainsString('Status: pending', $stored);
        self::assertStringContainsString('CreatedBy: 1', $stored);
        self::assertContains('collection.item.submitted', $this->eventNames());

        $this->mails = [];
        $this->post($this->editor(), '/admin/collections/products/bench/update', ['title' => 'Bench', 'review' => 'publish']);
        self::assertStringContainsString('Status: published', $this->file('collections/products/bench/item.txt'));
        self::assertContains('collection.item.approved', $this->eventNames());
        self::assertSame(['writer@example.com'], array_column($this->mails, 'to'));
    }

    public function testEditorsStillSaveAsBefore(): void
    {
        $this->site();
        $this->post($this->editor(), '/admin/pages/create', ['title' => 'Editor page', 'parent' => '/', 'visibility_status' => 'published']);
        $stored = $this->file('pages/editor-page/page.txt');
        self::assertStringContainsString('Status: published', $stored);
        self::assertStringContainsString('CreatedBy: 2', $stored);
        self::assertNotContains('page.submitted', $this->eventNames());
        self::assertSame([], $this->mails);
    }

    // ── Admin areas outside content stay closed ────────────────────────────

    public function testToolsAndSettingsStayClosedToAContributor(): void
    {
        $this->site(['redirects' => [], 'seo' => []]);
        $app = $this->writer();
        foreach (['/admin/settings', '/admin/users', '/admin/redirects', '/admin/seo/resolve?path=/about'] as $url) {
            self::assertSame(403, $this->get($app, $url)->getStatusCode(), $url);
        }
        $html = (string) $this->get($app, '/admin')->getBody();
        self::assertStringNotContainsString('data-nav="users"', $html);
        self::assertStringNotContainsString('data-nav="plugin-redirects"', $html);
    }

    public function testAdminsAndChiefEditorsGiveTheRole(): void
    {
        $this->site();
        $form = (string) $this->get($this->as(self::BOSS, Role::ADMIN), '/admin/users/new')->getBody();
        self::assertStringContainsString('<option value="contributor">Contributor</option>', $form);
        $form = (string) $this->get($this->as(self::BOSS, Role::SUPER_EDITOR), '/admin/users/new')->getBody();
        self::assertStringContainsString('<option value="contributor">Contributor</option>', $form);
    }
}
