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
use Station0\Service\ContentRepository;
use Station0\Service\MailerService;
use Station0\Support\ContentVersion;
use Station0\Support\Events;
use Station0\Support\Revision;
use Station0\Tests\Plugin\BootsApp;

/**
 * Pending revisions (0.57): a contributor proposes a change to their own
 * live page / item; the live file stays until an editor publishes it.
 */
final class RevisionAppTest extends TestCase
{
    use BootsApp;

    private const WRITER = 1;   // contributor, author of /blog/mine and products/stool
    private const EDITOR = 2;
    private const OTHER  = 3;   // another contributor

    /** @var list<array{to: string, subject: string, body: string}> */
    private array $mails = [];
    /** @var list<array{string, array}> */
    private array $events = [];

    private const LIVE = "Title: My article\nStatus: published\nCreatedBy: 1\nSort: 5\n---\nOld text about cats.\n";

    private function site(?\Closure $prepare = null, array $plugins = []): App
    {
        $app = $this->boot($plugins, Role::ADMIN, null, function ($site) use ($prepare): void {
            $site->write('site/content/pages/blog/mine/page.txt', self::LIVE);
            $site->write('site/content/collections/products/stool/item.txt', "Title: Stool\nStatus: published\nCreatedBy: 1\n---\nA stool.\n");
            if ($prepare !== null) {
                $prepare($site);
            }
        });
        $this->get($app, '/admin/profile'); // creates the database
        $pdo  = new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
        $stmt = $pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (?, ?, ?, ?, 1, ?, ?)');
        $stmt->execute([self::WRITER, 'writer@example.com', 'x', 'writer', Role::CONTRIBUTOR, 1700000000]);
        $stmt->execute([self::EDITOR, 'ed@example.com', 'x', 'ed', Role::EDITOR, 1700000000]);
        $stmt->execute([self::OTHER, 'other@example.com', 'x', 'other', Role::CONTRIBUTOR, 1700000000]);
        return $app;
    }

