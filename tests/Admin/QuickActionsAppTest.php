<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\QuickActions;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Cards on the dashboard: section labels (`NewLabel:`, `new_label:`), the
 * order and hiding in site/content/_dashboard.yaml, rights, moved sections.
 */
final class QuickActionsAppTest extends TestCase
{
    use BootsApp;

    private const PAGES = 'site/content/pages/';

    /** @param array<string, string> $files */
    private function app(?int $role = Role::ADMIN, array $files = [], array $config = []): App
    {
        return $this->boot([], $role, null, function (TestSite $site) use ($files, $config): void {
            foreach ($files as $path => $text) {
                @mkdir(dirname($site->dir . '/' . $path), 0775, true);
                $site->write($path, $text);
            }
            if ($config !== []) {
                $site->configure($config);
            }
        });
    }

    private static function page(string $title, string $more = ''): string
    {
        return "Title: {$title}\nStatus: published\n{$more}---\nText\n";
    }

    /** Two labelled sections and a labelled collection. */
    private static function labelled(): array
    {
        return [
            self::PAGES . 'blog/page.txt'  => self::page('Blog', "AllowedChildTemplates: page\nNewLabel: Nový článek\n"),
            self::PAGES . 'about/page.txt' => self::page('About', "NewLabel:\n  cs: Nový příběh\n  en: New story\n"),
            'site/content/collections/products/_collection.yaml' => "label: Products\nnew_label: New product\n",
        ];
    }

