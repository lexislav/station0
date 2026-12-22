<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentIndex;
use Station0\Service\ContentRepository;
use Station0\Service\DocumentIndex;
use Station0\Service\RelationIndex;
use Station0\Service\SearchIndex;

/**
 * What SearchIndex and RelationIndex share (DocumentIndex). The stored form
 * is frozen here on purpose: a site keeps the files over an update, so a
 * change of the tables or of the fingerprint recipe without a new FORMAT
 * would rebuild (or break) every index.
 */
final class DocumentIndexTest extends TestCase
{
    private const DDL = [
        SearchIndex::class => [
            'CREATE TABLE meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)',
            'CREATE TABLE docs (id INTEGER PRIMARY KEY, key TEXT NOT NULL UNIQUE, kind TEXT NOT NULL,'
                . ' lang TEXT NOT NULL, path TEXT NOT NULL, collection TEXT NOT NULL, slug TEXT NOT NULL,'
                . ' title TEXT NOT NULL, sig TEXT NOT NULL, at INTEGER NOT NULL)',
            "CREATE VIRTUAL TABLE fts USING fts5(title, path, fields, body, tokenize = 'unicode61 remove_diacritics 2')",
        ],
        RelationIndex::class => [
            'CREATE TABLE meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)',
            'CREATE TABLE docs (id INTEGER PRIMARY KEY, key TEXT NOT NULL UNIQUE, kind TEXT NOT NULL,'
                . ' lang TEXT NOT NULL, path TEXT NOT NULL, collection TEXT NOT NULL, slug TEXT NOT NULL,'
                . ' sig TEXT NOT NULL, at INTEGER NOT NULL)',
            'CREATE TABLE refs (doc INTEGER NOT NULL, kind TEXT NOT NULL, target TEXT NOT NULL,'
                . ' field TEXT NOT NULL, PRIMARY KEY (doc, kind, target, field)) WITHOUT ROWID',
            'CREATE INDEX refs_target ON refs (kind, target)',
        ],
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/s0-docindex-' . bin2hex(random_bytes(6));
        foreach (['pages/about', 'collections/people/eva', 'templates/blocks/quote', 'cache'] as $dir) {
            mkdir($this->root . '/' . $dir, 0775, true);
        }
        file_put_contents($this->root . '/pages/page.txt', "Title: Home\nStatus: published\n---\nHello\n");
        file_put_contents($this->root . '/pages/about/page.txt', "Title: About\nStatus: published\nBoss: eva\n---\n- type: quote\n  text: Words\n");
        file_put_contents($this->root . '/collections/people/eva/item.txt', "Title: Eva\nStatus: published\n---\n");
        file_put_contents($this->root . '/templates/page.blocks.yaml', "fields:\n  boss: { type: select, options_from: 'collection:people' }\n");
        file_put_contents($this->root . '/templates/blocks/quote/schema.yaml', "fields:\n  text: { type: text }\n");
        foreach (['pages/page.txt', 'pages/about/page.txt', 'collections/people/eva/item.txt'] as $file) {
            touch($this->root . '/' . $file, time() - 100);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return array<string, array{class-string<DocumentIndex>}> */
    public static function indexes(): array
    {
        return ['search' => [SearchIndex::class], 'relations' => [RelationIndex::class]];
    }

    /** @param class-string<DocumentIndex> $class */
    #[DataProvider('indexes')]
    public function testStoreOfAnEarlierVersionIsKept(string $class): void
    {
        $this->needs($class);
        $file = $this->root . '/cache/' . $class::FILE;
        $db   = new PDO('sqlite:' . $file);
        foreach (self::DDL[$class] as $sql) {
            $db->exec($sql);
        }
        $templates = $this->root . '/templates';
        $db->prepare("INSERT INTO meta (k, v) VALUES ('fingerprint', ?)")->execute([sha1((string) json_encode([
            $class::FORMAT,
            $this->root . '/pages',
            $this->root . '/collections',
            [],
            ['/blocks/quote/schema.yaml', hash_file('xxh128', $templates . '/blocks/quote/schema.yaml')],
            ['/page.blocks.yaml', hash_file('xxh128', $templates . '/page.blocks.yaml')],
        ]))]);
        $row = array_fill_keys(['key', 'kind', 'lang', 'path', 'collection', 'slug', 'sig', 'at'], null);
        if ($class === SearchIndex::class) {
            $row['title'] = 'Kept';
        }
        $insert = $db->prepare('INSERT INTO docs (' . implode(', ', array_keys($row)) . ') VALUES (:' . implode(', :', array_keys($row)) . ')');
        foreach ($this->contentIndex()->documents() as $key => $doc) {
            $insert->execute(['key' => $key, 'at' => time()] + array_intersect_key($doc, $row) + $row);
        }
        unset($insert, $db);

        $index = $this->index($class);
        self::assertSame(['indexed' => 0, 'removed' => 0, 'documents' => 3], $index->sync());

        // One edited document is read again, the others stay as they were.
        file_put_contents($this->root . '/pages/about/page.txt', "Title: About us\nStatus: published\nBoss: eva\n---\nEdited\n");
        touch($this->root . '/pages/about/page.txt', time() - 50);
        self::assertSame(['indexed' => 1, 'removed' => 0, 'documents' => 3], $this->index($class)->sync());
        if ($index instanceof SearchIndex) {
            $titles = (new PDO('sqlite:' . $file))->query('SELECT title FROM docs ORDER BY title')->fetchAll(PDO::FETCH_COLUMN);
            self::assertSame(['About us', 'Kept', 'Kept'], $titles);
        } else {
            self::assertSame(1, $this->index($class)->count());
        }
    }

    /** @param class-string<DocumentIndex> $class */
    #[DataProvider('indexes')]
    public function testNewStoreHasTheSameTables(string $class): void
    {
        $this->needs($class);
        self::assertSame(3, $this->index($class)->sync()['indexed']);
        $old = new PDO('sqlite::memory:');
        foreach (self::DDL[$class] as $sql) {
            $old->exec($sql);
        }
        $tables = fn (PDO $db): array => $db->query('SELECT name, sql FROM sqlite_master ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
        $new    = array_map(fn (?string $sql): ?string => $sql === null ? null : str_replace('fts5(title, path, fields, body,  ', 'fts5(title, path, fields, body, ', $sql),
            $tables(new PDO('sqlite:' . $this->root . '/cache/' . $class::FILE)));
        self::assertSame($tables($old), $new);
    }

    /**
     * A schema that can't be read (broken YAML) is unknown to both indexes:
     * the page is still indexed, the reason is logged once per schema.
     *
     * @param class-string<DocumentIndex> $class
     */
    #[DataProvider('indexes')]
    public function testFailingSchemaLookupIsLoggedOnce(string $class): void
    {
        $this->needs($class);
        $log   = new TestHandler();
        $index = $this->index($class, function (string $kind, string $name): array {
            throw new \RuntimeException('bad schema');
        }, $log);
        self::assertSame(3, $index->sync()['indexed']);

        $subject = $class === SearchIndex::class ? 'Search' : 'Relations';
        $expected = [
            "{$subject}: schema of block 'quote' not readable: bad schema",
            "{$subject}: schema of columns 'page' not readable: bad schema",
            "{$subject}: schema of template 'page' not readable: bad schema",
        ];
        $messages = array_map(fn ($r): string => $r->message, $log->getRecords());
        sort($messages);
        self::assertSame($expected, $messages, 'two pages use the template');
        if ($index instanceof SearchIndex) {
            self::assertSame([], $index->search('words'), 'a value whose schema is unknown is not indexed');
            self::assertSame(['/about'], array_column($index->search('about'), 'path'));
        }
    }

    /** @param class-string<DocumentIndex> $class */
    private function needs(string $class): void
    {
        if ($class === SearchIndex::class && !SearchIndex::ftsAvailable()) {
            self::markTestSkipped('SQLite without FTS5');
        }
    }

    private function contentIndex(): ContentIndex
    {
        return new ContentIndex($this->root . '/pages', $this->root . '/collections', null, null, null, $this->root . '/cache');
    }

    /** @param class-string<DocumentIndex> $class */
    private function index(string $class, ?\Closure $schema = null, ?TestHandler $log = null): DocumentIndex
    {
        $index = $this->contentIndex();
        return new $class(
            $index,
            new ContentRepository($this->root . '/pages', null, null, null, null, null, $index),
            new CollectionRepository($this->root . '/collections', null, null, $index),
            $this->root . '/cache/' . $class::FILE,
            $schema ?? fn (string $kind, string $name): array => $kind === 'template'
                ? [['name' => 'boss', 'type' => 'select', 'options_from' => 'collection:people']]
                : [],
            $this->root . '/templates',
            null,
            $log === null ? null : new Logger('test', [$log]),
        );
    }
}
