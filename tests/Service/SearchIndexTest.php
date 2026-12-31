<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\TestCase;
use Station0\Service\AccessPolicy;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentIndex;
use Station0\Service\ContentRepository;
use Station0\Service\ContentSearch;
use Station0\Service\Languages;
use Station0\Service\SearchIndex;
use Station0\Tests\Support\RecordedStatement;

/**
 * Full-text search: matching (diacritics, prefixes, blocks, fields), the
 * index following the content (repository writes, hand edits, deletes),
 * public rules (live, members-only, collections opt-in, languages), admin
 * rules (drafts, group roles) and snippet escaping. Each "request" is a new
 * ContentIndex + repositories + SearchIndex on the same cache dir.
 */
final class SearchIndexTest extends TestCase
{
    private string $root;
    private string $pages;
    private string $collections;
    private string $cache;
    private array $languages = [];
    private array $access = [];
    private ?\Closure $schema = null;

    protected function setUp(): void
    {
        if (!SearchIndex::ftsAvailable()) {
            $this->markTestSkipped('SQLite without FTS5');
        }
        $this->root        = sys_get_temp_dir() . '/s0-search-' . bin2hex(random_bytes(6));
        $this->pages       = $this->root . '/pages';
        $this->collections = $this->root . '/collections';
        $this->cache       = $this->root . '/cache';
        mkdir($this->pages, 0775, true);
        mkdir($this->collections, 0775, true);
        mkdir($this->cache, 0775, true);

        $this->page('/', 'Domů', 'Vítejte na webu.');
        $this->page('/o-nas', 'O nás', "Jsme malé **české** studio z Brna.\n\n![Tým v kanceláři](team.jpg)");
        $this->page('/blog', 'Blog', 'Články.');
        $this->page('/blog/stranky', 'Stránky bez databáze', 'Ploché soubory místo SQL.', "Summary: Krátký úvod k plochým souborům\n");
        $this->page('/blog/koncept', 'Koncept článku', 'Tajný návrh o žirafách.', "Status: draft\n");
        $this->page('/blog/brzy', 'Brzy venku', 'Naplánovaný text o žirafách.', "PublishAt: 2999-01-01 00:00\n");
        $this->page('/clenove', 'Pro členy', 'Interní zpráva o žirafách.', "Access: members\n");
        $this->page('/bloky', 'Bloky', "- type: text\n  body: Úvodní **text** bloku\n- type: quote\n  text: Citát o kolibřících\n  photo: kolibrik.jpg\n  secret: neindexovat-tohle\n");

        $this->item('products', 'chair', 'Židle Thonet', "Material: ohýbané dřevo\n", 'Klasická kavárenská židle.');
        $this->item('people', 'eva', 'Eva Nováková', '', 'Ředitelka.');
        file_put_contents($this->collections . '/products/_collection.yaml', "label: Produkty\nsearch: true\nfields:\n  material: { type: text, label: Materiál }\n");
        file_put_contents($this->collections . '/people/_collection.yaml', "label: Lidé\ngroup: Team\n");
        $this->age($this->root);
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    // ─── Matching ───

    public function testDiacriticsInsensitiveBothWays(): void
    {
        $this->assertSame(['/o-nas'], $this->pagePaths($this->site('ceske')));
        $this->assertSame(['/o-nas'], $this->pagePaths($this->site('ČESKÉ')));
    }

    public function testPrefixAndAllWordsRequired(): void
    {
        $this->assertSame(['/blog/stranky'], $this->pagePaths($this->site('stran')));
        $this->assertSame(['/blog/stranky'], $this->pagePaths($this->site('ploch soub')));
        $this->assertSame([], $this->pagePaths($this->site('ploch žirafa')));
    }

    public function testTitleRanksAboveBody(): void
    {
        $this->page('/zminka', 'Jiná věc', 'Tady se mluví o databázi.');
        $paths = $this->pagePaths($this->site('databáze'));
        $this->assertSame('/blog/stranky', $paths[0]);
    }

    public function testFieldsBlocksAndAltTextAreIndexed(): void
    {
        $this->assertSame(['/blog/stranky'], $this->pagePaths($this->site('úvod plochým')), 'Summary front matter');
        $this->assertSame(['/bloky'], $this->pagePaths($this->site('kolibřících')), 'block field');
        $this->assertSame(['/bloky'], $this->pagePaths($this->site('úvodní text')), 'text block');
        $this->assertSame(['/o-nas'], $this->pagePaths($this->site('kanceláři')), 'image alt text');
        $this->assertSame([], $this->pagePaths($this->site('kolibrik')), 'image file names are not text');
    }

    public function testLineBreakInATableCellSeparatesWords(): void
    {
        $this->page('/tab', 'Tab', "| a |\n| --- |\n| jablko<br>hruska |");
        self::assertSame(['/tab'], $this->pagePaths($this->site('hruska')));
    }

    public function testSearchFalseInSchemaSkipsAField(): void
    {
        $this->schema = fn (string $kind, string $name): array => $kind === 'block' && $name === 'quote'
            ? [['name' => 'text', 'type' => 'textarea'], ['name' => 'secret', 'type' => 'text', 'search' => false]]
            : [];
        $this->assertSame([], $this->pagePaths($this->site('neindexovat')));
        $this->schema = null;
        // Another fingerprint (no schema files here) — a new index without the closure sees it.
        $this->assertSame(['/bloky'], $this->pagePaths($this->site('kolibřících')));
    }

    public function testSearchFalseInCollectionSchema(): void
    {
        file_put_contents($this->collections . '/products/_collection.yaml',
            "label: Produkty\nsearch: true\nfields:\n  material: { type: text }\n  supplier: { type: text, search: false }\n");
        $this->item('products', 'table', 'Stůl', "Material: dub\nSupplier: Tajný dodavatel\n", 'Jídelní stůl.');
        $this->assertSame(['Stůl'], $this->itemTitles($this->site('dub')));
        $this->assertSame([], $this->itemTitles($this->site('dodavatel')));
        $this->assertSame([], $this->search()->admin('dodavatel'));
    }

    public function testQuerySyntaxIsNeverPassedThrough(): void
    {
        $this->assertSame('"o"* "nas"*', SearchIndex::matchExpression('o-nas'));
        $this->assertSame('"title"* "x"* "near"* "a"* "b"*', SearchIndex::matchExpression('title:x NEAR(a b) "'));
        $this->assertNull(SearchIndex::matchExpression(' ** "" '));
        $this->assertSame(0, $this->site('"')['total']);
        $this->assertSame(0, $this->site('AND OR NOT')['total']);
    }

    public function testSnippetIsEscapedWithOnlyMarks(): void
    {
        $this->page('/xss', 'Pozor', 'Text <script>alert(1)</script> & <b>tučný</b> šroubek "uvozovky"', "Summary: <img src=x onerror=alert(1)> šroubek\n");
        $hit = $this->site('šroubek')['results'][0];
        $html = $hit['snippetHtml'] . $hit['titleHtml'];
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('<mark>šroubek</mark>', $html);
        $this->assertSame($html, strip_tags($html, '<mark>'));
    }

    public function testMarkedHtmlClosesACutMark(): void
    {
        $this->assertSame('a <mark>b</mark>', SearchIndex::markedHtml("a \x01b"));
        $this->assertSame('&lt;i&gt; <mark>x</mark>', SearchIndex::markedHtml("<i> \x01x\x02"));
    }

    // ─── Marks: only for the results returned ───

    public function testMarksAreMadeOnlyForTheResultsReturned(): void
    {
        foreach (range(1, 6) as $i) {
            $this->page('/blog/clanek-' . $i, 'Článek ' . $i, 'Opakovaný obsah.', $i === 1 ? "Status: draft\n" : '');
        }
        $keys   = fn (array $res): array => array_map(fn (array $r): string => 'page:' . $r['page']->urlPath . ':', $res['results']);
        $search = $this->search();
        $log    = RecordedStatement::on($search->index());

        $res = $search->site('opakovaný', ['limit' => 2, 'offset' => 2]);
        $this->assertSame(5, $res['total']);
        $this->assertCount(2, $res['results']);
        $this->assertCount(2, $log, 'one query for the matches, one for the marks');
        $this->assertStringNotContainsString('snippet', $log[0][0]);
        $this->assertSame($keys($res), RecordedStatement::marked($log));

        $log->exchangeArray([]);
        $this->assertSame([], $search->site('opakovaný', ['offset' => 50])['results']);
        $this->assertCount(1, $log, 'nothing to mark behind the last page');

        $log->exchangeArray([]);
        $this->assertCount(3, $search->admin('opakovaný', null, 3));
        $this->assertCount(3, RecordedStatement::marked($log) ?? []);
    }

    public function testEveryPageOfResultsHasItsOwnMarks(): void
    {
        foreach (range(1, 5) as $i) {
            $this->page('/blog/clanek-' . $i, 'Článek ' . $i, "Opakovaný obsah číslo{$i}." . str_repeat(' slovo', $i * 3));
        }
        $this->item('products', 'desk', 'Opakovaný stůl', "Material: opakovaný dub\n", 'Psací.');
        $rows = fn (array $res): array => array_map(
            fn (array $r): array => [$r['kind'], $r['title'], $r['titleHtml'], $r['snippetHtml'], $r['score']], $res['results']);
        $all = $this->site('opakovaný');
        $this->assertSame(6, $all['total']);
        $this->assertSame(
            ['kind', 'title', 'url', 'page', 'item', 'collection', 'titleHtml', 'snippetHtml', 'score'],
            array_keys($all['results'][0]),
        );
        $paged = [];
        foreach ([0, 2, 4] as $offset) {
            $paged = [...$paged, ...$rows($this->site('opakovaný', ['limit' => 2, 'offset' => $offset]))];
        }
        $this->assertSame($rows($all), $paged);

        foreach ($all['results'] as $r) {
            if ($r['kind'] === 'page') {
                $this->assertSame($r['title'], $r['titleHtml']);
                $this->assertStringContainsString('<mark>Opakovaný</mark> obsah číslo' . substr($r['title'], -1), $r['snippetHtml']);
            }
        }
        $item = $this->site('opakovaný', ['kinds' => 'item', 'collections' => ['products']])['results'];
        $this->assertSame([['<mark>Opakovaný</mark> stůl', '<mark>opakovaný</mark> dub']],
            array_map(fn (array $r): array => [$r['titleHtml'], $r['snippetHtml']], $item), 'fields when the body has no match');
    }

    public function testMarksOfATranslationComeFromTheTranslation(): void
    {
        $this->languages = ['cs' => ['label' => 'Čeština'], 'en' => ['label' => 'English']];
        file_put_contents($this->pages . '/o-nas/page.txt', "Title: Studio\n---\nStudio z Brna.\n");
        file_put_contents($this->pages . '/o-nas/page.en.txt', "Title: Our studio\n---\nA small studio.\n");
        $marks = fn (array $r): array => [$r['titleHtml'], $r['snippetHtml']];
        $cs = ['<mark>Studio</mark>', '<mark>Studio</mark> z Brna.'];
        $en = ['Our <mark>studio</mark>', 'A small <mark>studio</mark>.'];

        $this->assertSame([$cs], array_map($marks, $this->site('studio')['results']));
        $this->assertSame([$en], array_map($marks, $this->site('studio', [], false, 'en')['results']));
        $admin = array_column($this->search()->admin('studio'), null, 'lang');
        $this->assertSame($cs, $marks($admin['cs']));
        $this->assertSame($en, $marks($admin['en']));
    }

    public function testAMatchGoneBeforeItsMarksKeepsAPlainTitle(): void
    {
        $this->page('/zz', 'Pštros <b>', 'Pštros běží.');
        $this->search()->index()->sync();
        $file = $this->cache . '/' . SearchIndex::FILE;
        $id   = fn (string $path): mixed => (new \PDO('sqlite:' . $file))->query("SELECT id FROM docs WHERE path = '{$path}'")->fetchColumn();
        $was  = $id('/zz');

        // Between the two queries another request drops the document; a draft gets its row id.
        $between = function () use ($file): bool {
            $db = new \PDO('sqlite:' . $file);
            $db->exec("UPDATE docs SET key = 'page:/tajne:', path = '/tajne', title = 'Tajné' WHERE path = '/zz'");
            $db->exec("UPDATE fts SET title = 'Tajné', body = 'Tajný pštros' WHERE rowid = (SELECT id FROM docs WHERE path = '/tajne')");
            return true;
        };
        $res = $this->search()->admin('pštros', null, 20, $between);
        $this->assertSame($was, $id('/tajne'));
        $this->assertSame([['Pštros &lt;b&gt;', '']], array_map(fn (array $r): array => [$r['titleHtml'], $r['snippetHtml']], $res));
    }

    public function testFailingMarksQueryStillGivesTheResults(): void
    {
        $file = $this->cache . '/' . SearchIndex::FILE;
        $this->search()->index()->sync();
        $res = $this->search()->admin('stránky', null, 20, function () use ($file): bool {
            (new \PDO('sqlite:' . $file))->exec('DROP TABLE fts');
            return true;
        });
        $this->assertSame([['Stránky bez databáze', '']], array_map(fn (array $r): array => [$r['titleHtml'], $r['snippetHtml']], $res));
    }

    // ─── Public rules ───

    public function testPublicSearchLeavesOutDraftScheduledAndMembersOnly(): void
    {
        $this->assertSame([], $this->pagePaths($this->site('žirafách')));
        $this->assertSame(['/clenove'], $this->pagePaths($this->site('žirafách', [], true)), 'signed-in visitors see members-only pages');
    }

    public function testMembersModeHidesEverythingButPublicPaths(): void
    {
        $this->access = ['mode' => 'members', 'public' => ['/o-nas']];
        $this->assertSame(['/o-nas'], $this->pagePaths($this->site('studio')));
        $this->assertSame([], $this->pagePaths($this->site('ploché')));
        $this->assertSame([], $this->itemTitles($this->site('židle')), 'items are gated in members mode');
        $this->assertSame(['Židle Thonet'], $this->itemTitles($this->site('židle', [], true)));
    }

    public function testCollectionsArePublicOnlyWithSearchTrue(): void
    {
        $this->assertSame(['Židle Thonet'], $this->itemTitles($this->site('ohýbané')));
        $this->assertSame([], $this->itemTitles($this->site('ředitelka')), 'people has no search: true');
        $this->assertSame([], $this->itemTitles($this->site('ohýbané', ['collections' => ['other']])));
        $this->assertSame([], $this->itemTitles($this->site('ohýbané', ['kinds' => 'page'])));
        $res = $this->site('ohýbané');
        $this->assertNull($res['results'][0]['url']);
        $this->assertSame('products', $res['results'][0]['collection']);
    }

    public function testLimitOffsetAndTotal(): void
    {
        foreach (range(1, 5) as $i) {
            $this->page('/blog/clanek-' . $i, 'Článek ' . $i, 'Opakovaný obsah.');
        }
        $res = $this->site('opakovaný', ['limit' => 2, 'offset' => 2]);
        $this->assertSame(5, $res['total']);
        $this->assertCount(2, $res['results']);
    }

    // ─── Admin rules ───

    public function testAdminSeesDraftsAndRespectsGroupRoles(): void
    {
        $search = $this->search();
        $titles = array_column($search->admin('žirafách'), 'title');
        sort($titles);
        $this->assertSame(['Brzy venku', 'Koncept článku', 'Pro členy'], $titles);
        $hit = $search->admin('koncept')[0];
        $this->assertSame('draft', $hit['state']);
        $this->assertSame('/admin/pages/blog/koncept/edit', $hit['url']);
        $this->assertSame('/admin/pages/~/edit', $search->admin('vítejte')[0]['url']);

        $this->assertSame('/admin/collections/people/eva/edit', $search->admin('ředitelka')[0]['url']);
        $this->assertSame('Lidé', $search->admin('ředitelka')[0]['context']);
        $this->assertSame([], $search->admin('ředitelka', fn (string $c): bool => $c !== 'people'));
    }

    // ─── Freshness ───

    public function testFollowsRepositoryWritesRenamesAndDeletes(): void
    {
        $this->assertSame(1, $this->site('ploché')['total']);

        [$pages] = $this->repos();
        $page = $pages->find('/blog/stranky');
        $page->body = 'Nově o kaktusech.';
        $pages->save($page);
        $this->assertSame(['/blog/stranky'], $this->pagePaths($this->site('kaktus')));
        $this->assertSame(0, $this->site('ploché soubory')['total']);

        [$pages] = $this->repos();
        $pages->rename($pages->find('/blog/stranky'), 'kaktusy');
        $this->assertSame(['/blog/kaktusy'], $this->pagePaths($this->site('kaktus')));

        [$pages] = $this->repos();
        $pages->delete('/blog/kaktusy');
        $this->assertSame(0, $this->site('kaktus')['total']);
    }

    public function testSameInstanceSeesItsOwnWrite(): void
    {
        [$pages, $items, $index] = $this->repos();
        $search = new ContentSearch($this->index($index, $pages, $items), $pages, $items, new Languages($this->languages));
        $this->assertSame(0, $search->site('mravenec')['total']);
        $item = $items->find('products', 'chair');
        $item->body = 'Mravenec na židli.';
        $items->save($item);
        // A new SearchIndex in the same request (index already synced once per instance).
        $search = new ContentSearch($this->index($index, $pages, $items), $pages, $items, new Languages($this->languages));
        $this->assertSame(['Židle Thonet'], $this->itemTitles($search->site('mravenec')));
    }

    public function testHandEditsShowUpInMtimeMode(): void
    {
        $this->assertSame(0, $this->site('pelikán')['total']);
        sleep(1); // a new mtime second for the stat signature
        file_put_contents($this->pages . '/o-nas/page.txt', "Title: O nás\n---\nPelikán na střeše.\n");
        $this->assertSame(['/o-nas'], $this->pagePaths($this->site('pelikán')));
        unlink($this->pages . '/o-nas/page.txt');
        rmdir($this->pages . '/o-nas');
        $this->assertSame(0, $this->site('pelikán')['total']);
    }

    public function testUnchangedContentIsNotIndexedAgain(): void
    {
        $this->site('web');
        [$pages, $items, $index] = $this->repos();
        $search = $this->index($index, $pages, $items);
        $res = $search->sync();
        $this->assertSame(0, $res['indexed']);
        $this->assertSame(0, $res['removed']);
        $this->assertSame(10, $search->count());
    }

    public function testBrokenFileIsRebuilt(): void
    {
        $this->site('web');
        file_put_contents($this->cache . '/' . SearchIndex::FILE, 'not a database');
        @unlink($this->cache . '/' . SearchIndex::FILE . '-wal');
        @unlink($this->cache . '/' . SearchIndex::FILE . '-shm');
        $this->assertSame(['/o-nas'], $this->pagePaths($this->site('ceske')));
    }

    // ─── Languages ───

    public function testTranslationsAreSearchedInTheirLanguage(): void
    {
        $this->languages = ['cs' => ['label' => 'Čeština'], 'en' => ['label' => 'English']];
        file_put_contents($this->pages . '/o-nas/page.en.txt', "Title: About us\nSlug: about-us\n---\nA small Czech studio.\n");

        $this->assertSame(['/o-nas'], $this->pagePaths($this->site('ceske')));
        $this->assertSame([], $this->pagePaths($this->site('studio small')));

        $en = $this->site('small studio', [], false, 'en');
        $this->assertSame(['/o-nas'], $this->pagePaths($en));
        $this->assertSame('/en/about-us', $en['results'][0]['url']);
        $this->assertSame([], $this->pagePaths($this->site('ceske', [], false, 'en')), '404 fallback: no Czech text in English');

        $this->languages['_fallback'] = 'content';
        $this->assertSame(['/blog/stranky'], $this->pagePaths($this->site('ploché', [], false, 'en')), 'content fallback: untranslated page');
        $this->assertSame([], $this->pagePaths($this->site('ceske', [], false, 'en')), 'translated page: only its translation counts');

        unset($this->languages['_fallback']);
        $admin = $this->search()->admin('small');
        $this->assertSame('en', $admin[0]['lang']);
        $this->assertSame('/admin/pages/o-nas/edit?lang=en', $admin[0]['url']);
        $this->assertSame('cs', $this->search()->admin('ceske')[0]['lang']);
    }

    // ─── Helpers ───

    /** @return array{0: ContentRepository, 1: CollectionRepository, 2: ContentIndex} */
    private function repos(): array
    {
        $langs = $this->langs();
        $index = new ContentIndex($this->pages, $this->collections, $langs, null, null, $this->cache);
        return [
            new ContentRepository($this->pages, null, null, $langs, null, null, $index),
            new CollectionRepository($this->collections, $langs, null, $index),
            $index,
        ];
    }

    private function langs(?string $current = null): Languages
    {
        $config = $this->languages;
        $fallback = $config['_fallback'] ?? '404';
        unset($config['_fallback']);
        $langs = new Languages($config, $fallback);
        if ($current !== null) {
            $langs->setCurrent($current);
        }
        return $langs;
    }

    private function index(ContentIndex $index, ContentRepository $pages, CollectionRepository $items): SearchIndex
    {
        return new SearchIndex($index, $pages, $items, $this->cache . '/' . SearchIndex::FILE, $this->schema, null, $this->langs());
    }

    private function search(?string $lang = null): ContentSearch
    {
        $langs = $this->langs($lang);
        $index = new ContentIndex($this->pages, $this->collections, $langs, null, null, $this->cache);
        $pages = new ContentRepository($this->pages, null, null, $langs, null, null, $index);
        $items = new CollectionRepository($this->collections, $langs, null, $index);
        $access = new AccessPolicy($this->access, fn (string $p) => $pages->in('')->find($p));
        return new ContentSearch(
            new SearchIndex($index, $pages, $items, $this->cache . '/' . SearchIndex::FILE, $this->schema, null, $langs),
            $pages,
            $items,
            $langs,
            $access,
        );
    }

    private function site(string $q, array $options = [], bool $authenticated = false, ?string $lang = null): array
    {
        return $this->search($lang)->site($q, $options + ['limit' => 50], $authenticated);
    }

    /** @return list<string> */
    private function pagePaths(array $res): array
    {
        return array_values(array_map(fn (array $r) => $r['page']->urlPath, array_filter($res['results'], fn (array $r) => $r['kind'] === 'page')));
    }

    /** @return list<string> */
    private function itemTitles(array $res): array
    {
        return array_values(array_map(fn (array $r) => $r['title'], array_filter($res['results'], fn (array $r) => $r['kind'] === 'item')));
    }


    private function page(string $path, string $title, string $body, string $front = ''): void
    {
        $dir = rtrim($this->pages . $path, '/');
        @mkdir($dir, 0775, true);
        file_put_contents("{$dir}/page.txt", "Title: {$title}\n{$front}---\n{$body}\n");
    }

    private function item(string $collection, string $slug, string $title, string $front, string $body): void
    {
        @mkdir("{$this->collections}/{$collection}/{$slug}", 0775, true);
        file_put_contents("{$this->collections}/{$collection}/{$slug}/item.txt", "Title: {$title}\n{$front}---\n{$body}\n");
    }

    private function age(string $path, int $seconds = 10): void
    {
        $t  = time() - $seconds;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $f) {
            touch((string) $f, $t);
        }
        touch($path, $t);
    }
}
