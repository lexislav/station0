<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Parent and template on the page form: a question only where there is a
 * choice, text otherwise — and a stored template its parent does not allow
 * is shown and never replaced.
 */
final class PagePlacementAppTest extends TestCase
{
    use BootsApp;

    private function app(int $role = Role::ADMIN, string $locale = 'en'): App
    {
        return $this->boot([], $role, prepare: function (TestSite $site) use ($locale) {
            $site->configure(['admin_locale' => $locale]);
            foreach (['article', 'review', 'note', 'plain'] as $name) {
                $site->write("site/templates/$name.twig", '<h1>{{ page.title }}</h1>');
            }
            unlink($site->dir . '/site/templates/404.twig');
            $site->write('site/templates/article.blocks.yaml', "label: \"  Article <b> \"\nfields:\n  perex: { type: text, label: Perex }\n");
            $site->write('site/templates/review.blocks.yaml', "label: Review\n");
            $site->write('site/templates/plain.blocks.yaml', "label: [not, a, string]\n");
            $pages = 'site/content/pages/';
            $site->write($pages . 'news/page.txt', "Title: News\nStatus: published\nAllowedChildTemplates: article\n---\n");
            $site->write($pages . 'news/first/article.txt', "Title: First\nStatus: published\n---\nText\n");
            $site->write($pages . 'news/odd/note.txt', "Title: Odd\nStatus: published\n---\nText\n");
            $site->write($pages . 'mag/page.txt', "Title: Magazine\nStatus: published\nAllowedChildTemplates: article, review\n---\n");
            $site->write($pages . 'mag/one/review.txt', "Title: One\nStatus: published\n---\nText\n");
            $site->write($pages . 'ghost/ghost.txt', "Title: Ghost\nStatus: published\n---\nText\n");
        });
    }

    /** @return array<string, mixed> the address card: controls that are shown, posted values, text */
    private function card(string $html): array
    {
        $dom   = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $card  = $dom->getElementById('page-address');
        self::assertNotNull($card);
        $shown = static function (?\Dom\Element $el): bool {
            for (; $el !== null; $el = $el->parentElement) {
                if ($el->hasAttribute('hidden') || $el->getAttribute('type') === 'hidden') {
                    return false;
                }
            }
            return true;
        };
        $out = ['text' => ''];
        foreach (['parent', 'template'] as $name) {
            $el     = $card->querySelector("[name=$name]");
            $select = $el?->tagName === 'SELECT' ? $el : null;
            $out[$name] = [
                'value'   => $select !== null ? $select->querySelector('option[selected]')?->getAttribute('value') : $el?->getAttribute('value'),
                'asked'   => $el !== null && $shown($el),
                'options' => $select === null ? null : array_map(
                    static fn ($o) => $o->getAttribute('value'), iterator_to_array($select->querySelectorAll('option')),
                ),
                'change'  => $card->querySelector('[data-reveal=' . ($name === 'parent' ? 'page-parent' : 'template-select') . ']') !== null,
            ];
        }
        foreach ($card->querySelectorAll('.placement-text') as $p) {
            if ($shown($p)) {
                $out['text'] .= trim(preg_replace('/\s+/', ' ', $p->textContent)) . "\n";
            }
        }
        $out['heading'] = $dom->getElementById('new-heading')?->textContent;
        $out['given']   = $card->querySelector('[name=parent_given]')?->getAttribute('value');
        return $out;
    }

    private function form(App $app, string $path): array
    {
        $res = $this->get($app, $path);
        self::assertSame(200, $res->getStatusCode());
        return $this->card((string) $res->getBody());
    }

    private function dir(string $path): string
    {
        return $this->site->dir . '/site/content/pages/' . $path;
    }

    // ─── New page ───

