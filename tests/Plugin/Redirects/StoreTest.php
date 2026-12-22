<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Redirects;

use PHPUnit\Framework\TestCase;
use Station0\Plugin\Redirects\Store;
use Station0\Tests\FullDisk;

final class StoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-redirects-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/cache', 0775, true);
    }

    protected function tearDown(): void
    {
        FullDisk::off();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function store(): Store
    {
        return new Store($this->dir . '/_redirects.yaml', $this->dir . '/cache/redirects.php', fn () => ['/admin']);
    }

    /** @return list<string> "from → to" in file order */
    private function rules(Store $store): array
    {
        return array_map(fn (array $r) => $r['from'] . ' → ' . ($r['to'] ?? $r['status']), $store->load()['rules']);
    }

    public function testSaveWritesYamlAndCompiles(): void
    {
        $store = $this->store();
        $store->save(['from' => '/old', 'to' => '/new']);
        $store->save(['from' => '/gone', 'status' => 410]);

        $yaml = (string) file_get_contents($this->dir . '/_redirects.yaml');
        self::assertStringStartsWith('# Redirect rules', $yaml);
        self::assertStringContainsString("- from: /old\n  to: /new\n", $yaml);
        self::assertStringContainsString("status: 410", $yaml);
        self::assertSame('/new', $this->store()->matcher()->match('/old')['location']);
    }

    public function testAFullDiskKeepsTheRules(): void
    {
        $this->store()->save(['from' => '/old', 'to' => '/new']);
        $yaml = file_get_contents($this->dir . '/_redirects.yaml');

        FullDisk::on($this->dir);
        try {
            @$this->store()->save(['from' => '/other', 'to' => '/new']);
            $failed = false;
        } catch (\RuntimeException) {
            $failed = true;
        }
        FullDisk::off();

        self::assertSame($yaml, file_get_contents($this->dir . '/_redirects.yaml'));
        self::assertTrue($failed);
        self::assertSame('/new', $this->store()->matcher()->match('/old')['location']);
        self::assertSame([], glob($this->dir . '/{,cache/}{,.}*.tmp*', GLOB_BRACE));
    }

    /** Only the compiled copy does not fit: the saved rules apply all the same, no older set does. */
    public function testAnUnwritableCompiledCopyStillRedirects(): void
    {
        $this->store()->save(['from' => '/old', 'to' => '/new', 'force' => true]);
        FullDisk::on($this->dir . '/cache');
        @$this->store()->save(['from' => '/other', 'to' => '/new', 'force' => true]);
        @$this->store()->save(['from' => '/plain', 'to' => '/new']);
        $exact = @$this->store()->matcher()->match('/plain')['location'] ?? null;
        $force = @$this->store()->forceMatcher()->match('/other', '', true)['location'] ?? null;
        FullDisk::off();
        self::assertSame(['/new', '/new'], [$exact, $force]);
        self::assertSame('/new', $this->store()->forceMatcher()->match('/other', '', true)['location']);
    }

    public function testDuplicateLoopsAndInvalidRulesAreRefused(): void
    {
        $store = $this->store();
        $store->save(['from' => '/a', 'to' => '/b']);
        $store->save(['from' => '/b', 'to' => '/c']);

        $refused = fn (array $raw) => (function () use ($store, $raw) {
            try {
                $store->save($raw);
            } catch (\InvalidArgumentException $e) {
                return $e->getMessage();
            }
            return null;
        })();

        self::assertSame('A rule for this source already exists.', $refused(['from' => '/a/', 'to' => '/x']));
        self::assertStringContainsString('redirect loop: /c → /a → /b → /c', $refused(['from' => '/c', 'to' => '/a']));
        self::assertStringContainsString('loop', $refused(['from' => '/self', 'to' => '/self']));
        self::assertStringContainsString('cannot be under /admin', $refused(['from' => '/admin/x', 'to' => '/y']));
        self::assertSame(['/a → /b', '/b → /c'], $this->rules($store));
    }

    public function testReplaceKeepsPositionAndRemoveDeletes(): void
    {
        $store = $this->store();
        $a = $store->save(['from' => '/a', 'to' => '/x']);
        $store->save(['from' => '/b', 'to' => '/y']);
        $store->save(['from' => '/a2', 'to' => '/z'], $a['id']);

        self::assertSame(['/a2 → /z', '/b → /y'], $this->rules($store));
        self::assertTrue($store->remove($store->load()['rules'][1]['id']));
        self::assertFalse($store->remove('nope'));
        self::assertSame(['/a2 → /z'], $this->rules($store));
    }

    public function testMoveAddsOneSubtreeRuleAndFlattensChains(): void
    {
        $store = $this->store();
        $store->save(['from' => '/old-team', 'to' => '/team/lead']);

        $store->recordMove('/team', '/about/team', 'Renamed in admin');
        self::assertSame(['/old-team → /about/team/lead', '/team/{path*} → /about/team/{path}'], $this->rules($store));
        $auto = $store->load()['rules'][1];
        self::assertSame(date('Y-m-d'), $auto['auto']);
        self::assertSame('Renamed in admin', $auto['note']);

        // Second move: A→B then B→C leaves A→C and B→C, never a chain.
        $store->recordMove('/about/team', '/people');
        self::assertSame([
            '/old-team → /people/lead',
            '/team/{path*} → /people/{path}',
            '/about/team/{path*} → /people/{path}',
        ], $this->rules($store));

        $m = $this->store()->matcher();
        self::assertSame('/people/lead/x', $m->match('/team/lead/x')['location']);
        self::assertSame('/people', $m->match('/about/team')['location']);
        self::assertSame(['/people/lead'], array_map(fn ($i) => $i['via'] ?? $i['rule']['to'], [$m->incoming('/people/lead')[0]]));
        self::assertCount(3, $m->incoming('/people/lead'));
    }

    public function testRenamingBackRemovesTheRule(): void
    {
        $store = $this->store();
        $store->recordMove('/a', '/b');
        $store->recordMove('/b', '/a');
        self::assertSame(['/b/{path*} → /a/{path}'], $this->rules($store));

        $store->recordMove('/a', '/b');
        self::assertSame(['/a/{path*} → /b/{path}'], $this->rules($store));
    }

    public function testHandEditedRulesAndStaleCompiledFile(): void
    {
        file_put_contents($this->dir . '/_redirects.yaml', "- from: /x\n  to: /y\n- from: /bad\n  to: nowhere\n");
        $store = $this->store();
        self::assertSame('/y', $store->matcher()->match('/x')['location']);
        self::assertCount(1, $store->load()['invalid']);

        // A later hand edit is picked up once the YAML is newer than the compiled file.
        file_put_contents($this->dir . '/_redirects.yaml', "- from: /x\n  to: /z\n");
        touch($this->dir . '/_redirects.yaml', time() + 5);
        self::assertSame('/z', $this->store()->matcher()->match('/x')['location']);

        // The per-request force check reads only the small force file, without a stat.
        file_put_contents($this->dir . '/_redirects.yaml', "- from: /x\n  to: /w\n  force: true\n");
        touch($this->dir . '/_redirects.yaml', time() + 10);
        self::assertFalse($this->store()->forceMatcher()->hasForce());
        self::assertSame('/w', $this->store()->matcher()->match('/x', '', true)['location']);   // recompiled
        self::assertTrue($this->store()->forceMatcher()->hasForce());
        self::assertCount(1, (include $this->dir . '/cache/redirects.force.php')['rules']);
    }

    public function testInvalidRulesAreKeptAndBrokenYamlIsNeverOverwritten(): void
    {
        file_put_contents($this->dir . '/_redirects.yaml', "- from: /bad\n  to: nowhere\n");
        $store = $this->store();
        $store->save(['from' => '/ok', 'to' => '/fine']);
        self::assertStringContainsString('to: nowhere', (string) file_get_contents($this->dir . '/_redirects.yaml'));

        file_put_contents($this->dir . '/_redirects.yaml', "- from: [unclosed\n");
        $this->expectException(\RuntimeException::class);
        try {
            $this->store()->save(['from' => '/a', 'to' => '/b']);
        } finally {
            self::assertSame("- from: [unclosed\n", file_get_contents($this->dir . '/_redirects.yaml'));
        }
    }

    public function testForConfigForSiteTasks(): void
    {
        $store = Store::forConfig(['adminPath' => '/admin', 'paths' => ['content' => $this->dir, 'cache' => $this->dir . '/cache']]);
        $store->recordMove('/old', '/new', 'Renamed by the import task');
        self::assertSame('/new/x', $this->store()->matcher()->match('/old/x')['location']);
        self::assertContains('/admin', $store->reserved());
    }

    public function testImport(): void
    {
        $store = $this->store();
        $store->save(['from' => '/exists', 'to' => '/x']);
        $result = $store->import([
            ['from', 'to', 'status'],
            ['/index.php?id=12', '/about', ''],
            ['/2019/05/post.html', '/blog/post', '308'],
            ['/exists', '/y', ''],
            ['/admin/x', '/y', ''],
            ['/old-shop', '', '410'],
        ]);
        self::assertSame(3, $result['added']);
        self::assertCount(2, $result['errors']);
        self::assertSame(['/exists → /x', '/index.php → /about', '/2019/05/post.html → /blog/post', '/old-shop → 410'], $this->rules($store));
    }

    public function testImportReportsTheRowThatClosesALoop(): void
    {
        $store = $this->store();
        $store->save(['from' => '/kept', 'to' => '/new-home']);
        $result = $store->import([
            ['from', 'to', 'status'],
            ['/fine', '/target', ''],
            ['/a', '/b', ''],
            ['/b', '/c', ''],
            ['/admin/x', '/y', ''],
            ['/c', '/a', ''],           // closes /a → /b → /c
            ['/new-home', '/kept', ''], // closes a loop with the existing rule
            ['/also-fine', '/target', ''],
        ]);

        self::assertSame(['/kept → /new-home', '/fine → /target', '/a → /b', '/b → /c', '/also-fine → /target'], $this->rules($store));
        self::assertSame(4, $result['added']);
        self::assertCount(3, $result['errors']);
        self::assertStringStartsWith('line 5: ', $result['errors'][0]);
        self::assertStringStartsWith('line 6: This rule makes a redirect loop: /c → /a', $result['errors'][1]);
        self::assertStringStartsWith('line 7: This rule makes a redirect loop: /new-home → /kept', $result['errors'][2]);
    }

    public function testDeleteToParentAddsASubtreeRuleAndRetargetsIncomingRules(): void
    {
        $store = $this->store();
        $store->save(['from' => '/alias', 'to' => '/shop/chair']);
        $store->save(['from' => '/deep', 'to' => '/shop/chair/spec?x=1']);
        $store->save(['from' => '/older/{path*}', 'to' => '/shop/chair/{path}', 'auto' => '2026-01-01']);
        $store->save(['from' => '/gone-alias', 'to' => '/shop/chair', 'status' => 302]);
        $store->save(['from' => '/shop', 'to' => '/shop/chair']);   // shadowed by the live parent
        $store->save(['from' => '/elsewhere', 'to' => '/shop/chairs']);
        $store->save(['from' => '/en-alias', 'to' => '/shop/chair', 'lang' => 'en']);
        self::assertCount(5, $store->pointingInto('/shop/chair'));

        $store->recordDelete('/shop/chair', '/shop', 'parent', 'Deleted');
        self::assertSame([
            '/alias → /shop',
            '/deep → /shop',
            '/older/{path*} → /shop',
            '/gone-alias → /shop',
            '/elsewhere → /shop/chairs',
            '/en-alias → /shop/chair',   // another language's rule: untouched
            '/shop/chair/{path*} → /shop',
        ], $this->rules($store));

        $matcher = $this->store()->matcher();
        self::assertSame('/shop', $matcher->match('/shop/chair')['location']);
        self::assertSame('/shop', $matcher->match('/shop/chair/spec/a')['location']);
        self::assertSame(301, $matcher->match('/shop/chair')['status']);
        self::assertSame('/shop', $matcher->match('/older/x')['location']);
        self::assertSame(302, $matcher->match('/gone-alias')['status']);
        self::assertSame('Deleted', $store->load()['rules'][6]['note']);
        self::assertNotNull($store->load()['rules'][6]['auto']);
    }

    public function testDeleteAsGoneMakesTheSubtreeAndIncomingRules410(): void
    {
        $store = $this->store();
        $store->save(['from' => '/alias', 'to' => '/shop/chair']);
        $store->save(['from' => '/older/{path*}', 'to' => '/shop/chair/{path}']);
        $store->save(['from' => '/other', 'to' => '/about']);

        $store->recordDelete('/shop/chair', '/shop', 'gone');
        self::assertSame(['/alias → 410', '/older/{path*} → 410', '/other → /about', '/shop/chair/{path*} → 410'], $this->rules($store));
        $matcher = $this->store()->matcher();
        self::assertSame(410, $matcher->match('/shop/chair')['status']);
        self::assertSame(410, $matcher->match('/shop/chair/a/b')['status']);
        self::assertNull($matcher->match('/shop/chair/a')['location']);
    }

    public function testDeleteKeepChangesNothing(): void
    {
        $store = $this->store();
        $store->save(['from' => '/alias', 'to' => '/shop/chair']);
        $before = (string) file_get_contents($this->dir . '/_redirects.yaml');
        $store->recordDelete('/shop/chair', '/shop', 'keep');
        $store->recordDelete('/shop/chair', '/shop', 'bogus');
        self::assertSame($before, (string) file_get_contents($this->dir . '/_redirects.yaml'));
    }

    public function testDeleteInALanguageTouchesOnlyItsRules(): void
    {
        $store = $this->store();
        $store->save(['from' => '/company', 'to' => '/about-us/team', 'lang' => 'en']);
        $store->save(['from' => '/firma', 'to' => '/about-us/team']);   // neutral: folder paths

        $store->recordDelete('/about-us/team', '/about-us', 'parent', '', 'en');
        $rules = $store->load()['rules'];
        self::assertSame(['/company → /about-us', '/firma → /about-us/team', '/about-us/team/{path*} → /about-us'], $this->rules($store));
        self::assertSame('en', $rules[2]['lang']);

        // Retarget only: the neutral rule already covers that URL.
        $store->save(['from' => '/crew', 'to' => '/o-nas/tym', 'lang' => 'en']);
        $store->recordDelete('/o-nas/tym', '/o-nas', 'gone', '', 'en', false);
        self::assertSame('/crew → 410', $this->rules($store)[3]);
        self::assertCount(4, $store->load()['rules']);
    }
}
