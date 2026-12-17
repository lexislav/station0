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
