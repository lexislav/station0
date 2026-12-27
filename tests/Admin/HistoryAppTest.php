<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use Delight\Auth\UserManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Station0\Service\ContentHistory;
use Station0\Service\ContentRepository;
use Station0\Service\MailerService;
use Station0\Support\ContentVersion;
use Station0\Support\Events;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Content history (0.61) in the admin: list, diff, restore, rights, conflicts, off. */
final class HistoryAppTest extends TestCase
{
    use BootsApp;

    private const ABOUT = 'site/content/pages/about/page.txt';
    private const ITEM  = 'site/content/collections/products/chair/item.txt';

    /** @var list<array{string, array}> */
    private array $events = [];

    private function site(array $config = [], ?\Closure $prepare = null, array $plugins = []): void
    {
        $app = $this->boot($plugins, Role::ADMIN, null, function (TestSite $site) use ($config, $prepare): void {
            $site->configure($config);
            $site->write('site/templates/page.blocks.yaml', "fields:\n  perex: { type: text, label: Perex }\n  photo: { type: image, label: Photo }\n");
            $site->write(self::ABOUT, "Title: About\nStatus: published\nSort: 3\nPerex: Old perex\nPhoto: team.jpg\n---\nOld words\n");
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\nfields:\n  price: { type: number, label: Price }\n");
            $site->write(self::ITEM, "Title: Chair\nStatus: published\nSort: 2\nPrice: 10\n---\nOld chair\n");
            if ($prepare !== null) {
                $prepare($site);
            }
        });
        $this->get($app, '/admin/profile'); // creates the database
        $pdo  = new \PDO('sqlite:' . $this->site->dir . '/writable/station0.sqlite');
        $stmt = $pdo->prepare('INSERT INTO users (id, email, password, username, verified, roles_mask, registered) VALUES (?, ?, ?, ?, 1, ?, ?)');
        $stmt->execute([1, 'admin@example.com', 'x', 'adam', Role::ADMIN, 1700000000]);
        $stmt->execute([2, 'ed@example.com', 'x', 'edith', Role::EDITOR, 1700000000]);
        $stmt->execute([3, 'writer@example.com', 'x', 'wren', Role::CONTRIBUTOR, 1700000000]);
    }

    private function as(int $id = 2, int $role = Role::EDITOR): App
    {
        $app = $this->reboot($role);
        $_SESSION[UserManager::SESSION_FIELD_USER_ID] = $id;
        $this->container->set(MailerService::class, new MailerService([], static fn () => null));
        $this->container->get(Events::class)->on('*', function (array $payload, string $event): void {
            $this->events[] = [$event, $payload];
        });
        return $app;
    }

    private function raw(string $file = self::ABOUT): string
    {
        return (string) @file_get_contents($this->site->dir . '/' . $file);
    }

    private function save(string $body, array $more = [], string $query = ''): ResponseInterface
    {
        $fields = json_encode(['perex' => $more['perex'] ?? 'Old perex', 'photo' => $more['photo'] ?? 'team.jpg']);
        unset($more['perex'], $more['photo']);
        return $this->post($this->as(), '/admin/pages/about/update' . $query, $more + [
            'title' => 'About', 'slug' => 'about', 'template' => 'page', 'visibility_status' => 'published', 'body' => $body, 'fields' => $fields,
        ]);
    }

    /** @return list<array{id: string, at: int, by: ?int, action: string}> */
    private function versions(string $file = self::ABOUT, string $lang = ''): array
    {
        $this->as();
        return $this->container->get(ContentHistory::class)->versions($this->site->dir . '/' . $file, $lang);
    }

    private function restore(string $url, string $id, ?string $base = null, ?App $app = null): ResponseInterface
    {
        [$path, $query] = explode('?', $url . '?');
        return $this->post($app ?? $this->as(), $path . '/restore' . ($query !== '' ? '?' . $query : ''),
            ['version' => $id, 'base_version' => $base ?? ContentVersion::of($this->site->dir . '/' . self::ABOUT)]);
    }

