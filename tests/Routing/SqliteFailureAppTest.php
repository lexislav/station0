<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use Monolog\Level;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\RelationIndex;
use Station0\Service\SearchIndex;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * The relation and search stores under storage trouble (shared hosting,
 * network storage, bursts): a busy / unopenable file gives an empty answer
 * and one warning, never a 500, and is never deleted; a damaged file is
 * replaced; `sqlite.journal` is used.
 */
final class SqliteFailureAppTest extends TestCase
{
    use BootsApp;

    private const TEMPLATE = '<h1>{{ page.title }}</h1>'
        . '{% for r in referrers("products/chair") %}<<{{ r.title }}>>{% endfor %}'
        . '{% for p in pages({references: "products/chair", via: "product"}) %}[{{ p.title }}]{% endfor %}'
        . 'S{{ search("chair").total }}';

    private function site(array $config = []): App
    {
        return $this->boot([], null, self::TEMPLATE, function (TestSite $site) use ($config): void {
            $site->configure($config);
            $site->write('site/templates/page.blocks.yaml', "fields:\n  product: { type: select, options_from: 'collection:products' }\n");
            $site->write('site/content/pages/blog/post/page.txt', "Title: Post\nStatus: published\nProduct: chair\n---\nAbout the chair\n");
            $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\n---\n");
        });
    }

    private function file(string $name): string
    {
        return $this->site->dir . '/writable/cache/' . $name;
    }

    /** @return list<string> warnings logged by the last app */
    private function warnings(string $needle): array
    {
        $out = [];
        foreach ($this->log->getRecords() as $r) {
            if ($r->level->value >= Level::Warning->value && str_contains($r->message, $needle)) {
                $out[] = $r->message;
            }
        }
        return $out;
    }

    public function testBusyRelationIndexAnswersEmptyAndKeepsTheFile(): void
    {
        $app = $this->site(['sqlite' => ['journal' => 'delete', 'busyMs' => 50]]);
        self::assertStringContainsString('<<Post>>[Post]', (string) $this->get($app, '/about')->getBody());
        $file  = $this->file(RelationIndex::FILE);
        $inode = fileinode($file);

        // Another process holds the file (a write in progress, a slow disk).
        $lock = new PDO('sqlite:' . $file);
        $lock->exec('BEGIN EXCLUSIVE');
        try {
            $res = $this->get($this->reboot(null), '/about');
            self::assertSame(200, $res->getStatusCode());
            $html = (string) $res->getBody();
            self::assertStringContainsString('<h1>', $html);
            self::assertStringNotContainsString('<<Post>>', $html);
            self::assertStringNotContainsString('[Post]', $html);
            self::assertCount(1, $this->warnings('Relation index'), 'one warning per request');
            self::assertSame($inode, fileinode($file), 'not deleted or replaced');
        } finally {
            $lock->exec('ROLLBACK');
        }
        self::assertStringContainsString('<<Post>>[Post]', (string) $this->get($this->reboot(null), '/about')->getBody());
    }

    public function testUnopenableFileIsLeftAlone(): void
    {
        $this->site();
        mkdir($this->file(RelationIndex::FILE), 0775, true);
        $res = $this->get($this->reboot(null), '/about');
        self::assertSame(200, $res->getStatusCode());
        self::assertStringNotContainsString('<<Post>>', (string) $res->getBody());
        self::assertDirectoryExists($this->file(RelationIndex::FILE));
        self::assertNotEmpty($this->warnings('Relation index unavailable'));
    }

    public function testDamagedFilesAreReplaced(): void
    {
        $this->site();
        foreach ([RelationIndex::FILE, SearchIndex::FILE] as $name) {
            @mkdir(dirname($this->file($name)), 0775, true);
            file_put_contents($this->file($name), str_repeat('not a database', 300));
        }
        $html = (string) $this->get($this->reboot(null), '/about')->getBody();
        self::assertStringContainsString('<<Post>>[Post]', $html, 'rebuilt in the same request');
        if (SearchIndex::ftsAvailable()) {
            self::assertStringContainsString('S1', $html);
        }
        self::assertNotEmpty($this->warnings('Relation index damaged, replacing'));
        self::assertStringStartsWith('SQLite format 3', (string) file_get_contents($this->file(RelationIndex::FILE), false, null, 0, 15));
    }