    /** @return list<array{0: string, 1: string}> [href, text] of every card */
    private function cards(App $app): array
    {
        $res = $this->get($app, '/admin');
        self::assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        if (!preg_match('~<ul class="cards">(.*?)</ul>~s', $html, $m)) {
            return [];
        }
        preg_match_all('~<a href="([^"]*)"[^>]*>(.*?)</a>~s', $m[1], $links, PREG_SET_ORDER);
        return array_map(static fn (array $l): array => [
            html_entity_decode($l[1]), trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($l[2])))),
        ], $links);
    }

    private function layout(): string
    {
        return (string) file_get_contents($this->site->dir . '/site/content/_dashboard.yaml');
    }

    // ─── Nothing set ───

    public function testWithoutLabelsAndFileTheCardsAreTheOldOnes(): void
    {
        self::assertSame([
            ['/admin/pages', '5 pages'], ['/admin/pages/new', 'New page'], ['/admin/users', 'Users →'],
        ], $this->cards($this->app()));
        self::assertSame([
            ['/admin/pages', '5 pages'], ['/admin/pages/new', 'New page'],
        ], $this->cards($this->app(Role::EDITOR)));
    }

    // ─── Labels ───

    public function testLabelledSectionsComeFirst(): void
    {
        self::assertSame([
            ['/admin/pages/new?parent=%2Fabout', 'New story'],
            ['/admin/pages/new?parent=%2Fblog', 'Nový článek'],
            ['/admin/collections/products/new', 'New product'],
            ['/admin/pages', '5 pages'],
            ['/admin/pages/new', 'New page'],
        ], $this->cards($this->app(Role::EDITOR, self::labelled())));
    }

    public function testLabelFollowsTheAdminLanguage(): void
    {
        $labels = array_column($this->cards($this->app(Role::EDITOR, self::labelled(), ['admin_locale' => 'cs'])), 1);
        self::assertContains('Nový příběh', $labels);
        self::assertNotContains('New story', $labels);
    }

    public static function texts(): array
    {
        return [
            'text'            => [' New   article ', 'en', 'New article'],
            'exact language'  => [['cs' => 'Nový', 'en' => 'New'], 'en', 'New'],
            'locale'          => [['en' => 'New', 'cs' => 'Nový'], 'cs_CZ', 'Nový'],
            'fallback: first' => [['cs' => 'Nový', 'sk' => 'Nový SK'], 'en', 'Nový'],
            'empty language'  => [['en' => '', 'cs' => 'Nový'], 'en', 'Nový'],
            'number'          => [2026, 'en', '2026'],
            'empty'           => ['', 'en', null],
            'nested junk'     => [['en' => ['x']], 'en', null],
            'boolean'         => [true, 'en', null],
            'none'            => [null, 'en', null],
        ];
    }

    #[DataProvider('texts')]
    public function testText(mixed $label, string $locale, ?string $expected): void
    {
        self::assertSame($expected, QuickActions::text($label, $locale));
    }

    public function testCardOpensTheFormUnderItsSection(): void
    {
        $app  = $this->app(Role::EDITOR, self::labelled());
        $html = (string) $this->get($app, $this->cards($app)[1][0])->getBody();
        self::assertStringContainsString('id="new-heading"', $html);
        self::assertMatchesRegularExpression('/name="parent"[^>]*value="\/blog"|value="\/blog"[^>]*name="parent"/', $html);
    }

    public function testWithSeveralTemplatesTheFormAsks(): void
    {
        $files = [
            'site/templates/note.twig'    => 'note',
            self::PAGES . 'blog/page.txt' => self::page('Blog', "AllowedChildTemplates: page, note\nNewLabel: New entry\n"),
        ];
        $app  = $this->app(Role::EDITOR, $files);
        $html = (string) $this->get($app, $this->cards($app)[0][0])->getBody();
        self::assertMatchesRegularExpression('/<select[^>]*id="template-select".*?value="note".*?value="page".*?<\/select>/s', $html);
    }

    public function testLabelIsEscaped(): void
    {
        $app  = $this->app(Role::EDITOR, [self::PAGES . 'blog/page.txt' => self::page('Blog', "NewLabel: <b>New</b> & more\n")]);
        self::assertStringContainsString('&lt;b&gt;New&lt;/b&gt; &amp; more', (string) $this->get($app, '/admin')->getBody());
    }

    public function testASaveInTheAdminKeepsTheLabel(): void
    {
        $app = $this->app(Role::EDITOR, self::labelled());
        foreach (['blog', 'about'] as $slug) {
            $res = $this->post($app, "/admin/pages/{$slug}/update", ['title' => 'Changed', 'slug' => $slug, 'parent' => '/', 'body' => 'x'], '/admin/pages/' . $slug . '/edit');
            self::assertContains($res->getStatusCode(), [302, 303]);
        }
        $file = fn (string $s): string => (string) file_get_contents($this->site->dir . '/' . self::PAGES . $s . '/page.txt');
        self::assertStringContainsString("Title: Changed\n", $file('blog'));
        self::assertStringContainsString("NewLabel: Nový článek\n", $file('blog'));
        self::assertStringContainsString("NewLabel:\n  cs: 'Nový příběh'\n  en: 'New story'\n", $file('about'));
        self::assertContains('New story', array_column($this->cards($this->reboot(Role::EDITOR)), 1));
    }

    public function testATranslationNeitherChangesNorStoresTheLabel(): void
    {
        $files = self::labelled() + [
            self::PAGES . 'blog/page.en.txt' => "Title: Blog EN\nStatus: published\nNewLabel: Wrong\n---\nText\n",
        ];
        $app = $this->app(Role::EDITOR, $files, ['languages' => ['cs' => ['label' => 'Česky'], 'en' => ['label' => 'English']]]);
        self::assertContains('Nový článek', array_column($this->cards($app), 1));

        $this->post($app, '/admin/pages/blog/update?lang=en', ['title' => 'Blog two', 'body' => 'x'], '/admin/pages/blog/edit?lang=en');
        $text = (string) file_get_contents($this->site->dir . '/' . self::PAGES . 'blog/page.en.txt');
        self::assertStringContainsString('Title: Blog two', $text);
        self::assertStringNotContainsString('NewLabel', $text);
    }

    // ─── _dashboard.yaml ───

    public function testFileSetsOrderAndHidesTheRest(): void
    {
        $app = $this->app(Role::ADMIN, self::labelled() + ['site/content/_dashboard.yaml' => <<<'YAML'
            actions:
              - collection: products
              - page: /blog
              - page: /quiet
              - new-page
              - link: https://example.com/manual
                label: { cs: Příručka, en: Manual }
              - link: /admin/redirects
                label: Redirects
              - page: blog/
            YAML]);
        self::assertSame([
            ['/admin/collections/products/new', 'New product'],
            ['/admin/pages/new?parent=%2Fblog', 'Nový článek'],
            ['/admin/pages/new?parent=%2Fquiet', 'Quiet'],
            ['/admin/pages/new', 'New page'],
            ['https://example.com/manual', 'Manual ↗'],
            ['/admin/redirects', 'Redirects →'],
        ], $this->cards($app));
        self::assertStringContainsString('target="_blank" rel="noopener noreferrer"', (string) $this->get($app, '/admin')->getBody());
    }

    public function testEmptyListHidesEveryCardAndNoKeyIsTheDefault(): void
    {
        self::assertSame([], $this->cards($this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => "actions: []\n"])));
        self::assertCount(3, $this->cards($this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => "actions:\n"])));
        self::assertCount(3, $this->cards($this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => ''])));
    }

    public function testUsersCardStaysWithThoseWhoManageThem(): void
    {
        $file = ['site/content/_dashboard.yaml' => "actions: [users, new-page]\n"];
        self::assertSame(['New page'], array_column($this->cards($this->app(Role::EDITOR, $file)), 1));
        self::assertSame(['Users →', 'New page'], array_column($this->cards($this->app(Role::ADMIN, $file)), 1));
    }

    public function testUnknownEntriesAndUnsafeLinksAreLeftOutAndLogged(): void
    {
        $app = $this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => <<<'YAML'
            actions:
              - nonsense
              - link: "javascript:alert(1)"
                label: Bad
              - link: //evil.example
              - link: "/\\evil.example"
              - page: /../secret
              - 7
              - new-page
            YAML]);
        self::assertSame([['/admin/pages/new', 'New page']], $this->cards($app));
        self::assertTrue($this->log->hasWarningThatContains('entry 1 of `actions` is not known'));
        self::assertTrue($this->log->hasWarningThatContains('entry 6 of `actions` is not known'));
    }

    #[DataProvider('brokenFiles')]
    public function testBrokenFileGivesTheDefaultCards(string $yaml): void
    {
        self::assertCount(3, $this->cards($this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => $yaml])));
        self::assertTrue($this->log->hasWarningThatContains('_dashboard.yaml'));
    }

    public static function brokenFiles(): array
    {
        return ['syntax' => ["actions: [page: /a\n  - x"], 'a text' => ['hello'], 'a map' => ["actions: { page: /blog }\n"]];
    }

    // ─── Rights ───

    public function testNoCardWhereTheUserMayNotAdd(): void
    {
        $files = [
            'site/content/_groups.yaml'  => "office: { label: Office, roles: [chief-editor] }\n",
            self::PAGES . 'blog/page.txt'  => self::page('Blog', "NewLabel: New article\nRoles: chief-editor\n"),
            self::PAGES . 'about/page.txt' => self::page('About', "NewLabel: New story\nGroup: Office\n"),
            self::PAGES . 'quiet/page.txt' => self::page('Quiet', "NewLabel: New note\n"),
            'site/content/collections/products/_collection.yaml' => "new_label: New product\nroles: [admin]\n",
        ];
        $labels = fn (int $role): array => array_slice(array_column($this->cards($this->app($role, $files)), 1), 0, -1);
        self::assertSame(['New note', '5 pages'], $labels(Role::EDITOR));
        $admin = $labels(Role::ADMIN);
        foreach (['New story', 'New article', 'New note', 'New product'] as $label) {
            self::assertContains($label, $admin);
        }

        // Listed in the file: the same check.
        $files['site/content/_dashboard.yaml'] = "actions:\n  - page: /blog\n  - page: /about\n  - page: /quiet\n  - collection: products\n";
        self::assertSame(['New note'], array_column($this->cards($this->app(Role::EDITOR, $files)), 1));
    }

    public function testContributorGetsCardsButNotOfSomeoneElsesDraft(): void
    {
        $files = [
            self::PAGES . 'blog/page.txt'  => self::page('Blog', "NewLabel: New article\n"),
            self::PAGES . 'quiet/page.txt' => "Title: Secret plan\nStatus: draft\nNewLabel: New secret\n---\n",
        ];
        $labels = array_column($this->cards($this->app(Role::CONTRIBUTOR, $files)), 1);
        self::assertContains('New article', $labels);
        self::assertNotContains('New secret', $labels);
    }

    // ─── Moved, renamed, missing sections ───

    public function testMissingSectionsGiveNoCard(): void
    {
        $app = $this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => "actions:\n  - page: /gone\n  - collection: gone\n  - new-page\n"]);
        self::assertSame([['/admin/pages/new', 'New page']], $this->cards($app));
    }

    public function testRenameInTheAdminIsFollowedAndCommentsStay(): void
    {
        $yaml = "# Cards of the office\nactions:\n  - page: /blog        # articles\n  - { page: \"/blog/post\" }\n  - page: /blogger\n  - new-page\n";
        $app  = $this->app(Role::ADMIN, self::labelled() + ['site/content/_dashboard.yaml' => $yaml]);
        $res  = $this->post($app, '/admin/pages/blog/update', ['title' => 'Magazine', 'slug' => 'magazine', 'parent' => '/', 'body' => 'x'], '/admin/pages/blog/edit');
        self::assertContains($res->getStatusCode(), [302, 303]);

        self::assertSame(
            "# Cards of the office\nactions:\n  - page: /magazine        # articles\n  - { page: \"/magazine/post\" }\n  - page: /blogger\n  - new-page\n",
            $this->layout(),
        );
        self::assertSame(['/admin/pages/new?parent=%2Fmagazine', 'Nový článek'], $this->cards($this->reboot())[0]);
    }

    public function testMoveUnderAnotherPageIsFollowed(): void
    {
        $app = $this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => "actions:\n  - page: quiet/\n  - new-page\n"]);
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/about', 'order' => ['quiet'], 'moved' => ['from' => '/quiet']], '/admin/pages');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        // A spelling without the leading slash: the file is written anew.
        self::assertStringContainsString('page: /about/quiet', $this->layout());
        self::assertSame(['/admin/pages/new?parent=%2Fabout%2Fquiet', 'Quiet'], $this->cards($this->reboot())[0]);
    }

    public function testAnUnrelatedRenameLeavesTheFileAlone(): void
    {
        $app = $this->app(Role::ADMIN, ['site/content/_dashboard.yaml' => "actions: [ {page: /blog} ]  # mine\n"]);
        $this->post($app, '/admin/pages/about/update', ['title' => 'About', 'slug' => 'about-us', 'parent' => '/', 'body' => 'x'], '/admin/pages/about/edit');
        self::assertDirectoryExists($this->site->dir . '/' . self::PAGES . 'about-us');
        self::assertSame("actions: [ {page: /blog} ]  # mine\n", $this->layout());
    }
}