    public function testAnEditorSeesAndRestoresAVersion(): void
    {
        $this->site();
        $this->save('New words `src: kept.jpg`', ['title' => 'About us', 'perex' => 'New perex', 'photo' => 'other.jpg']);
        $form = (string) $this->get($this->as(), '/admin/pages/about/edit')->getBody();
        self::assertMatchesRegularExpression('~<a href="/admin/pages/about/history" id="history-link">History</a> <span class="tag subtle">1</span>~', $form);

        $res  = $this->get($this->as(), '/admin/pages/about/history');
        $html = (string) $res->getBody();
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('edith', $html);
        self::assertStringContainsString('author not known', $html);
        self::assertStringContainsString('<dt data-diff="f:perex">Perex</dt>', $html);
        self::assertStringContainsString('<del>New</del><ins>Old</ins> words', $html);
        self::assertStringContainsString('id="history-files"', $html, 'team.jpg is not in the folder');
        self::assertStringContainsString('<code>team.jpg</code>', $html);

        $this->events = [];
        $res = $this->restore('/admin/pages/about', $this->versions()[0]['id']);
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/pages/about/edit?restored=1', $res->getHeaderLine('Location'));
        $raw = $this->raw();
        foreach (["Title: About\n", "Perex: Old perex\n", "Sort: 3\n", "Status: published\n", 'Old words'] as $part) {
            self::assertStringContainsString($part, $raw);
        }
        self::assertSame('page.saved', $this->events[0][0]);
        self::assertTrue($this->events[0][1]['restored']);
        self::assertStringContainsString('id="history-restored"', (string) $this->get($this->as(), '/admin/pages/about/edit?restored=1')->getBody());

        // Undo: the replaced state is the newest version.
        self::assertCount(2, $this->versions());
        $this->restore('/admin/pages/about', $this->versions()[0]['id']);
        self::assertStringContainsString('New words', $this->raw());
        self::assertSame('restore', $this->versions()[0]['action']);
        self::assertStringContainsString('restored an earlier version', (string) $this->get($this->as(), '/admin/pages/about/history')->getBody());
    }

    public function testBlocksAndItemFieldsInTheAdminsLanguage(): void
    {
        $this->site(['admin_locale' => 'cs'], function (TestSite $s): void {
            $s->write('site/templates/blocks/quote/schema.yaml', "label: Citát\nfields:\n  text: { type: textarea, label: Slova }\n  big: { type: boolean, label: Velký }\n");
            $s->write('site/content/collections/products/_collection.yaml', "label: Products\nfields:\n  kind: { type: select, label: Druh, options: { c: Židle, t: Stůl } }\n");
            $s->write(self::ITEM, "Title: Chair\nStatus: published\nKind: c\n---\nOld\n");
        });
        $this->save("- type: quote\n  text: 'a: b'\n");
        $this->save("- type: columns\n  layout: 1-2\n  columns:\n    - blocks: [{ type: quote, text: 'a: b' }]\n- type: gone\n  note: 1\n");
        $html = (string) $this->get($this->as(), '/admin/pages/about/history')->getBody();
        foreach (['Blok 1 · Citát <span class="tag hidden">přesunuto</span> <span class="diff-was">dříve: Blok 1 · Rozvržení · sloupec 1 · Citát</span>',
            '<del>Užší + širší</del>', 'Blok 2 · Neznámý blok: gone <span class="tag gone">odebráno</span>', '<dt data-diff="b:1-.note">note</dt>'] as $part) {
            self::assertStringContainsString($part, $html);
        }

        $this->post($this->as(), '/admin/collections/products/chair/update', ['title' => 'Chair', 'slug' => 'chair', 'visibility_status' => 'published', 'kind' => 't', 'body' => 'Old']);
        self::assertStringContainsString('<del>Stůl</del> → <ins>Židle</ins>', (string) $this->get($this->as(), '/admin/collections/products/chair/history')->getBody());
    }

    public function testStatusDatesSlugAndStructureStay(): void
    {
        $this->site();
        $this->save('New words');
        $this->site->write(self::ABOUT, "Title: About\nStatus: draft\nPublishAt: 2031-01-01 10:00\nPublishedAt: 2020-02-02\nListing: unlisted\nSort: 9\nAuthor: Zoe\nGroup: Team\nRoles: editor\nChildOrder: title-asc\n---\nNew words\n");
        $this->restore('/admin/pages/about', $this->versions()[0]['id']);
        $raw = $this->raw();
        self::assertStringContainsString('Old words', $raw);
        foreach (['Status: draft', 'PublishAt: 2031-01-01 10:00', 'PublishedAt: 2020-02-02', 'Listing: unlisted', 'Sort: 9', 'Author: Zoe', 'Group: Team', 'Roles: editor', 'ChildOrder: title-asc'] as $line) {
            self::assertStringContainsString($line . "\n", $raw);
        }
    }

