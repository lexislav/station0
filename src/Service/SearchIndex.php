<?php

declare(strict_types=1);

namespace Station0\Service;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use PDO;
use Station0\Support\BodyBlocks;
use Station0\Support\TableBreaks;

/**
 * Full-text index of pages and collection items (SQLite FTS5) in
 * `writable/cache/search.sqlite` — derived and disposable like the content
 * index it mirrors.
 *
 * One document per content file: the default file and each translation file
 * (merged over the default, as the repositories read it). Columns: title,
 * path (URL path / collection + slug), fields (text values of page fields,
 * item fields, plugin fields) and body (Markdown as plain text; block lists:
 * the text of their fields). A field with `search: false` in its schema
 * (template manifest, block schema, `_collection.yaml`, plugin) is left out,
 * and so is a plugin field only roles above editor see.
 * Tokenizer `unicode61 remove_diacritics 2`: "cesky" finds "česky"; no
 * stemming — every query word is a prefix (`"stran"*` finds "stránky").
 *
 * Storage, sync with the content and behaviour on failures: DocumentIndex.
 *
 * The index holds no visibility or access decisions — ContentSearch applies
 * them per result, so scheduled pages appear on time.
 */
final class SearchIndex extends DocumentIndex
{
    public const FORMAT = 6;  // 6: blocks of a type the site no longer has are left out
    public const FILE   = 'search.sqlite';

    protected const NAME        = 'Search index';
    protected const SUBJECT     = 'Search';
    protected const VERB        = 'index';
    protected const TABLE       = 'fts';
    protected const TABLE_DOC   = 'rowid';
    protected const DOC_COLUMNS = ['title'];

    /** Highest bm25 weight first: title, path, fields, body. */
    private const WEIGHTS = '10.0, 4.0, 2.0, 1.0';

    /** Body text kept per document (bytes). */
    private const MAX_BODY = 200_000;

    /** Query words used (the rest are ignored). */
    private const MAX_TERMS = 8;

    /** Unknown front-matter keys that never hold searchable text. */
    private const SKIP_KEYS = ['seo_jsonld', 'seo_canonical', 'seo_image', 'seo_subtree', 'seo_noindex', 'seo_sitemap'];

    private static ?bool $ftsAvailable = null;

    private ?GithubFlavoredMarkdownConverter $markdown = null;

    /** FTS5 with the unicode61 tokenizer is compiled into PHP's SQLite. */
    public static function ftsAvailable(): bool
    {
        if (self::$ftsAvailable === null) {
            try {
                $db = new PDO('sqlite::memory:');
                $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $db->exec("CREATE VIRTUAL TABLE t USING fts5(a, tokenize = 'unicode61 remove_diacritics 2')");
                self::$ftsAvailable = true;
            } catch (\Throwable) {
                self::$ftsAvailable = false;
            }
        }
        return self::$ftsAvailable;
    }

    protected function unsupported(): ?string
    {
        return self::ftsAvailable() ? null : 'Search unavailable: the PHP SQLite build has no FTS5';
    }

    /**
     * FTS5 query for what a visitor typed: each word (letters / digits) a
     * quoted prefix term, all required. Null when nothing is left. User input
     * never reaches FTS5 syntax (operators, columns, NEAR…).
     */
    public static function matchExpression(string $query): ?string
    {
        if (!preg_match_all('/[\p{L}\p{N}]+/u', $query, $m)) {
            return null;
        }
        $terms = array_slice(array_values(array_unique(array_map('mb_strtolower', $m[0]))), 0, self::MAX_TERMS);
        return implode(' ', array_map(fn (string $t): string => '"' . $t . '"*', $terms));
    }