    public function testRecordInAStreamWithOneTemplateAsksNothing(): void
    {
        $app  = $this->app();
        $card = $this->form($app, '/admin/pages/new?parent=/news');

        self::assertSame(['value' => '/news', 'asked' => false, 'options' => null, 'change' => false], $card['parent']);
        self::assertSame(['value' => 'article', 'asked' => false, 'options' => null, 'change' => false], $card['template']);
        self::assertSame("In News\n", $card['text']);
        self::assertSame('New Article <b> in News', $card['heading']);

        $res = $this->post($app, '/admin/pages/create', [
            'title' => 'Second', 'slug' => '', 'parent' => $card['parent']['value'], 'template' => $card['template']['value'],
            'parent_given' => $card['given'], 'fields' => '{}', 'body' => '',
        ], '/admin/pages/new');
        self::assertSame(302, $res->getStatusCode());
        self::assertFileExists($this->dir('news/second/article.txt'));
    }

    public function testRecordInAStreamWithSeveralTemplatesAsksForTheTemplateOnly(): void
    {
        $card = $this->form($this->app(), '/admin/pages/new?parent=/mag');

        self::assertFalse($card['parent']['asked']);
        self::assertFalse($card['parent']['change']);
        self::assertTrue($card['template']['asked']);
        self::assertSame(['article', 'review'], $card['template']['options']);
        self::assertSame("In Magazine\n", $card['text']);
    }

    public function testChildOfAnOrdinaryPageCanChangeTheParent(): void
    {
        $app  = $this->app();
        $card = $this->form($app, '/admin/pages/new?parent=/about');

        self::assertSame('/about', $card['parent']['value']);
        self::assertFalse($card['parent']['asked']);
        self::assertTrue($card['parent']['change']);
        self::assertContains('/news', $card['parent']['options']);
        self::assertTrue($card['template']['asked']);
        self::assertSame('1', $card['given']);
        self::assertSame('New page in About', $card['heading']);
        self::assertStringStartsWith('In About', $card['text']);

        // One template that fits: text, still posted.
        foreach (['article', 'review', 'note', 'plain'] as $name) {
            unlink($this->site->dir . "/site/templates/$name.twig");
        }
        $card = $this->form($this->reboot(), '/admin/pages/new?parent=/about');
        self::assertFalse($card['template']['asked']);
        self::assertSame('page', $card['template']['value']);
        self::assertStringContainsString('Template: page', $card['text']);
    }

    public function testGeneralNewPageAsksForTheParent(): void
    {
        $app  = $this->app();
        $card = $this->form($app, '/admin/pages/new');

        self::assertTrue($card['parent']['asked']);
        self::assertSame('/', $card['parent']['value']);
        self::assertTrue($card['template']['asked']);
        self::assertSame('', $card['given']);
        self::assertSame('New page', $card['heading']);
        // An unknown parent is no choice made for the editor.
        self::assertTrue($this->form($app, '/admin/pages/new?parent=/nowhere')['parent']['asked']);

        $api = json_decode((string) $this->get($app, '/admin/pages/templates?parent=/news')->getBody(), true);
        self::assertSame([
            'templates' => ['article'],
            'labels'    => ['article' => 'Article <b>'],
            'headings'  => ['article' => 'New Article <b> in News'],
        ], $api);
    }

    // ─── The Parent list: a stream is one entry ───

    /** Pages for the Parent list: ordinary ones, records of /news and what lies below them. */
    private function parentsApp(int $role = Role::ADMIN): App
    {
        $this->app();
        // Streams default to newest first, and undated records then follow the file times: title order instead.
        foreach ([
            'news/page'                    => "Title: News\nAllowedChildTemplates: article\nChildOrder: custom",
            'about/team/page'              => 'Title: Team',
            'about/team/jobs/page'         => 'Title: Jobs',
            'news/first/more/page'         => 'Title: More',
            'news/first/more/deep/page'    => 'Title: Deep',
            'news/first/more/series/page'  => "Title: Series\nAllowedChildTemplates: article",
            'news/first/more/series/p1/article' => 'Title: Part 1',
            'news/topics/page'             => "Title: Topics\nAllowedChildTemplates: article, review",
            'news/topics/t1/article'       => 'Title: Topic 1',
            'log/stream'                   => 'Title: Log',
            'log/entry/stream'             => 'Title: Entry',
            'log/entry/reply/stream'       => 'Title: Reply',
        ] as $file => $meta) {
            $this->site->write("site/content/pages/$file.txt", "$meta\nStatus: published\n---\nText\n");
        }
        $this->site->write('site/templates/stream.twig', '<h1>{{ page.title }}</h1>');
        return $this->reboot($role);
    }