    public function testNothingToSeeYet(): void
    {
        $this->site();
        self::assertStringContainsString('id="history-empty"', (string) $this->get($this->as(), '/admin/pages/about/history')->getBody());
        self::assertSame(404, $this->get($this->as(), '/admin/pages/nowhere/history')->getStatusCode());
        // Saving the same, another status, another date: still nothing.
        $this->save("Old words\n");
        $this->save('Old words', ['visibility_status' => 'archived']);
        $this->save('Old words', ['published_at' => '2024-05-05']);
        self::assertStringContainsString('2024-05-05', $this->raw());
        self::assertSame([], $this->versions());
    }

    public function testARestoreIsRefusedWhenItWouldSurprise(): void
    {
        $this->site(prepare: fn (TestSite $s) => $s->write('site/templates/page.blocks.yaml',
            "fields:\n  perex: { type: text, label: Perex, required: true }\n  photo: { type: image, label: Photo }\n"));
        $this->site->write(self::ABOUT, "Title: About\nStatus: published\n---\nOld words\n");
        $this->save('New words');
        $id   = $this->versions()[0]['id'];
        $live = $this->raw();

        $location = fn (ResponseInterface $r): string => $r->getHeaderLine('Location');
        self::assertStringEndsWith('history=conflict', $location($this->restore('/admin/pages/about', $id, 'abcdef0123456789')));
        self::assertStringEndsWith('history=incomplete', $location($this->restore('/admin/pages/about', $id)));
        self::assertStringEndsWith('history=gone', $location($this->restore('/admin/pages/about', '20200101000000000-0123456789abcdef')));
        self::assertSame($live, $this->raw());

        $html = (string) $this->get($this->as(), '/admin/pages/about/history?v=' . $id . '&history=incomplete')->getBody();
        self::assertStringContainsString('id="history-notice"', $html);
        self::assertStringNotContainsString('id="history-restore"', $html);
        // The way out: the version in the form, nothing stored.
        $html = (string) $this->get($this->as(), '/admin/pages/about/edit?version=' . $id)->getBody();
        self::assertStringContainsString('id="history-from-version"', $html);
        self::assertStringContainsString('Old words', $html);
        self::assertSame($live, $this->raw());

        // A draft may be incomplete.
        $this->site->write(self::ABOUT, str_replace('published', 'draft', $live));
        self::assertStringEndsWith('restored=1', $location($this->restore('/admin/pages/about', $id)));

        // The same text again (a hand edit went back to it): nothing to do.
        $id = $this->versions()[0]['id'];
        $this->site->write(self::ABOUT, $live);
        self::assertStringEndsWith('history=same', $location($this->restore('/admin/pages/about', $id)));
        self::assertSame($live, $this->raw());
    }

    public function testTheConflictNoticeShowsWhatChanged(): void
    {
        $this->site();
        $base = ContentVersion::of($this->site->dir . '/' . self::ABOUT);
        $this->save('Their words');
        $html = (string) $this->save('My words', ['base_version' => $base])->getBody();
        self::assertStringContainsString('What was changed meanwhile', $html);
        self::assertStringContainsString('<del>Old</del><ins>Their</ins> words', $html);

        // Changed by hand: no such state in the history.
        $base = ContentVersion::of($this->site->dir . '/' . self::ABOUT);
        $this->site->write(self::ABOUT, "Title: About\nStatus: published\n---\nHand words\n");
        $html = (string) $this->save('My words', ['base_version' => $base])->getBody();
        self::assertStringContainsString('How your form differs', $html);
        self::assertStringContainsString('<del>Hand</del><ins>My</ins> words', $html);
    }

    public function testCollectionItem(): void
    {
        $this->site();
        $post = fn (string $body, array $more = []) => $this->post($this->as(), '/admin/collections/products/chair/update',
            $more + ['title' => 'Chair', 'slug' => 'chair', 'sort' => '2', 'price' => '10', 'visibility_status' => 'published', 'body' => $body]);
        $base = ContentVersion::of($this->site->dir . '/' . self::ITEM);
        $post('Old chair', ['sort' => '7']);
        self::assertSame([], $this->versions(self::ITEM));
        $post('New chair', ['price' => '20', 'sort' => '7']);

        self::assertStringContainsString('/admin/collections/products/chair/history"', (string) $this->get($this->as(), '/admin/collections/products/chair/edit')->getBody());
        $html = (string) $this->get($this->as(), '/admin/collections/products/chair/history')->getBody();
        self::assertStringContainsString('<del>20</del> → <ins>10</ins>', $html);
        self::assertStringContainsString('How your form differs', (string) $post('Mine', ['base_version' => $base])->getBody());

        $id = $this->versions(self::ITEM)[0]['id'];
        self::assertStringContainsString('Old chair', (string) $this->get($this->as(), '/admin/collections/products/chair/edit?version=' . $id)->getBody());
        $res = $this->post($this->as(), '/admin/collections/products/chair/restore',
            ['version' => $id, 'base_version' => ContentVersion::of($this->site->dir . '/' . self::ITEM)]);
        self::assertStringEndsWith('/edit?restored=1', $res->getHeaderLine('Location'));
        self::assertStringContainsString('Old chair', $this->raw(self::ITEM));
        self::assertStringContainsString("Price: 10\n", $this->raw(self::ITEM));
        self::assertStringContainsString("Sort: 7\n", $this->raw(self::ITEM));
    }