    /** FTS highlight / snippet output as HTML: escaped, only `<mark>` added. */
    public static function markedHtml(string $text): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // An unbalanced marker (snippet cut) must not leave a <mark> open.
        $html = strtr($html, ["\x01" => '<mark>', "\x02" => '</mark>']);
        $open = substr_count($html, '<mark>') - substr_count($html, '</mark>');
        return $open > 0 ? $html . str_repeat('</mark>', $open) : $html;
    }

    /**
     * Ranked matches (best first), before visibility / access rules. Without
     * the marked text: marks() makes it for the matches that are shown.
     *
     * @param list<string>|null $langs document languages ('' = the content file); null = all
     * @param list<string>|null $kinds 'page' / 'item'; null = both
     * @return list<array{key: string, kind: string, lang: string, path: string, collection: string, slug: string,
     *                    title: string, score: float}>
     */
    public function search(string $query, ?array $langs = null, ?array $kinds = null, int $limit = 200): array
    {
        $match = self::matchExpression($query);
        if ($match === null || $limit < 1) {
            return [];
        }
        $db = $this->db();
        if ($db === null) {
            return [];
        }
        $this->sync();
        $where  = ['fts MATCH ?'];
        $params = [$match];
        foreach (['d.lang' => $langs, 'd.kind' => $kinds] as $col => $values) {
            if ($values === null) {
                continue;
            }
            if ($values === []) {
                return [];
            }
            $where[] = $col . ' IN (' . implode(',', array_fill(0, count($values), '?')) . ')';
            array_push($params, ...array_values($values));
        }
        $params[] = $limit;
        $sql = 'SELECT d.key, d.kind, d.lang, d.path, d.collection, d.slug, d.title,'
            . ' bm25(fts, ' . self::WEIGHTS . ') AS score'
            . ' FROM fts JOIN docs d ON d.id = fts.rowid WHERE ' . implode(' AND ', $where)
            . ' ORDER BY score LIMIT ?';
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            $this->damaged($e);
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'key'         => (string) $r['key'],
                'kind'        => (string) $r['kind'],
                'lang'        => (string) $r['lang'],
                'path'        => (string) $r['path'],
                'collection'  => (string) $r['collection'],
                'slug'        => (string) $r['slug'],
                'title'       => (string) $r['title'],
                'score'       => (float) $r['score'],
            ];
        }
        return $out;
    }

    /**
     * Title and snippet with the words of the query marked, for matches of
     * search(). Their cost grows with the text of each match, so ask only for
     * the ones that are shown.
     *
     * Found by `key`, not by row id: another request may write the index in
     * between, and an id can then belong to a different document. A match
     * that is gone by now, or a query that fails, gives the plain title and
     * an empty snippet.
     *
     * @param list<array{key: string, title: string, ...}> $hits
     * @return array<string, array{titleHtml: string, snippetHtml: string}> by `key`, one for every hit
     */
    public function marks(string $query, array $hits): array
    {
        $out = [];
        foreach ($hits as $hit) {
            $out[$hit['key']] = ['titleHtml' => self::markedHtml($hit['title']), 'snippetHtml' => ''];
        }
        $match = self::matchExpression($query);
        if ($match === null || $out === []) {
            return $out;
        }
        $db = $this->db();
        if ($db === null) {
            return $out;
        }
        // CROSS JOIN = one pass over the matches; looked up one by one, each
        // row would run the whole MATCH again.
        $sql = 'SELECT d.key,'
            . " highlight(fts, 0, char(1), char(2)) AS title_hl,"
            . " snippet(fts, 3, char(1), char(2), '…', 16) AS body_snip,"
            . " snippet(fts, 2, char(1), char(2), '…', 16) AS fields_snip"
            . ' FROM fts CROSS JOIN docs d ON d.id = fts.rowid'
            . ' WHERE fts MATCH ? AND d.key IN (' . implode(',', array_fill(0, count($out), '?')) . ')';
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute([$match, ...array_keys($out)]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            $this->damaged($e);
            return $out;
        }
        foreach ($rows as $r) {
            $snippet = (string) $r['body_snip'];
            if (!str_contains($snippet, "\x01") && str_contains((string) $r['fields_snip'], "\x01")) {
                $snippet = (string) $r['fields_snip'];
            }
            $out[(string) $r['key']] = [
                'titleHtml'   => self::markedHtml((string) $r['title_hl']),
                'snippetHtml' => self::markedHtml($snippet),
            ];
        }
        return $out;
    }

    // ─────────────────── Storage ───────────────────

    protected function createTable(PDO $db): void
    {
        $db->exec("CREATE VIRTUAL TABLE IF NOT EXISTS fts USING fts5(title, path, fields, body,"
            . " tokenize = 'unicode61 remove_diacritics 2')");
    }

    protected function writer(PDO $db): \Closure
    {
        $insert = $db->prepare('INSERT INTO fts (rowid, title, path, fields, body) VALUES (?, ?, ?, ?, ?)');
        return function (int $id, array $text) use ($insert): void {
            $insert->execute([$id, $text['title'], $text['path'], $text['fields'], $text['body']]);
        };
    }

    /**
     * Block types known by their template alone (whether they exist decides
     * about their text) and the fields plugins declare.
     */
    protected function dependencies(): array
    {
        $types = array_map(fn (string $f): string => basename(dirname($f)),
            $this->templatesDir === null ? [] : (glob($this->templatesDir . '/blocks/*/template.twig') ?: []));
        $types = array_values(array_filter($types, fn (string $t): bool => !is_file($this->templatesDir . '/blocks/' . $t . '/schema.yaml')));
        return $this->pluginFields === [] ? $types : [...$types, 'plugin fields: ' . json_encode($this->pluginFields)];
    }

    // ─────────────────── Text extraction ───────────────────

    /** @return array{title: string, path: string, fields: string, body: string} */
    protected function extractPage(Page $page): array
    {
        $text = [$page->metatitle ?? '', $this->schemaText('template', $page->template, $page->extra)];
        // Own slug only: ancestors would make every sub-page match its section's name.
        $path = [$page->urlPath === '/' ? '' : basename($page->urlPath), $page->translatedSlug ?? ''];
        return $this->row($page->title, $path, $text, $page->body, $this->columnsAllowed($page->template));
    }

    /** @return array{title: string, path: string, fields: string, body: string} */
    protected function extractItem(CollectionItem $item, array $fields): array
    {
        $label = $this->collections->schema($item->collection)['label'] ?? null;
        $path  = [$item->collection, is_string($label) ? $label : '', $item->slug];
        return $this->row($item->title, $path, [$this->fieldText($item->extra, $fields, true)], $item->body, []);
    }

    /**
     * @param list<string> $path
     * @param list<string> $fields
     * @return array{title: string, path: string, fields: string, body: string}
     */
    private function row(string $title, array $path, array $fields, string $body, ?array $columns): array
    {
        $pathText = preg_replace('~[/_\-.]+~', ' ', implode(' ', $path)) ?? '';
        $bodyText = $this->bodyText($body, $columns);
        if (strlen($bodyText) > self::MAX_BODY) {
            $bodyText = mb_strcut($bodyText, 0, self::MAX_BODY, 'UTF-8');
        }
        return [
            'title'  => self::clean($title),
            'path'   => self::clean($pathText),
            'fields' => self::clean(implode(' ', $fields)),
            'body'   => $bodyText,
        ];
    }

    /**
     * Plain text of a body: Markdown, or a YAML list of blocks (shownBlocks()).
     *
     * @param list<string>|null $columns
     */
    private function bodyText(string $body, ?array $columns = null): string
    {
        $body = trim($body);
        if ($body === '') {
            return '';
        }
        $blocks = BodyBlocks::parse($body);
        if ($blocks === null) {
            return $this->markdownText($body);
        }
        $out = [];
        foreach (self::shownBlocks($blocks, $columns) as $block) {
            $type = is_string($block['type'] ?? null) ? $block['type'] : 'text';
            if ($type === 'text') {
                $out[] = $this->markdownText((string) ($block['body'] ?? ''));
                continue;
            }
            if ($this->templatesDir !== null && !BlockRegistry::typeKnown($this->templatesDir . '/blocks', $type)) {
                continue; // a type the site no longer has is not on the page
            }
            unset($block['type']);
            $out[] = $this->schemaText('block', $type, $block);
        }
        return self::clean(implode("\n", $out));
    }

    /**
     * Text of values described by a schema. Nothing while that schema is not
     * readable: which fields have `search: false` is then unknown.
     *
     * @param array<string, mixed> $values
     */
    private function schemaText(string $kind, string $name, array $values): string
    {
        $fields = $this->schemaFields($kind, $name);
        if ($this->schemaBroken($kind, $name)) {
            return '';
        }
        // A page stores the fields of plugins next to its template's own.
        return $this->fieldText($values, $kind === 'template' ? [...($fields ?? []), ...$this->pluginFields] : $fields, true);
    }

    /**
     * Searchable text of stored field values. Declared fields count by type
     * (text / textarea / markdown / list; `search: false` skips one); undeclared keys
     * (free-form front matter, fields of a plugin that is off) by what the value looks like.
     *
     * @param array<string, mixed> $values
     * @param list<array<string, mixed>>|null $fields null = no schema known
     */
    private function fieldText(array $values, ?array $fields, bool $markdown): string
    {
        $byName = [];
        foreach ($fields ?? [] as $f) {
            if (isset($f['name'])) {
                $byName[strtolower((string) $f['name'])] = $f;
            }
        }
        $out = [];
        foreach ($values as $key => $value) {
            $key   = strtolower((string) $key);
            $field = $byName[$key] ?? null;
            if ($field === null) {
                if (!in_array($key, self::SKIP_KEYS, true)) {
                    $out[] = $this->looseText($value);
                }
                continue;
            }
            if (($field['search'] ?? true) === false) {
                continue;
            }
            switch ($field['type'] ?? 'text') {
                case 'text':
                    $out[] = is_scalar($value) ? (string) $value : '';
                    break;
                case 'textarea':
                    $out[] = is_scalar($value) ? ($markdown ? $this->markdownText((string) $value) : (string) $value) : '';
                    break;
                case 'markdown':
                    $out[] = is_scalar($value) ? $this->markdownText((string) $value) : '';
                    break;
                case 'list':
                    foreach (is_array($value) ? $value : [] as $row) {
                        $out[] = is_array($row)
                            ? $this->fieldText($row, (array) ($field['item_fields'] ?? []), $markdown)
                            : $this->looseText($row);
                    }
                    break;
                default:
                    // select (stored slug / path), image, file, number, boolean, color: no text.
                    break;
            }
        }
        return implode(' ', array_filter($out, fn (string $s): bool => $s !== ''));
    }

    /** Text in a value of unknown type: strings that read as words, not as files, URLs, numbers or flags. */
    private function looseText(mixed $value): string
    {
        if (is_array($value)) {
            return implode(' ', array_filter(array_map(fn ($v): string => $this->looseText($v), $value), fn (string $s): bool => $s !== ''));
        }
        if (!is_string($value)) {
            return '';
        }
        $v = trim($value);
        if ($v === '' || preg_match('/^(true|false|null|yes|no|-?\d+([.,]\d+)?|#[0-9a-f]{3,8}|\d{4}-\d\d-\d\d.*)$/i', $v)
            || ($v[0] === '{' || $v[0] === '[')
            || (!preg_match('/\s/', $v) && (str_contains($v, '/') || preg_match('/\.[a-z0-9]{2,5}$/i', $v)))) {
            return '';
        }
        return $v;
    }

    private function markdownText(string $markdown): string
    {
        if (trim($markdown) === '') {
            return '';
        }
        if ($this->markdown === null) {
            $this->markdown = new GithubFlavoredMarkdownConverter(['html_input' => 'strip', 'allow_unsafe_links' => false]);
            TableBreaks::register($this->markdown->getEnvironment());   // else `a<br>b` in a cell reads "ab"
        }
        try {
            $html = (string) $this->markdown->convert($markdown);
        } catch (\Throwable) {
            return self::clean($markdown);
        }
        $html = preg_replace('~<(script|style)\b.*?</\1>~is', ' ', $html) ?? $html;
        // Image alt text is content too.
        $html = preg_replace('~<img\b[^>]*\balt="([^"]*)"[^>]*>~i', ' $1 ', $html) ?? $html;
        // Block boundaries become spaces; inline tags (<strong>x</strong>,) do not.
        $html = preg_replace('~<(/?(?:p|div|li|h[1-6]|br|hr|tr|td|th|blockquote|pre|ul|ol|table|dt|dd|figure|figcaption)\b)~i', ' <$1', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return self::clean($text);
    }

    /** Collapsed whitespace, no control bytes (the highlight markers are \x01 / \x02). */
    private static function clean(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', $text) ?? '';
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