    /** @return array<string, string> url => label of the Parent options */
    private function parentLabels(string $html): array
    {
        $out = [];
        foreach (\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('[name=parent] option') as $o) {
            $out[$o->getAttribute('value')] = $o->textContent;
        }
        return $out;
    }

    public function testParentListOffersAStreamAsOneEntry(): void
    {
        $html = (string) $this->get($this->parentsApp(), '/admin/pages/new')->getBody();

        // In tree order; a nested stream is indented under the nearest listed page.
        self::assertSame([
            '/'                       => '/ (root)',
            '/about'                  => '/about (About)',
            '/about/team'             => '— /about/team (Team)',
            '/about/team/jobs'        => '— — /about/team/jobs (Jobs)',
            '/ghost'                  => '/ghost (Ghost)',
            '/log'                    => '/log (Log)',
            '/mag'                    => '/mag (Magazine)',
            '/news'                   => '/news (News)',
            '/news/first/more/series' => '— /news/first/more/series (Series)',
            '/news/topics'            => '— /news/topics (Topics)',
        ], array_intersect_key($labels = $this->parentLabels($html), array_flip(preg_grep('~^/($|about|ghost|log|mag|news)~', array_keys($labels)))));

        // *Change* of a form opened under an ordinary page: the same list.
        $card = $this->form($this->reboot(), '/admin/pages/new?parent=/about');
        self::assertSame(array_keys($labels), $card['parent']['options']);
    }

    public function testARecordTheFormIsOpenedForStaysInTheParentList(): void
    {
        $app = $this->parentsApp();
        foreach (['/news/first', '/news/first/', '/news/first/more/deep'] as $given) {
            $card = $this->form($app, '/admin/pages/new?parent=' . $given);
            $url  = rtrim($given, '/');
            self::assertSame('change', $card['parent']['change'] ? 'change' : 'fixed');
            self::assertSame($url, $card['parent']['value']);
            self::assertSame([$url], array_values(array_filter(
                $card['parent']['options'], static fn (string $u): bool => in_array($u, ['/news/first', '/news/odd', '/news/first/more', '/news/first/more/deep'], true),
            )), 'no other record');
        }

        // Refused, or the template switched — also when picked with *Change* (no parent_given).
        $data = ['title' => 'X', 'slug' => '', 'fields' => '{}', 'body' => '', 'parent' => '/news/first', 'template' => 'page'];
        foreach (['', '1'] as $given) {
            $res = $this->post($app, '/admin/pages/create', $data + ['parent_given' => $given, 'visibility_status' => 'published',
                'visibility_publish_at' => '2030-01-02T00:00', 'visibility_expire_at' => '2030-01-01T00:00'], '/admin/pages/new');
            self::assertSame(422, $res->getStatusCode());
            self::assertSame('/news/first', $this->card((string) $res->getBody())['parent']['value']);

            $res = $this->post($app, '/admin/pages/create', $data + ['parent_given' => $given, 'retemplate' => '1'], '/admin/pages/new');
            self::assertSame(200, $res->getStatusCode());
            self::assertSame('/news/first', $this->card((string) $res->getBody())['parent']['value']);
        }

        // Accepted as before.
        $res = $this->post($app, '/admin/pages/create', $data + ['parent_given' => '1'], '/admin/pages/new');
        self::assertSame(302, $res->getStatusCode());
        self::assertFileExists($this->dir('news/first/x/page.txt'));
        // Also one the form does not offer.
        $res = $this->post($app, '/admin/pages/create', ['parent' => '/news/first/more/deep'] + $data + ['parent_given' => ''], '/admin/pages/new');
        self::assertSame(302, $res->getStatusCode());
        self::assertFileExists($this->dir('news/first/more/deep/x/page.txt'));
    }