    /**
     * 0.60.1 (tanecnizona.cz): a search index whose header and `docs` table
     * are sound but whose FTS pages are damaged opens fine and fails only on
     * a query. It must really be replaced — before, the open() probe passed,
     * "replaced" was logged and the file stayed, request after request.
     */
    public function testSearchIndexDamagedPastTheHeaderIsReplaced(): void
    {
        if (!SearchIndex::ftsAvailable()) {
            self::markTestSkipped('no FTS5');
        }
        $app = $this->site(['sqlite' => ['journal' => 'delete']]);
        self::assertStringContainsString('S1', (string) $this->get($app, '/about')->getBody());
        $file = $this->file(SearchIndex::FILE);

        $db    = new PDO('sqlite:' . $file);
        $size  = (int) $db->query('PRAGMA page_size')->fetchColumn();
        $roots = $db->query("SELECT rootpage FROM sqlite_master WHERE name IN ('fts_data', 'fts_idx')")->fetchAll(PDO::FETCH_COLUMN);
        unset($db);
        self::assertCount(2, $roots);
        $h = fopen($file, 'r+');
        foreach ($roots as $root) {
            fseek($h, ((int) $root - 1) * $size);
            fwrite($h, str_repeat("\xff", $size));
        }
        fclose($h);
        $inode = fileinode($file);
        $check = new PDO('sqlite:' . $file);
        self::assertGreaterThan(0, (int) $check->query('SELECT COUNT(*) FROM docs')->fetchColumn(), 'still opens');
        unset($check);

        $res = $this->get($this->reboot(null), '/about');
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('S0', (string) $res->getBody());
        self::assertNotEmpty($this->warnings('Search index damaged, replaced'));
        self::assertNotSame($inode, fileinode($file), 'really replaced');

        self::assertStringContainsString('S1', (string) $this->get($this->reboot(null), '/about')->getBody(), 'rebuilt');
        self::assertSame([], $this->warnings('Search index'));
    }

    /**
     * 0.60.1: a deploy that uploads unchanged manifests / block schemas (new
     * mtimes, same bytes) keeps both indexes; a real change rebuilds them.
     */
    public function testUnchangedSchemasKeepTheIndexes(): void
    {
        $this->get($this->site(), '/about');
        $names = [RelationIndex::FILE];
        if (SearchIndex::ftsAvailable()) {
            $names[] = SearchIndex::FILE;
        }
        $fingerprints = function () use ($names): array {
            $out = [];
            foreach ($names as $name) {
                $db = new PDO('sqlite:' . $this->file($name));
                $out[$name] = $db->query("SELECT v FROM meta WHERE k = 'fingerprint'")->fetchColumn();
            }
            return $out;
        };
        $before = $fingerprints();
        self::assertNotContains(false, $before);

        $manifest = $this->site->dir . '/site/templates/page.blocks.yaml';
        touch($manifest, time() + 120);
        clearstatcache();
        $this->get($this->reboot(null), '/about');
        self::assertSame($before, $fingerprints(), 'same bytes, new mtime: kept');

        file_put_contents($manifest, file_get_contents($manifest) . "# changed\n");
        $this->get($this->reboot(null), '/about');
        foreach ($fingerprints() as $name => $fp) {
            self::assertNotSame($before[$name], $fp, $name . ': rebuilt after a real change');
        }
    }

    public function testJournalModeFromConfig(): void
    {
        $this->get($this->site(), '/about');
        $wal = new PDO('sqlite:' . $this->file(RelationIndex::FILE));
        self::assertSame('wal', $wal->query('PRAGMA journal_mode')->fetchColumn(), 'default stays WAL');
        unset($wal);

        $this->get($this->site(['sqlite' => ['journal' => 'delete']]), '/about');
        foreach ([RelationIndex::FILE, SearchIndex::FILE] as $name) {
            if (!is_file($this->file($name))) {
                continue;   // no FTS5: no search file
            }
            $pdo = new PDO('sqlite:' . $this->file($name));
            self::assertSame('delete', $pdo->query('PRAGMA journal_mode')->fetchColumn(), $name);
            self::assertFileDoesNotExist($this->file($name) . '-wal');
        }
    }
}