    private function as(int $id, int $role): App
    {
        $app = $this->reboot($role);
        $_SESSION[UserManager::SESSION_FIELD_USER_ID] = $id;
        $_SESSION[UserManager::SESSION_FIELD_EMAIL]   = ['', 'writer@example.com', 'ed@example.com', 'other@example.com'][$id];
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

    private function path(string $path): string
    {
        return $this->site->dir . '/site/content/' . $path;
    }

    private function file(string $path): string
    {
        return (string) @file_get_contents($this->path($path));
    }

    /** @return list<array{string, array}> */
    private function eventsNamed(string $name): array
    {
        return array_values(array_filter($this->events, fn (array $e): bool => $e[0] === $name));
    }

    private function propose(string $title = 'My better article', string $body = 'New text about cats.', string $review = 'submit'): ResponseInterface
    {
        return $this->post($this->writer(), '/admin/pages/blog/mine/update', [
            'title' => $title, 'body' => $body, 'slug' => 'renamed', 'template' => 'other',
            'visibility_status' => 'archived', 'review' => $review,
        ]);
    }

    // ── Proposing ──────────────────────────────────────────────────────────

    public function testAContributorProposesAChangeAndTheLivePageStays(): void
    {
        $this->site();
        $res = $this->propose();
        self::assertSame(302, $res->getStatusCode());
        self::assertStringEndsWith('/admin/pages/blog/mine/edit#revision', $res->getHeaderLine('Location'));

        self::assertSame(self::LIVE, $this->file('pages/blog/mine/page.txt'), 'the live file is untouched');
        $rev = Revision::read($this->path('pages/blog/mine/page.pending.txt'));
        self::assertNotNull($rev);
        self::assertSame('pending', $rev['state']);
        self::assertSame(self::WRITER, $rev['by']);
        self::assertSame(ContentVersion::of($this->path('pages/blog/mine/page.txt')), $rev['base']);
        self::assertSame('My better article', $rev['meta']['title']);
        self::assertSame('New text about cats.', trim($rev['body']));
        self::assertArrayNotHasKey('status', $rev['meta'], 'structure and visibility stay live');
        self::assertArrayNotHasKey('createdby', $rev['meta']);
        self::assertDirectoryDoesNotExist($this->path('pages/blog/renamed'), 'no rename from a proposal');

        // The public page still shows the live version.
        $public = (string) $this->get($this->reboot(null), '/blog/mine')->getBody();
        self::assertStringContainsString('My article', $public);
        self::assertStringNotContainsString('better', $public);

        // Reviewers are told, with the revision wording.
        $submitted = $this->eventsNamed('page.submitted');
        self::assertCount(1, $submitted);
        self::assertTrue($submitted[0][1]['revision']);
        self::assertSame(['ed@example.com'], array_column($this->mails, 'to'));
        self::assertStringContainsString('Change waiting for review: My better article', $this->mails[0]['subject']);
    }

    public function testTheReviewerSeesTheChangedFieldsOfABlock(): void
    {
        $this->site(function ($s): void {
            $s->write('site/templates/blocks/quote/schema.yaml', "label: Quotation\nfields:\n  text: { type: textarea, label: Words }\n  author: { type: text, label: Author }\n  big: { type: boolean, label: Large }\n");
            $s->write('site/templates/page.blocks.yaml', "fields:\n  size: { type: select, label: Size, options: { s: Small, l: Large one } }\n");
            $s->write('site/content/pages/blog/mine/page.txt', "Title: My article\nStatus: published\nCreatedBy: 1\nSize: s\n---\n- type: quote\n  text: 'Good coffee: no sugar.'\n  author: Tom\n");
        });
        $this->post($this->writer(), '/admin/pages/blog/mine/update', [
            'title' => 'My article', 'review' => 'submit', 'fields' => '{"size":"l"}',
            'body'  => "- type: text\n  body: Intro\n- type: quote\n  text: 'Good coffee: no milk.'\n  author: Tom\n  big: true\n",
        ]);
        $html = (string) $this->get($this->editor(), '/admin/pages/blog/mine/edit')->getBody();
        $card = preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('~^.*?<dl class="revision-diff">(.*?)</details>.*$~s', '$1', $html), '<del><ins>'));
        self::assertSame('Size <del>Small</del> → <ins>Large one</ins> Block 1 · Text added <ins>Intro</ins> '
            . 'Block 2 · Quotation Words Good coffee: no <del>sugar.</del><ins>milk.</ins> Large <del>no</del> → <ins>yes</ins>', trim((string) $card));
        self::assertStringContainsString('<span class="tag subtle">3</span></summary>', $html);
    }

    public function testTheAuthorsFormOpensTheRevision(): void
    {
        $this->site();
        $this->propose(review: 'draft');
        self::assertCount(0, $this->eventsNamed('page.submitted'), 'a draft proposal is not submitted');

        $html = (string) $this->get($this->writer(), '/admin/pages/blog/mine/edit')->getBody();
        self::assertStringContainsString('value="My better article"', $html);
        self::assertStringContainsString('id="revision"', $html);
        self::assertStringContainsString('name="review" value="submit"', $html);
        self::assertStringNotContainsString('id="read-only-tag"', $html);
        self::assertStringNotContainsString('<input type="text" name="slug"', $html, 'no address change in a proposal');
        self::assertStringNotContainsString('id="template-select"', $html);
        self::assertStringNotContainsString('form="delete-page-form"', $html);
        self::assertStringContainsString('id="revision-discard"', $html);
        $version = ContentVersion::of($this->path('pages/blog/mine/page.pending.txt'));
        self::assertStringContainsString('name="base_version" value="' . $version . '"', $html);

        // Saving again keeps the state (Cmd+S); Submit sends it.
        $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Third take', 'body' => 'x', 'base_version' => $version]);
        self::assertSame('draft', Revision::read($this->path('pages/blog/mine/page.pending.txt'))['state']);
        $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Third take', 'body' => 'x', 'review' => 'submit']);
        self::assertSame('pending', Revision::read($this->path('pages/blog/mine/page.pending.txt'))['state']);
        self::assertCount(1, $this->eventsNamed('page.submitted'));
    }

    public function testTwoTabsOfTheSameProposalConflict(): void
    {
        $this->site();
        $html = (string) $this->get($this->writer(), '/admin/pages/blog/mine/edit')->getBody();
        preg_match('/name="base_version" value="([^"]+)"/', $html, $m);
        $base = $m[1];
        self::assertSame(ContentVersion::of($this->path('pages/blog/mine/page.txt')), $base, 'no revision yet: the live version');

        // Tab 1 saves; tab 2, opened before, is refused (409) with "overwrite anyway".
        self::assertSame(302, $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Tab one', 'body' => 'a', 'base_version' => $base])->getStatusCode());
        $res = $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Tab two', 'body' => 'b', 'base_version' => $base]);
        self::assertSame(409, $res->getStatusCode());
        self::assertSame('Tab one', Revision::read($this->path('pages/blog/mine/page.pending.txt'))['meta']['title']);
        $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Tab two', 'body' => 'b', 'base_version' => $base, 'force_overwrite' => '1']);
        self::assertSame('Tab two', Revision::read($this->path('pages/blog/mine/page.pending.txt'))['meta']['title']);
    }

    public function testRequiredFieldsAreCheckedWhenTheProposalIsSubmitted(): void
    {
        $this->site(fn ($s) => $s->write('site/templates/page.blocks.yaml', "fields:\n  perex: { type: text, label: Perex, required: true }\n"));
        $res = $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'T', 'body' => 'x', 'review' => 'submit', 'fields' => '{}']);
        self::assertSame(422, $res->getStatusCode());
        self::assertFileDoesNotExist($this->path('pages/blog/mine/page.pending.txt'));
        $res = $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'T', 'body' => 'x', 'review' => 'draft', 'fields' => '{}']);
        self::assertSame(302, $res->getStatusCode());
        $res = $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'T', 'body' => 'x', 'review' => 'submit', 'fields' => '{"perex":"Hello"}']);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Perex: Hello', $this->file('pages/blog/mine/page.pending.txt'));
    }

    public function testOnlyTheAuthorProposesOthersStayReadOnly(): void
    {
        $this->site();
        $about = $this->file('pages/about/page.txt');
        self::assertSame(403, $this->post($this->writer(), '/admin/pages/about/update', ['title' => 'Hacked'])->getStatusCode());
        self::assertSame(403, $this->post($this->as(self::OTHER, Role::CONTRIBUTOR), '/admin/pages/blog/mine/update', ['title' => 'Hacked'])->getStatusCode());
        self::assertSame($about, $this->file('pages/about/page.txt'));
        self::assertFileDoesNotExist($this->path('pages/about/page.pending.txt'));
        self::assertFileDoesNotExist($this->path('pages/blog/mine/page.pending.txt'));
        $html = (string) $this->get($this->as(self::OTHER, Role::CONTRIBUTOR), '/admin/pages/blog/mine/edit')->getBody();
        self::assertStringContainsString('id="read-only-tag"', $html);
        self::assertStringNotContainsString('id="revision"', $html);
    }

    // ── Invisible to everything but the review ─────────────────────────────

    public function testIndexesSearchSitemapAndMediaNeverSeeTheRevision(): void
    {
        // `article.txt` without an article.twig: the content file is picked by
        // name, and `article.pending.txt` sorts first — it must never win.
        $this->site(function ($s): void {
            $s->write('site/content/pages/notes/article.txt', "Title: Notes\nStatus: published\nCreatedBy: 1\n---\nPlain notes.\n");
        }, ['seo' => []]);
        $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Zlutoucky kun', 'body' => 'zlutoucky kun upel', 'review' => 'submit']);
        $this->post($this->writer(), '/admin/pages/notes/update', ['title' => 'Zlutoucky notes', 'body' => 'zlutoucky', 'review' => 'submit']);
        $this->post($this->writer(), '/admin/collections/products/stool/update', ['title' => 'Zlutoucky stool', 'body' => 'zlutoucky']);
        self::assertFileExists($this->path('pages/notes/article.pending.txt'));
        self::assertFileExists($this->path('collections/products/stool/item.pending.txt'));

        $app   = $this->reboot(null);
        $pages = $this->container->get(ContentRepository::class);
        self::assertStringEndsWith('/notes/article.txt', $pages->find('/notes')->filePath);
        self::assertSame('Notes', $pages->find('/notes')->title);
        self::assertSame('My article', $pages->find('/blog/mine')->title);
        foreach ($this->log->getRecords() as $record) {
            self::assertStringNotContainsString('Several .txt files', $record->message);
        }
        self::assertSame(0, $this->container->get(\Station0\Service\ContentSearch::class)->site('zlutoucky')['total']);
        $sitemap = (string) $this->get($app, '/sitemap.xml')->getBody();
        self::assertStringContainsString('/notes', $sitemap);
        self::assertStringNotContainsString('pending', $sitemap);
        self::assertSame('Stool', $this->container->get(\Station0\Service\CollectionRepository::class)->find('products', 'stool')->title);

        foreach (['/media/blog/mine/page.pending.txt', '/media/notes/article.pending.txt', '/media/_collections/products/stool/item.pending.txt'] as $url) {
            self::assertSame(404, $this->get($this->reboot(null), $url)->getStatusCode(), $url);
        }
    }

    public function testUploadsGoNextToTheRevisedEntryButNotUnderARevisionName(): void
    {
        $this->site();
        self::assertSame(200, $this->upload($this->writer(), '/admin/upload', ['pagePath' => '/blog/mine'], 'photo.png')->getStatusCode());
        self::assertFileExists($this->path('pages/blog/mine/photo.png'));
        self::assertSame(200, $this->upload($this->writer(), '/admin/upload-collection', ['collectionName' => 'products', 'itemSlug' => 'stool'], 'photo.png')->getStatusCode());
        // An upload never lands under an item's revision name (stored as another name).
        $this->upload($this->editor(), '/admin/upload-collection', ['collectionName' => 'products', 'itemSlug' => 'stool'], 'item.pending.en.txt', 'text/plain', 'Title: x');
        self::assertFileDoesNotExist($this->path('collections/products/stool/item.pending.en.txt'));
        // Image defaults (_media.yaml) are live data: still the editors'.
        $res = $this->post($this->writer(), '/admin/media-meta', ['url' => '/media/blog/mine/photo.png', 'values' => ['alt' => 'x']]);
        self::assertSame(403, $res->getStatusCode());
    }

    // ── Review ─────────────────────────────────────────────────────────────

    public function testAnEditorSeesTheDiffAndPublishesTheRevision(): void
    {
        $this->site();
        $this->propose();
        $this->mails = $this->events = [];

        $html = (string) $this->get($this->editor(), '/admin/pages/blog/mine/edit')->getBody();
        self::assertStringContainsString('id="revision"', $html);
        self::assertStringContainsString('id="revision-publish"', $html);
        self::assertStringContainsString('<del>Old</del><ins>New</ins> text about cats.', $html, 'a word diff of the body');
        self::assertStringContainsString('value="My article"', $html, 'the form itself is the live page');
        $version = ContentVersion::of($this->path('pages/blog/mine/page.pending.txt'));
        self::assertStringContainsString('name="revision_version" value="' . $version . '"', $html);

        $res = $this->post($this->editor(), '/admin/pages/blog/mine/revision', ['revision_action' => 'publish', 'revision_version' => $version]);
        self::assertSame(303, $res->getStatusCode());
        self::assertStringEndsWith('/admin/pages/blog/mine/edit?revision=published#revision', $res->getHeaderLine('Location'));

        $live = $this->file('pages/blog/mine/page.txt');
        self::assertStringContainsString('Title: My better article', $live);
        self::assertStringContainsString('New text about cats.', $live);
        self::assertStringContainsString('Status: published', $live, 'visibility stays');
        self::assertStringContainsString('CreatedBy: 1', $live);
        self::assertStringContainsString('Sort: 5', $live, 'structure stays');
        self::assertFileDoesNotExist($this->path('pages/blog/mine/page.pending.txt'));
        self::assertCount(1, $this->eventsNamed('page.saved'));
        $approved = $this->eventsNamed('page.approved');
        self::assertCount(1, $approved);
        self::assertTrue($approved[0][1]['revision']);
        self::assertSame(['writer@example.com'], array_column($this->mails, 'to'));
        self::assertStringContainsString('Change published: My better article', $this->mails[0]['subject']);
        self::assertStringContainsString('My better article', (string) $this->get($this->reboot(null), '/blog/mine')->getBody());
        self::assertStringContainsString('id="revision-notice"', (string) $this->get($this->editor(), '/admin/pages/blog/mine/edit?revision=published')->getBody());
    }

    public function testReturnKeepsTheRevisionWithANote(): void
    {
        $this->site();
        $this->propose();
        $this->mails = [];
        $res = $this->post($this->editor(), '/admin/pages/blog/mine/revision', ['revision_action' => 'return', 'review_note' => "Shorter title,\nplease."]);
        self::assertSame(303, $res->getStatusCode());
        $rev = Revision::read($this->path('pages/blog/mine/page.pending.txt'));
        self::assertSame('draft', $rev['state']);
        self::assertSame('Shorter title, please.', $rev['note']);
        self::assertSame('My better article', $rev['meta']['title'], 'the proposal is kept');
        self::assertSame(self::LIVE, $this->file('pages/blog/mine/page.txt'));
        self::assertCount(1, $this->eventsNamed('page.returned'));
        self::assertStringContainsString('Change returned: My article', $this->mails[0]['subject']);

        $html = (string) $this->get($this->writer(), '/admin/pages/blog/mine/edit')->getBody();
        self::assertStringContainsString('Shorter title, please.', $html);
        self::assertStringContainsString('value="My better article"', $html);
        $dash = (string) $this->get($this->writer(), '/admin')->getBody();
        self::assertStringContainsString('id="my-drafts"', $dash);
        self::assertStringContainsString('revision-tag', $dash);

        // Submitting again clears the note.
        $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Better', 'body' => 'x', 'review' => 'submit']);
        self::assertNull(Revision::read($this->path('pages/blog/mine/page.pending.txt'))['note']);
    }

    public function testPublishingConflictsWhenTheLivePageChangedMeanwhile(): void
    {
        $this->site();
        $this->propose();
        // An editor (or a deploy) changes the live file after the proposal began.
        $changed = str_replace('Old text', 'Edited text', self::LIVE);
        file_put_contents($this->path('pages/blog/mine/page.txt'), $changed);

        $html = (string) $this->get($this->editor(), '/admin/pages/blog/mine/edit')->getBody();
        self::assertStringContainsString('revision-stale', $html);

        $res = $this->post($this->editor(), '/admin/pages/blog/mine/revision', ['revision_action' => 'publish']);
        self::assertStringEndsWith('?revision=conflict#revision', $res->getHeaderLine('Location'));
        self::assertSame($changed, $this->file('pages/blog/mine/page.txt'), 'nothing published');
        self::assertFileExists($this->path('pages/blog/mine/page.pending.txt'));
        self::assertCount(0, $this->eventsNamed('page.approved'));
        $html = (string) $this->get($this->editor(), '/admin/pages/blog/mine/edit?revision=conflict')->getBody();
        self::assertStringContainsString('id="revision-force"', $html);

        // "Publish anyway".
        $this->post($this->editor(), '/admin/pages/blog/mine/revision', ['revision_action' => 'force-publish']);
        self::assertStringContainsString('Title: My better article', $this->file('pages/blog/mine/page.txt'));
        self::assertFileDoesNotExist($this->path('pages/blog/mine/page.pending.txt'));
    }

    public function testPublishingConflictsWhenTheRevisionChangedSinceTheEditorLooked(): void
    {
        $this->site();
        $this->propose();
        $seen = ContentVersion::of($this->path('pages/blog/mine/page.pending.txt'));
        $this->post($this->writer(), '/admin/pages/blog/mine/update', ['title' => 'Changed again', 'body' => 'x']);
        $res = $this->post($this->editor(), '/admin/pages/blog/mine/revision', ['revision_action' => 'publish', 'revision_version' => $seen]);
        self::assertStringEndsWith('?revision=conflict#revision', $res->getHeaderLine('Location'));
        self::assertSame(self::LIVE, $this->file('pages/blog/mine/page.txt'));
    }

    public function testADraftProposalCannotBePublished(): void
    {
        $this->site();
        $this->propose(review: 'draft');
        $this->post($this->writer(), '/admin/collections/products/stool/update', ['title' => 'Stool v2', 'body' => 'x', 'review' => 'draft']);
        $stool = $this->file('collections/products/stool/item.txt');
        foreach (['publish', 'force-publish'] as $action) {
            $res = $this->post($this->editor(), '/admin/pages/blog/mine/revision', ['revision_action' => $action]);
            self::assertStringEndsWith('?revision=unsubmitted#revision', $res->getHeaderLine('Location'));
            $res = $this->post($this->editor(), '/admin/collections/products/stool/revision', ['revision_action' => $action]);
            self::assertStringEndsWith('?revision=unsubmitted#revision', $res->getHeaderLine('Location'));
        }
        self::assertSame(self::LIVE, $this->file('pages/blog/mine/page.txt'));
        self::assertSame($stool, $this->file('collections/products/stool/item.txt'));
        self::assertFileExists($this->path('pages/blog/mine/page.pending.txt'));
        self::assertCount(0, $this->eventsNamed('page.approved'));

        $html = (string) $this->get($this->editor(), '/admin/pages/blog/mine/edit?revision=unsubmitted')->getBody();
        self::assertStringContainsString('revision-refused', $html);
        // The conflict notice offers "Publish anyway" only for a submitted proposal.
        $html = (string) $this->get($this->editor(), '/admin/pages/blog/mine/edit?revision=conflict')->getBody();
        self::assertStringNotContainsString('id="revision-force"', $html);
    }

    public function testAProposalWithRequiredGapsCannotBePublished(): void
    {
        $this->site();
        $this->propose();
        $this->post($this->writer(), '/admin/collections/products/stool/update', ['title' => 'Stool v2', 'body' => 'x', 'review' => 'submit']);
        // The fields became required after the proposals were submitted.
        $this->site->write('site/templates/page.blocks.yaml', "fields:\n  perex: { type: text, label: Perex, required: true }\n");
        $this->site->write('site/content/collections/products/_collection.yaml', "fields:\n  brand: { type: text, label: Brand, required: true }\n");
        $stool = $this->file('collections/products/stool/item.txt');
        foreach (['publish', 'force-publish'] as $action) {
            $res = $this->post($this->editor(), '/admin/pages/blog/mine/revision', ['revision_action' => $action]);
            self::assertStringEndsWith('?revision=incomplete#revision', $res->getHeaderLine('Location'));
            $res = $this->post($this->editor(), '/admin/collections/products/stool/revision', ['revision_action' => $action]);
            self::assertStringEndsWith('?revision=incomplete#revision', $res->getHeaderLine('Location'));
        }
        self::assertSame(self::LIVE, $this->file('pages/blog/mine/page.txt'));
        self::assertSame($stool, $this->file('collections/products/stool/item.txt'));
        $html = (string) $this->get($this->editor(), '/admin/pages/blog/mine/edit?revision=incomplete')->getBody();
        self::assertStringContainsString('revision-refused', $html);
        self::assertStringContainsString('<strong>Perex</strong>', $html, 'the card names the gap');
        self::assertStringContainsString('The proposal cannot be published', $html);
        self::assertStringNotContainsString('save as a draft', $html, 'that would unpublish the live page');
    }

    public function testAProposalPostedToARenamedEntryIsKept(): void
    {
        $this->site();
        $this->post($this->editor(), '/admin/pages/blog/mine/update', ['title' => 'My article', 'slug' => 'moved', 'body' => 'Old text about cats.', 'visibility_status' => 'published']);
        $this->post($this->editor(), '/admin/collections/products/stool/update', ['title' => 'Stool', 'slug' => 'seat', 'body' => 'A stool.', 'visibility_status' => 'published']);
        $res = $this->propose();
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('value="My better article"', (string) $res->getBody());
        $res = $this->post($this->writer(), '/admin/collections/products/stool/update', ['title' => 'Stool v2', 'body' => 'Better.', 'review' => 'submit']);
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('value="Stool v2"', (string) $res->getBody());
        self::assertFileDoesNotExist($this->path('pages/blog/moved/page.pending.txt'));
        self::assertFileDoesNotExist($this->path('collections/products/seat/item.pending.txt'));
    }

    public function testDiscardAndWhoMayActOnARevision(): void
    {
        $this->site();
        $this->propose();
        // The author can't publish or return their own proposal; another contributor can't discard it.
        self::assertSame(403, $this->post($this->writer(), '/admin/pages/blog/mine/revision', ['revision_action' => 'publish'])->getStatusCode());
        self::assertSame(403, $this->post($this->writer(), '/admin/pages/blog/mine/revision', ['revision_action' => 'return'])->getStatusCode());
        self::assertSame(403, $this->post($this->as(self::OTHER, Role::CONTRIBUTOR), '/admin/pages/blog/mine/revision', ['revision_action' => 'discard'])->getStatusCode());
        self::assertSame(self::LIVE, $this->file('pages/blog/mine/page.txt'));

        $res = $this->post($this->writer(), '/admin/pages/blog/mine/revision', ['revision_action' => 'discard']);
        self::assertSame(303, $res->getStatusCode());
        self::assertFileDoesNotExist($this->path('pages/blog/mine/page.pending.txt'));
        self::assertSame(self::LIVE, $this->file('pages/blog/mine/page.txt'));
        // Gone: a second action says so.
        self::assertStringEndsWith('?revision=gone#revision', $this->post($this->editor(), '/admin/pages/blog/mine/revision', ['revision_action' => 'publish'])->getHeaderLine('Location'));

        $this->propose();
        $this->post($this->editor(), '/admin/pages/blog/mine/revision', ['revision_action' => 'discard']);
        self::assertFileDoesNotExist($this->path('pages/blog/mine/page.pending.txt'));
    }

    public function testTheQueueListsRevisionsNextToPendingEntries(): void
    {
        $this->site(fn ($s) => $s->write('site/content/pages/blog/draft/page.txt', "Title: Draft in review\nStatus: pending\nCreatedBy: 1\n---\nx\n"));
        $this->propose();
        $this->post($this->writer(), '/admin/collections/products/stool/update', ['title' => 'Stool v2', 'body' => 'Better.', 'review' => 'submit']);

        $html = (string) $this->get($this->editor(), '/admin')->getBody();
        self::assertStringContainsString('id="review-queue"', $html);
        self::assertStringContainsString('Draft in review', $html);
        self::assertStringContainsString('My better article', $html);
        self::assertStringContainsString('/admin/pages/blog/mine/edit#revision', $html);
        self::assertStringContainsString('/admin/collections/products/stool/edit#revision', $html);
        self::assertMatchesRegularExpression('#<span class="sidebar-badge" id="review-count"[^>]*>3</span>#', $html);
    }

    // ── Collection items and translations ──────────────────────────────────

    public function testCollectionItemsTakeRevisionsTheSameWay(): void
    {
        $this->site();
        $live = $this->file('collections/products/stool/item.txt');
        $res  = $this->post($this->writer(), '/admin/collections/products/stool/update', [
            'title' => 'Stool v2', 'body' => 'A better stool.', 'slug' => 'renamed', 'sort' => '3',
            'visibility_status' => 'draft', 'review' => 'submit',
        ]);
        self::assertSame(302, $res->getStatusCode());
        self::assertSame($live, $this->file('collections/products/stool/item.txt'));
        self::assertDirectoryDoesNotExist($this->path('collections/products/renamed'));
        self::assertCount(1, $this->eventsNamed('collection.item.submitted'));

        $form = (string) $this->get($this->writer(), '/admin/collections/products/stool/edit')->getBody();
        self::assertStringContainsString('value="Stool v2"', $form);
        self::assertStringNotContainsString('id="f-slug"', $form);

        $html = (string) $this->get($this->editor(), '/admin/collections/products/stool/edit')->getBody();
        self::assertStringContainsString('id="revision-publish"', $html);
        self::assertStringContainsString('<ins>better </ins>', $html);
        $res = $this->post($this->editor(), '/admin/collections/products/stool/revision', ['revision_action' => 'publish']);
        self::assertSame(303, $res->getStatusCode());
        $stored = $this->file('collections/products/stool/item.txt');
        self::assertStringContainsString('Title: Stool v2', $stored);
        self::assertStringContainsString('Status: published', $stored);
        self::assertStringContainsString('A better stool.', $stored);
        self::assertFileDoesNotExist($this->path('collections/products/stool/item.pending.txt'));
        self::assertCount(1, $this->eventsNamed('collection.item.approved'));
    }

    public function testTranslationsKeepTheirOwnRevision(): void
    {
        $this->site(function ($s): void {
            $s->configure(['languages' => ['cs' => [], 'en' => []]]);
            $s->write('site/content/pages/blog/mine/page.en.txt', "Title: My article EN\nStatus: published\n---\nEnglish text.\n");
            $s->write('site/content/collections/products/stool/item.en.txt', "Title: Stool EN\nStatus: published\n---\nEN\n");
        });
        $res = $this->post($this->writer(), '/admin/pages/blog/mine/update?lang=en', ['title' => 'Better EN', 'body' => 'Better English.', 'review' => 'submit']);
        self::assertSame(302, $res->getStatusCode());
        self::assertFileExists($this->path('pages/blog/mine/page.pending.en.txt'));
        self::assertFileDoesNotExist($this->path('pages/blog/mine/page.pending.txt'));
        self::assertStringContainsString('Title: My article EN', $this->file('pages/blog/mine/page.en.txt'));
        // The English public page and the English index are untouched.
        self::assertStringContainsString('My article EN', (string) $this->get($this->reboot(null), '/en/blog/mine')->getBody());

        $html = (string) $this->get($this->editor(), '/admin')->getBody();
        self::assertStringContainsString('/admin/pages/blog/mine/edit?lang=en#revision', $html);
        $this->post($this->editor(), '/admin/pages/blog/mine/revision?lang=en', ['revision_action' => 'publish']);
        self::assertStringContainsString('Title: Better EN', $this->file('pages/blog/mine/page.en.txt'));
        self::assertSame(self::LIVE, $this->file('pages/blog/mine/page.txt'), 'the default language is not touched');
        self::assertFileDoesNotExist($this->path('pages/blog/mine/page.pending.en.txt'));

        $this->post($this->writer(), '/admin/collections/products/stool/update?lang=en', ['title' => 'Stool EN v2', 'body' => 'EN2', 'review' => 'submit']);
        self::assertFileExists($this->path('collections/products/stool/item.pending.en.txt'));
        self::assertSame(404, $this->get($this->reboot(null), '/media/_collections/products/stool/item.pending.en.txt')->getStatusCode());
        $this->post($this->editor(), '/admin/collections/products/stool/revision?lang=en', ['revision_action' => 'publish']);
        self::assertStringContainsString('Title: Stool EN v2', $this->file('collections/products/stool/item.en.txt'));
        self::assertStringContainsString('Title: Stool', $this->file('collections/products/stool/item.txt'));
    }

    public function testRevisionsTravelWithTheirPage(): void
    {
        $this->site();
        $this->propose();
        // An editor renames the page: the proposal goes with the folder.
        $this->post($this->editor(), '/admin/pages/blog/mine/update', ['title' => 'My article', 'slug' => 'moved', 'body' => 'Old text about cats.', 'visibility_status' => 'published']);
        self::assertFileExists($this->path('pages/blog/moved/page.pending.txt'));
        $res = $this->post($this->editor(), '/admin/pages/blog/moved/revision', ['revision_action' => 'force-publish']);
        self::assertSame(303, $res->getStatusCode());
        self::assertStringContainsString('Title: My better article', $this->file('pages/blog/moved/page.txt'));
    }

    private function upload(App $app, string $url, array $data, string $name, string $mime = 'image/png', ?string $content = null): ResponseInterface
    {
        $html = (string) $this->get($app, '/admin')->getBody();
        preg_match('/name="csrf_name" value="([^"]+)"/', $html, $n);
        preg_match('/name="csrf_value" value="([^"]+)"/', $html, $v);
        $tmp = tempnam(sys_get_temp_dir(), 's0up');
        file_put_contents($tmp, $content ?? base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $request = (new ServerRequestFactory())->createServerRequest('POST', $url)
            ->withParsedBody($data + ['csrf_name' => $n[1] ?? '', 'csrf_value' => $v[1] ?? ''])
            ->withUploadedFiles(['file' => new UploadedFile($tmp, $name, $mime, (int) filesize($tmp), UPLOAD_ERR_OK)]);
        return $app->handle($request);
    }
}