    public function testParentListOfAHomepageThatIsAStream(): void
    {
        $this->parentsApp();
        foreach (glob($this->dir('*.txt')) as $home) {
            file_put_contents($home, "Title: Home\nStatus: published\nAllowedChildTemplates: page, article\nChildOrder: custom\n---\n");
        }
        $labels = $this->parentLabels((string) $this->get($this->reboot(), '/admin/pages/new')->getBody());
        self::assertSame(['/', '/mag', '/news', '/news/first/more/series', '/news/topics'], array_keys($labels));
    }

    public function testParentListKeepsTheRightsOfTheUser(): void
    {
        $this->parentsApp();
        $write = fn (string $file, string $meta) => $this->site->write("site/content/pages/$file.txt", "$meta\nStatus: published\n---\n");
        $write('about/page', "Title: About\nRoles: admin");
        // A stream the user may not open still is one: its open record is no parent to offer.
        $write('news/page', "Title: News\nRoles: admin\nAllowedChildTemplates: article\nChildOrder: custom");
        $write('news/first/article', "Title: First\nRoles: contributor");
        $write('news/topics/page', "Title: Topics\nRoles: contributor\nAllowedChildTemplates: article");

        foreach ([Role::EDITOR, Role::CONTRIBUTOR] as $role) {
            $app    = $this->reboot($role);
            $labels = $this->parentLabels((string) $this->get($app, '/admin/pages/new')->getBody());
            self::assertSame(['/', '/blog', '/blog/post', '/ghost', '/log', '/mag', '/news/first/more/series', '/news/topics', '/quiet'], array_keys($labels));
            self::assertSame(403, $this->get($app, '/admin/pages/new?parent=/about/team')->getStatusCode());
            self::assertSame('/news/first', $this->form($app, '/admin/pages/new?parent=/news/first')['parent']['value']);
        }
    }

    public function testRefusedSaveKeepsTheFormsMode(): void
    {
        $app  = $this->app();
        $data = ['title' => 'X', 'slug' => '', 'fields' => '{}', 'body' => '',
            'visibility_status' => 'published', 'visibility_publish_at' => '2030-01-02T00:00', 'visibility_expire_at' => '2030-01-01T00:00'];

        // Opened for the stream: still nothing to ask.
        $res = $this->post($app, '/admin/pages/create', $data + ['parent' => '/news', 'template' => 'article', 'parent_given' => '1'], '/admin/pages/new');
        self::assertSame(422, $res->getStatusCode());
        $card = $this->card((string) $res->getBody());
        self::assertFalse($card['parent']['asked']);
        self::assertSame('article', $card['template']['value']);
        self::assertSame('1', $card['given']);

        // The stream picked in the general form: the parent stays a choice, the only template is text.
        $res  = $this->post($app, '/admin/pages/create', $data + ['parent' => '/news', 'template' => 'article', 'parent_given' => ''], '/admin/pages/new');
        $card = $this->card((string) $res->getBody());
        self::assertTrue($card['parent']['asked']);
        self::assertSame('/news', $card['parent']['value']);
        self::assertFalse($card['template']['asked']);
        self::assertSame("Template: Article <b>\n", $card['text']);

        // A template the stream refuses stays selected; nothing is swapped.
        $res  = $this->post($app, '/admin/pages/create', $data + ['parent' => '/news', 'template' => 'note', 'parent_given' => '1'], '/admin/pages/new');
        $card = $this->card((string) $res->getBody());
        self::assertSame(422, $res->getStatusCode());
        self::assertSame('note', $card['template']['value']);
        self::assertTrue($card['template']['asked']);
        self::assertStringContainsString('The template “note” is not allowed in “News”. Allowed: Article &lt;b&gt;.', (string) $res->getBody());
    }