    public function testTranslationsHaveTheirOwnHistory(): void
    {
        $this->site(['languages' => ['cs' => ['label' => 'Čeština'], 'en' => ['label' => 'English']]], function (TestSite $s): void {
            $s->write('site/content/pages/about/page.en.txt', "Title: About EN\nSlug: about-us\nStatus: published\n---\nOld english\n");
        });
        $this->save('New english', ['title' => 'About EN', 'slug' => 'about-us'], '?lang=en');
        self::assertCount(1, $this->versions(lang: 'en'));
        self::assertSame([], $this->versions());

        $html = (string) $this->get($this->as(), '/admin/pages/about/history?lang=en')->getBody();
        self::assertStringContainsString('<del>New</del><ins>Old</ins> english', $html);
        self::assertStringContainsString('action="/admin/pages/about/restore?lang=en"', $html);

        $en = 'site/content/pages/about/page.en.txt';
        $this->restore('/admin/pages/about?lang=en', $this->versions(lang: 'en')[0]['id'], ContentVersion::of($this->site->dir . '/' . $en));
        self::assertStringContainsString('Old english', $this->raw($en));
        self::assertStringContainsString("Slug: about-us\n", $this->raw($en));
        self::assertStringContainsString('Old words', $this->raw(), 'the default language is untouched');

        // A deleted translation comes back as a draft.
        $this->post($this->as(), '/admin/pages/about/delete?lang=en', []);
        self::assertFileDoesNotExist($this->site->dir . '/' . $en);
        self::assertStringContainsString('comes', (string) $this->get($this->as(), '/admin/pages/about/history?lang=en')->getBody());
        $this->restore('/admin/pages/about?lang=en', $this->versions(lang: 'en')[0]['id'], 'none');
        self::assertStringContainsString('Old english', $this->raw($en));
        self::assertStringContainsString("Status: draft\n", $this->raw($en));
        self::assertStringContainsString("Status: published\n", $this->raw());
    }

    public function testRights(): void
    {
        $this->site(prepare: function (TestSite $s): void {
            $s->write('site/content/pages/secret/page.txt', "Title: Secret\nStatus: published\nRoles: admin\n---\nOld secret\n");
            $s->write('site/content/pages/mine/page.txt', "Title: Mine\nStatus: draft\nCreatedBy: 3\n---\nOld mine\n");
            $s->write('site/content/pages/minelive/page.txt', "Title: Live\nStatus: published\nCreatedBy: 3\n---\nOld live\n");
            $s->write('site/content/collections/products/_collection.yaml', "label: Products\nroles: [admin]\n");
        });
        $this->as(1, Role::ADMIN);
        $pages = $this->container->get(ContentRepository::class);
        foreach (['/secret', '/mine', '/minelive', '/about'] as $path) {
            $page = $pages->find($path);
            $page->body = 'New';
            $pages->save($page);
        }
        $id = fn (string $slug): string => $this->versions("site/content/pages/{$slug}/page.txt")[0]['id'];

        $status = fn (string $slug, int $user, int $role): array => [
            $this->get($this->as($user, $role), "/admin/pages/{$slug}/history")->getStatusCode(),
            $this->restore("/admin/pages/{$slug}", $id($slug), 'x', $this->as($user, $role))->getStatusCode(),
        ];
        self::assertSame([403, 403], $status('secret', 2, Role::EDITOR), 'own Roles:');
        self::assertSame([200, 303], $status('secret', 1, Role::ADMIN));
        self::assertSame([200, 303], $status('mine', 3, Role::CONTRIBUTOR), 'their own draft');
        self::assertSame([403, 403], $status('minelive', 3, Role::CONTRIBUTOR), 'live: only a revision may change it');
        self::assertSame([403, 403], $status('about', 3, Role::CONTRIBUTOR));
        self::assertStringNotContainsString('history-link', (string) $this->get($this->as(3, Role::CONTRIBUTOR), '/admin/pages/minelive/edit')->getBody());
        $version = $id('minelive');
        $html = (string) $this->get($this->as(3, Role::CONTRIBUTOR), '/admin/pages/minelive/edit?version=' . $version)->getBody();
        self::assertFalse(str_contains($html, 'Old live'));
        self::assertSame(403, $this->get($this->as(), '/admin/collections/products/chair/history')->getStatusCode());
        self::assertSame(302, $this->get($this->reboot(null), '/admin/pages/about/history')->getStatusCode());
    }