    public function testTemplateSwitchOfANewRecordKeepsTheParentAsText(): void
    {
        $res = $this->post($this->app(), '/admin/pages/create', [
            'title' => '', 'slug' => '', 'parent' => '/mag', 'template' => 'review', 'parent_given' => '1',
            'fields' => '{}', 'body' => '', 'retemplate' => '1',
        ], '/admin/pages/new');

        self::assertSame(200, $res->getStatusCode());
        $card = $this->card((string) $res->getBody());
        self::assertFalse($card['parent']['asked']);
        self::assertSame('review', $card['template']['value']);
        self::assertSame('New Review in Magazine', $card['heading']);
        self::assertStringContainsString('Template changed to Review', (string) $res->getBody());
    }

    // ─── Existing page ───

    public function testExistingPageShowsBothAsText(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages/mag/one/edit')->getBody();
        $card = $this->card($html);
        self::assertStringContainsString('In <a href="/admin/pages/mag/edit">Magazine</a>', html_entity_decode($html));
        self::assertNull($card['parent']['value'], 'the parent is not posted');
        self::assertFalse($card['template']['asked']);
        self::assertTrue($card['template']['change']);
        self::assertSame('review', $card['template']['value']);
        self::assertSame("In Magazine\nTemplate: Review Change\n", $card['text']);

        // Only one template fits: no Change.
        $card = $this->form($app, '/admin/pages/news/first/edit');
        self::assertFalse($card['template']['change']);
        self::assertSame('article', $card['template']['value']);

        // Top level: under the homepage; the homepage itself has no parent.
        self::assertStringContainsString('At the top level, under Home', $this->form($app, '/admin/pages/about/edit')['text']);
        self::assertStringNotContainsString('top level', $this->form($app, '/admin/pages/~/edit')['text']);
    }

    public function testParentTheUserMayNotOpenIsNoLink(): void
    {
        $app = $this->app(Role::EDITOR);
        $this->site->write('site/content/pages/mag/page.txt', "Title: Magazine\nStatus: published\nRoles: admin\nAllowedChildTemplates: article, review\n---\n");
        $this->site->write('site/content/pages/mag/one/review.txt', "Title: One\nStatus: published\nRoles: editor\n---\nText\n");
        $html = (string) $this->get($this->reboot(Role::EDITOR), '/admin/pages/mag/one/edit')->getBody();

        self::assertStringContainsString('In <strong>Magazine</strong>', $html);
        self::assertStringNotContainsString('href="/admin/pages/mag/edit"', explode('id="placement-parent"', $html)[1]);
    }

    public function testStoredTemplateTheParentDoesNotAllowIsShownAndKept(): void
    {
        $app  = $this->app();
        $file = $this->dir('news/odd/note.txt');
        $was  = file_get_contents($file);
        $html = (string) $this->get($app, '/admin/pages/news/odd/edit')->getBody();
        $card = $this->card($html);

        // Before: no matching <option>, the browser posted the first one.
        self::assertSame('note', $card['template']['value']);
        self::assertSame(['note', 'article'], $card['template']['options']);
        self::assertTrue($card['template']['change']);
        self::assertStringContainsString('id="template-problem"', $html);
        self::assertStringContainsString('the template “note”, which is not allowed in “News”', $html);

        // The server still refuses it, and changes nothing.
        $data = ['title' => 'Odd', 'slug' => 'odd', 'visibility_status' => 'published', 'fields' => '{}', 'body' => 'New'];
        $res  = $this->post($app, '/admin/pages/news/odd/update', $data + ['template' => 'note'], '/admin/pages/about/edit');
        self::assertSame(422, $res->getStatusCode());
        self::assertSame('note', $this->card((string) $res->getBody())['template']['value']);
        self::assertSame($was, file_get_contents($file));

        // Picked by the editor: saved.
        $res = $this->post($app, '/admin/pages/news/odd/update', $data + ['template' => 'article'], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringNotContainsString('id="template-problem"', (string) $this->get($app, '/admin/pages/news/odd/edit')->getBody());
    }

    public function testStoredTemplateWithoutAFileIsShownAndKept(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages/ghost/edit')->getBody();
        self::assertSame('ghost', $this->card($html)['template']['value']);
        self::assertStringContainsString('which this site does not have', $html);

        $res = $this->post($app, '/admin/pages/ghost/update', ['title' => 'Ghost 2', 'slug' => 'ghost', 'template' => 'ghost',
            'visibility_status' => 'published', 'fields' => '{}', 'body' => 'New'], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('ghost', $this->form($app, '/admin/pages/ghost/edit')['template']['value']);
    }

    // ─── Label ───

    public function testLabelIsShownWhereverTheAdminNamesATemplate(): void
    {
        $app = $this->app();
        self::assertStringContainsString('<span class="tpl">Review</span>', (string) $this->get($app, '/admin/pages?view=streams&stream=/mag')->getBody());
        self::assertMatchesRegularExpression('~<code>review</code>\s*Review~', (string) $this->get($app, '/admin/settings')->getBody());
        // Not a string, or no manifest: the file name.
        self::assertMatchesRegularExpression('~<option value="plain" >plain</option>~', (string) $this->get($app, '/admin/pages/new')->getBody());

        // Filter and `list:` column of a stream with several templates.
        $this->site->write('site/content/pages/mag/two/article.txt', "Title: Two\nStatus: published\n---\n");
        $this->site->write('site/templates/review.blocks.yaml', "label: Review\nlist: { columns: [title, template] }\n");
        $html = (string) $this->get($this->reboot(), '/admin/pages?view=streams&stream=/mag')->getBody();
        self::assertStringContainsString('<option value="review">Review (1)</option>', $html);
        self::assertStringContainsString('<span class="rec-col">Review</span>', $html);

        // A refused drag & drop names it too.
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/news', 'order' => ['one'], 'moved' => ['from' => '/mag/one']], '/admin/pages/new');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('Review', json_decode((string) $res->getBody(), true)['error']);
        self::assertFileExists($this->dir('mag/one/review.txt'));
    }

    public function testCzechWording(): void
    {
        $card = $this->form($this->app(locale: 'cs'), '/admin/pages/new?parent=/mag');
        self::assertSame('Nová stránka: Article <b> v sekci Magazine', $card['heading']);
        self::assertSame("V sekci Magazine\n", $card['text']);
    }

    public function testTranslationTabAsksNeither(): void
    {
        $this->app();
        $this->site->configure(['languages' => ['en' => ['label' => 'English'], 'cs' => ['label' => 'Čeština']]]);
        $html = (string) $this->get($this->reboot(), '/admin/pages/news/odd/edit?lang=cs')->getBody();

        self::assertStringContainsString('id="page-address"', $html);
        self::assertStringNotContainsString('name="template"', $html);
        self::assertStringNotContainsString('id="template-problem"', $html);
        self::assertStringNotContainsString('id="template-switch-dialog"', $html);
    }

    public function testContributorSeesTextOnReadOnlyPagesAndMayCreateRecords(): void
    {
        $app  = $this->app(Role::CONTRIBUTOR);
        $card = $this->form($app, '/admin/pages/mag/one/edit');
        self::assertFalse($card['template']['change'], 'a read-only page offers no Change');

        $card = $this->form($app, '/admin/pages/new?parent=/news');
        self::assertSame('article', $card['template']['value']);
        self::assertFalse($card['parent']['asked']);
    }
}