    public function testAnEditorCannotRestoreFieldsOfAnotherRole(): void
    {
        $this->site(plugins: ['seo' => []]);
        $this->site->write(self::ABOUT, "Title: About\nStatus: published\nSeo_description: Old description\nSeo_canonical: https://old.example.com/\n---\nOld words\n");
        $this->as(1, Role::ADMIN);
        $pages = $this->container->get(ContentRepository::class);
        $page  = $pages->find('/about');
        $page->body = 'New words';
        $page->extra['seo_description'] = 'New description';
        $page->extra['seo_canonical']   = 'https://new.example.com/';
        $pages->save($page);
        self::assertStringNotContainsString('old.example.com', (string) $this->get($this->as(), '/admin/pages/about/history')->getBody());
        $this->restore('/admin/pages/about', $this->versions()[0]['id']);
        self::assertStringContainsString('Old description', $this->raw());
        self::assertStringContainsString('https://new.example.com/', $this->raw());
    }

    public function testAPublishedRevisionIsRecordedOnce(): void
    {
        $this->site(prepare: fn (TestSite $s) => $s->write('site/content/pages/mine/page.txt', "Title: Mine\nStatus: published\nCreatedBy: 3\n---\nOld mine\n"));
        $this->post($this->as(3, Role::CONTRIBUTOR), '/admin/pages/mine/update', ['title' => 'Mine', 'body' => 'Proposed', 'review' => 'submit']);
        self::assertSame([], $this->versions('site/content/pages/mine/page.txt'), 'a proposal is no version');
        $this->post($this->as(), '/admin/pages/mine/revision', ['revision_action' => 'publish']);
        self::assertCount(1, $this->versions('site/content/pages/mine/page.txt'));
        $file = $this->site->dir . '/site/content/pages/mine/page.txt';
        self::assertSame('revision', $this->container->get(ContentHistory::class)->live($file, '', $file)['action']);
    }

    public function testOff(): void
    {
        $this->site(['history' => false]);
        $this->save('New words');
        self::assertDirectoryDoesNotExist($this->site->dir . '/writable/history');
        self::assertStringNotContainsString('history-link', (string) $this->get($this->as(), '/admin/pages/about/edit')->getBody());
        self::assertSame(404, $this->get($this->as(), '/admin/pages/about/history')->getStatusCode());
        self::assertSame(404, $this->restore('/admin/pages/about', 'x')->getStatusCode());
        self::assertSame(404, $this->get($this->as(), '/admin/collections/products/chair/history')->getStatusCode());
    }

    public function testConfiguredDepth(): void
    {
        $this->site(['history' => ['keep' => 2]]);
        foreach (['a', 'b', 'c', 'd'] as $body) {
            $this->save($body);
        }
        self::assertCount(2, $this->versions());
        self::assertStringContainsString('The last 2 changes', (string) $this->get($this->as(), '/admin/pages/about/history')->getBody());
    }

    public function testRemovingUnknownBlocksCanBeUndone(): void
    {
        $this->site(prepare: fn (TestSite $s) => $s->write(self::ABOUT, "Title: About\nStatus: published\n---\n- type: ghost\n  text: Keep\n- type: text\n  body: Words\n"));
        $this->as(1, Role::ADMIN);
        $unknown = $this->container->get(\Station0\Service\UnknownBlocks::class);
        $entry   = $unknown->find()[0]['entries'][0];
        self::assertSame(1, $unknown->remove('ghost', [$entry['key'] => $entry['version']])['removed']);
        self::assertCount(1, $this->versions());
        $this->restore('/admin/pages/about', $this->versions()[0]['id']);
        self::assertStringContainsString('ghost', $this->raw());
    }

    public function testVersionsAreNotPublic(): void
    {
        $this->site();
        $this->save('New words');
        self::assertDirectoryExists($this->site->dir . '/writable/history/pages/about/.v');
        self::assertSame(404, $this->get($this->reboot(null), '/media/about/.v/_.head')->getStatusCode());
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site->dir . '/site/content', \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertStringNotContainsString('.v', (string) $file);
        }
    }
}
