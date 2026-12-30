<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\BodyBlocks;
use Station0\Support\ContentDiff;
use Station0\Support\FieldSchema;
use Station0\Support\Layout;
use Station0\Support\Text;
use Symfony\Component\Yaml\Yaml;

/**
 * What differs between two versions of a page / collection item, in the
 * words of the edit form: field labels, option labels, yes / no, file names,
 * list rows and blocks. Used by the review of a pending revision, the
 * history, a loaded version and the edit conflict (`@admin/_diff.twig`).
 *
 * A row is
 *
 *   key   `f:price`, `b:2`, `b:3.1.0` (layout, column, block), `…-` = removed
 *   label what the editor knows it as
 *   kind  changed | added | removed | moved
 *   html  the comparison, escaped, with `<del>` / `<ins>`; null when `rows` has it
 *   rows  the changed parts (fields of a block, rows of a list), same shape
 *   list  true when `rows` are the rows of a list field
 *   tag   true on a block / list row that was added, removed or moved as a whole
 *   was   where a moved one was before
 *
 * Nothing may be hidden: what the schema does not declare, or a value that
 * does not fit its field, is shown under its key as it is stored, and two
 * different values that would read the same are shown as stored too.
 * The only differences left out are those that mean nothing: the order
 * of keys, an empty value against a missing one, Markdown that renders the same.
 */
final class EntryDiff
{
    /** Above this many pairs, blocks / rows are paired by position. */
    private const MAX_PAIRS = 40_000;

    /** @var array<string, array<string, string>> option labels by field definition */
    private array $labels = [];

    /** @param array<string, mixed> $t admin strings */
    public function __construct(
        private readonly BlockRegistry $blocks,
        private readonly FieldOptions $options,
        private readonly array $t,
    ) {}

    // ─── Fields ───

    /** Title and the like: a row (or none) labelled by an admin string. @return list<array<string, mixed>> */
    public function heading(string $key, string $string, ?string $before, ?string $after): array
    {
        $row = $this->field(['name' => $key, 'type' => 'text', 'label' => $this->t($string, $key)], $before, $after, $key);
        return $row === null ? [] : [$row];
    }

    /**
     * The front-matter fields of a page / item (keys are lower-cased there).
     *
     * @param list<array<string, mixed>> $defs
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<array<string, mixed>>
     */
    public function entryFields(array $defs, array $before, array $after): array
    {
        $defs = array_map(static fn (array $d): array => ['label' => $d['label'] ?? $d['name'] ?? ''] + ['name' => strtolower((string) ($d['name'] ?? ''))] + $d, $defs);
        return $this->fields($defs, array_change_key_case($before), array_change_key_case($after));
    }

    /**
     * Declared fields in form order, then every other key either side has.
     *
     * @param list<array<string, mixed>> $defs normalized schema fields
     * @param array<int|string, mixed> $before
     * @param array<int|string, mixed> $after
     * @param string $side '' = both versions have the block / row, else `added` | `removed`
     * @return list<array<string, mixed>>
     */
    public function fields(array $defs, array $before, array $after, string $prefix = 'f:', string $side = ''): array
    {
        $byName = [];
        foreach ($defs as $def) {
            $name = (string) ($def['name'] ?? '');
            // A display-only field stores nothing; a value under its name is an unknown key.
            if ($name !== '' && !FieldSchema::isDisplay($def)) {
                $byName[$name] ??= $def;
            }
        }
        $rows = [];
        foreach (array_keys($byName + $after + $before) as $name) {
            $row = $this->field($byName[$name] ?? ['name' => (string) $name, 'type' => ''], $before[$name] ?? null, $after[$name] ?? null, $prefix . $name, $side);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * One value, null = no difference.
     *
     * @param array<string, mixed> $def
     * @return array<string, mixed>|null
     */
    public function field(array $def, mixed $before, mixed $after, string $key, string $side = ''): ?array
    {
        if (self::canon($before) === self::canon($after)) {
            return null;
        }
        $type  = (string) ($def['type'] ?? 'text');
        $label = is_scalar($def['label'] ?? null) && (string) $def['label'] !== '' ? (string) $def['label'] : (string) ($def['name'] ?? '');
        if ($type === 'list' && self::isRows($before) && self::isRows($after) && !(self::isPlainList($before) && self::isPlainList($after))) {
            $rows = $this->listRows($def, is_array($before) ? $before : [], is_array($after) ? $after : [], $key);
            return $rows === [] ? null : ['list' => true] + self::row($key, $label, 'changed', rows: $rows);
        }
        $a    = ContentDiff::text($before === false ? null : $before);
        $b    = ContentDiff::text($after === false ? null : $after);
        $kind = $a === '' ? 'added' : ($b === '' ? 'removed' : 'changed');
        if ($type === 'markdown' && !is_array($before) && !is_array($after) && $a !== '' && $b !== '' && ContentDiff::sameMarkdown($a, $b)) {
            return null;
        }
        if ($type === 'boolean' && self::bool($before) !== null && self::bool($before) === self::bool($after)) {
            return null;
        }
        $html = (string) $this->html($type, $def, $before, $after, $side);
        if (!str_contains($html, '<del>') && !str_contains($html, '<ins>')) {
            $html = self::stored($before, $after);
        }
        return self::row($key, $label, $kind, $html);
    }

    /** The comparison for the field's type; null when both would read the same. */
    private function html(string $type, array $def, mixed $before, mixed $after, string $side): ?string
    {
        // A switch (also an undeclared one): "yes → no"; a missing one is off.
        if (($type === 'boolean' || is_bool($before) || is_bool($after))
            && ($a = self::bool($before)) !== null && ($b = self::bool($after)) !== null) {
            $word = fn (bool $on): string => $on ? $this->t('list_yes', 'yes') : $this->t('list_no', 'no');
            return $a === $b ? null : self::swap($side === 'added' ? '' : $word($a), $side === 'removed' ? '' : $word($b));
        }
        if ($type === 'select' && ($x = self::choices($def, $before)) !== null && ($y = self::choices($def, $after)) !== null) {
            $names = $this->names($def, [...$x, ...$y]);
            $x     = array_map(static fn (string $v): string => $names['k' . $v], $x);
            $y     = array_map(static fn (string $v): string => $names['k' . $v], $y);
            return $x === $y ? null : (count($x) < 2 && count($y) < 2 && !FieldSchema::isMultiple($def)
                ? self::swap($x[0] ?? '', $y[0] ?? '')
                : ContentDiff::items($x, $y));
        }
        if (self::isPlainList($before) && self::isPlainList($after)) {
            $strings = static fn (mixed $v): array => array_map(ContentDiff::text(...), (array) ($v ?? []));
            return ContentDiff::items($strings($before), $strings($after));
        }
        $a = self::outline($before);
        $b = self::outline($after);
        if (in_array($type, ['image', 'file'], true)) {
            [$a, $b] = [self::fileName($a), self::fileName($b)];
        }
        if ($a === $b) {
            return null;
        }
        return in_array($type, ['image', 'file', 'number', 'color'], true) ? self::swap($a, $b) : ContentDiff::words($a, $b);
    }

    /**
     * Rows of a `list` field: which one changed, was added, removed or moved.
     *
     * @param list<mixed> $before
     * @param list<mixed> $after
     * @return list<array<string, mixed>>
     */
    private function listRows(array $def, array $before, array $after, string $key): array
    {
        $defs  = is_array($def['item_fields'] ?? null) ? $def['item_fields'] : [];
        $title = fn (int $i): string => sprintf($this->t('required_item', 'item %d'), $i + 1);
        $rows  = [];
        foreach (self::align($before, $after, static fn (mixed $row): string => is_array($row) ? 'row' : 'value') as [$i, $j, $moved]) {
            $a  = $i === null ? null : $before[$i];
            $b  = $j === null ? null : $after[$j];
            $id = $key . '.' . ($j ?? $i . '-');
            if ($moved) {
                $rows[] = self::moved($id, $title($j), $title($i), $this->excerpt($defs, $b));
                continue;
            }
            $side = $i === null ? 'added' : ($j === null ? 'removed' : '');
            if (is_array($a ?? $b)) {
                $parts = $this->fields($defs, (array) $a, (array) $b, $id . '.', $side);
                $html  = null;
            } else {
                $parts = null;
                $html  = ContentDiff::words(ContentDiff::text($a), ContentDiff::text($b));
            }
            if ($side !== '') {
                $rows[] = self::row($id, $title($j ?? $i), $side, $html, $parts, true);
            } elseif ($parts === null ? self::canon($a) !== self::canon($b) : $parts !== []) {
                $name   = $parts === null ? '' : $this->rowName($defs, $a, $b);
                $rows[] = self::row($id, $title($j) . ($name !== '' ? ' · ' . $name : ''), 'changed', $html, $parts);
            }
        }
        return $rows;
    }

    /** What tells a changed row apart: its first unchanged file name or text. */
    private function rowName(array $defs, array $before, array $after): string
    {
        foreach ($defs as $def) {
            $name = (string) ($def['name'] ?? '');
            if (in_array($def['type'] ?? 'text', ['text', 'textarea', 'image', 'file'], true)
                && self::canon($before[$name] ?? null) === self::canon($after[$name] ?? null)
                && ($text = $this->excerpt([$def], [$name => $after[$name] ?? null], 40)) !== '') {
                return $text;
            }
        }
        return '';
    }

    // ─── Blocks ───

    /**
     * The body block by block. Blocks are paired by type and content, so
     * an added or moved block does not make the ones after it look changed.
     *
     * @return list<array<string, mixed>>
     */
    public function body(string $before, string $after): array
    {
        $rows = $this->blockRows(self::blocksOf($before), self::blocksOf($after), '', '', 'b:', 'b:');

        // A block that left one list and is unchanged in another (into a column, out of a layout).
        foreach ($rows as $i => $new) {
            foreach ($new['kind'] === 'added' && isset($new['canon']) ? $rows : [] as $k => $old) {
                if ($old['kind'] === 'removed' && ($old['canon'] ?? null) === $new['canon'] && isset($rows[$k])) {
                    $rows[$i] = self::moved($new['key'], $new['label'], $old['label'], $new['excerpt']);
                    unset($rows[$k]);
                    break;
                }
            }
        }
        return array_map(static fn (array $r): array => array_diff_key($r, ['canon' => 1, 'excerpt' => 1]), array_values($rows));
    }

    /**
     * An item's body: Markdown as one text, a block list like a page's.
     *
     * @return list<array<string, mixed>>
     */
    public function itemBody(string $before, string $after): array
    {
        if (BodyBlocks::parse($before) !== null || BodyBlocks::parse($after) !== null) {
            return $this->body($before, $after);
        }
        $row = $this->field(['name' => 'body', 'type' => 'markdown', 'label' => $this->t('revision_body', 'Text')], $before, $after, 'body');
        return $row === null ? [] : [$row];
    }

    /**
     * @param list<mixed> $before
     * @param list<mixed> $after
     * @return list<array<string, mixed>> added / removed ones carry `canon` + `excerpt` for body()
     */
    private function blockRows(array $before, array $after, string $placeA, string $placeB, string $keyA, string $keyB): array
    {
        $top  = $placeA === '' && $placeB === '';
        $rows = [];
        foreach (self::align($before, $after, self::typeKey(...)) as [$i, $j, $moved]) {
            $a      = $i === null ? null : $before[$i];
            $b      = $j === null ? null : $after[$j];
            $titleA = $i === null ? '' : $placeA . $this->blockTitle($a, $i, $top || count($before) > 1);
            $titleB = $j === null ? '' : $placeB . $this->blockTitle($b, $j, $top || count($after) > 1);
            $title  = $j === null ? $titleA : $titleB;
            $id     = $j === null ? $keyA . $i . '-' : $keyB . $j;
            if ($moved) {
                $rows[] = self::moved($id, $titleB, $titleA, $this->blockExcerpt($b));
                continue;
            }
            $side   = $i === null ? 'added' : ($j === null ? 'removed' : '');
            // One level only: a layout inside a layout is data like any other.
            $layout = $top && BodyBlocks::isContainer($b ?? $a);
            $parts  = $layout ? $this->layoutRows($a, $b, $id . '.', $side) : $this->blockFields($a, $b, $id . '.', $side);
            if ($side !== '' || $parts !== []) {
                // Only the text of a text block changed: no need to say "Text" twice.
                $flat   = BodyBlocks::typeOf($b ?? $a) === 'text' && count($parts) === 1 && $parts[0]['key'] === $id . '.body'
                    || !is_array($b ?? $a);
                $rows[] = self::row($id, $title, $side ?: 'changed', $flat ? $parts[0]['html'] ?? '' : null, $flat ? null : $parts, $side !== '')
                    + ($side !== '' && !$layout ? ['canon' => self::blockCanon($b ?? $a), 'excerpt' => $this->blockExcerpt($b ?? $a)] : []);
            }
            if ($layout) {
                $colsA = $a === null ? [] : BodyBlocks::nested($a);
                $colsB = $b === null ? [] : BodyBlocks::nested($b);
                for ($c = 0, $n = max(count($colsA), count($colsB)); $c < $n; $c++) {
                    $column = ' · ' . sprintf($this->t('block_column_n', 'column %d'), $c + 1) . ' · ';
                    array_push($rows, ...$this->blockRows(
                        $colsA[$c] ?? [], $colsB[$c] ?? [],
                        $titleA . $column, $titleB . $column,
                        $keyA . $i . '.' . $c . '.', $keyB . $j . '.' . $c . '.',
                    ));
                }
            }
        }
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function blockFields(mixed $a, mixed $b, string $prefix, string $side): array
    {
        if (!is_array($a ?? []) || !is_array($b ?? [])) {
            return $this->fields([], ['?' => $a], ['?' => $b], $prefix, $side);
        }
        $type = BodyBlocks::typeOf($b ?? $a);
        // A `type` that is no name is shown; else it is in the title.
        $drop = $type === null ? [] : ['type' => 1];
        return $this->fields($this->defs($type), array_diff_key($a ?? [], $drop), array_diff_key($b ?? [], $drop), $prefix, $side);
    }

    /**
     * A Layout block's own settings in words; its blocks are rows of their own.
     *
     * @return list<array<string, mixed>>
     */
    private function layoutRows(?array $a, ?array $b, string $prefix, string $side): array
    {
        $rows  = [];
        $words = [
            'layout' => ['columns_layout', 'Columns', function (?array $block): ?string {
                $id = ContentDiff::text($block['layout'] ?? null);
                $id = $id === '' ? Layout::normalize(null, count(BodyBlocks::nested((array) $block))) : $id;
                return isset(Layout::LAYOUTS[$id]) ? $this->t('columns_layout_' . str_replace('-', '_', $id), $id) : $id;
            }],
            'stack' => ['columns_stack', 'On mobile first', function (?array $block): ?string {
                $stack = ContentDiff::text($block['stack'] ?? null);
                return in_array($stack, ['', 'reverse'], true)
                    ? sprintf($this->t('columns_column_n', 'Column %d'), $stack === '' ? 1 : 2) : $stack;
            }],
        ];
        foreach ($words as $key => [$string, $default, $read]) {
            $x = $side === 'added' ? '' : $read($a);
            $y = $side === 'removed' ? '' : $read($b);
            // The default order on phones is worth a line only where it changed.
            if ($x !== $y && ($key === 'layout' || $side === '' || ContentDiff::text(($a ?? $b)['stack'] ?? null) !== '')) {
                $rows[] = self::row($prefix . $key, $this->t($string, $default), $x === '' ? 'added' : ($y === '' ? 'removed' : 'changed'), self::swap($x, $y));
            }
        }
        $rest = function (?array $block): array {
            $own  = array_diff_key((array) $block, ['type' => 1, 'layout' => 1, 'stack' => 1, 'columns' => 1]);
            $cols = $block['columns'] ?? null;
            if (!is_array($cols)) {
                return $own + ['columns' => $cols];
            }
            // Whatever BodyBlocks::nested() passes over.
            $odd = [];
            foreach (array_values($cols) as $c => $col) {
                if (is_array($col) && is_array($col['blocks'] ?? null)) {
                    $col['blocks'] = array_filter($col['blocks'], static fn (mixed $b): bool => !is_array($b) || !is_scalar($b['type'] ?? null));
                }
                if (self::canon($col) !== self::canon(null)) {
                    $odd[sprintf($this->t('block_column_n', 'column %d'), $c + 1)] = $col;
                }
            }
            return $own + ['columns' => $odd];
        };
        return [...$rows, ...$this->fields([], $rest($a), $rest($b), $prefix, $side)];
    }

    private function blockTitle(mixed $block, int $i, bool $numbered): string
    {
        $type  = BodyBlocks::typeOf($block);
        $label = $type === null ? null : ($this->blocks->schema($type)['label'] ?? null);
        $name  = match (true) {
            $type === null                                     => $this->t('block_untyped', 'Part without a block type'),
            $type === BodyBlocks::COLUMNS                      => $this->t('block_columns', 'Layout'),
            is_scalar($label) && (string) $label !== ''        => (string) $label,
            $type === 'text'                                   => $this->t('revision_body', 'Text'),
            preg_match('/^[\w-]+$/', $type) !== 1 || !$this->blocks->known($type) => sprintf($this->t('block_gone', 'Unknown block: %s'), $type),
            default                                            => $type,
        };
        return $numbered ? sprintf($this->t('revision_block', 'Block %d · %s'), $i + 1, $name) : $name;
    }

    /** @return list<array<string, mixed>> */
    private function defs(?string $type): array
    {
        $defs = $type === null ? [] : FieldSchema::normalize((array) ($this->blocks->schema($type)['fields'] ?? []));
        if ($type !== 'text') {
            return $defs;
        }
        $body = ['name' => 'body', 'type' => 'markdown', 'label' => $this->t('revision_body', 'Text')];
        return [$body, ...array_values(array_filter($defs, static fn (array $d): bool => ($d['name'] ?? '') !== 'body'))];
    }

    private function blockExcerpt(mixed $block): string
    {
        foreach (BodyBlocks::isContainer($block) ? BodyBlocks::nested($block) : [] as $list) {
            foreach ($list as $nested) {
                if (($text = $this->blockExcerpt($nested)) !== '') {
                    return $text;
                }
            }
        }
        return BodyBlocks::isContainer($block) ? ''
            : $this->excerpt($this->defs(BodyBlocks::typeOf($block)), is_array($block) ? array_diff_key($block, ['type' => 1]) : $block);
    }

    /** A few words to recognize a block / list row by. */
    private function excerpt(array $defs, mixed $data, int $max = 80): string
    {
        foreach (is_array($data) ? $defs : [] as $def) {
            $value = $data[(string) ($def['name'] ?? '')] ?? null;
            $text  = match (true) {
                ($def['type'] ?? '') === 'list' && is_array($value) => $this->excerpt((array) ($def['item_fields'] ?? []), reset($value), $max),
                !is_string($value)                                  => '',
                ($def['type'] ?? '') === 'markdown'                 => Text::fromMarkdown($value, $max),
                in_array($def['type'] ?? '', ['image', 'file'], true) => self::fileName($value),
                in_array($def['type'] ?? 'text', ['text', 'textarea'], true) => self::cut($value, $max),
                default                                             => '',
            };
            if ($text !== '') {
                return $text;
            }
        }
        return $defs === [] || !is_array($data) ? self::cut(self::outline($data), $max) : '';
    }

    // ─── Pairing ───

    /**
     * Pairs two lists in order: identical entries first of all, then entries
     * of the same kind by how much text they share. An entry the other side
     * has unchanged is never paired with a different one; when it only sits
     * elsewhere, it has moved.
     *
     * @param list<mixed> $a
     * @param list<mixed> $b
     * @param \Closure(mixed): string $kindOf
     * @return list<array{0: ?int, 1: ?int, 2: bool}> index in $a, index in $b, moved
     */
    private static function align(array $a, array $b, \Closure $kindOf): array
    {
        $kindA = array_map($kindOf, $a);
        $kindB = array_map($kindOf, $b);
        $key   = static fn (string $kind, mixed $v): string => $kind . ':' . self::canon(is_array($v) ? array_diff_key($v, $kind === 'row' ? [] : ['type' => 1]) : $v);
        $keyA  = array_map($key, $kindA, $a);
        $keyB  = array_map($key, $kindB, $b);
        $n     = count($a);
        $m     = count($b);

        $pairs = [];
        $head  = 0;
        while ($head < $n && $head < $m && $keyA[$head] === $keyB[$head]) {
            $pairs[] = [$head, $head, false];
            $head++;
        }
        $tail = [];
        while ($n > $head && $m > $head && $keyA[$n - 1] === $keyB[$m - 1]) {
            array_unshift($tail, [--$n, --$m, false]);
        }

        if (($n - $head) * ($m - $head) > self::MAX_PAIRS) {
            for ($i = $head; $i < max($n, $m); $i++) {
                if ($i < $n && $i < $m && $kindA[$i] === $kindB[$i]) {
                    $pairs[] = [$i, $i, false];
                    continue;
                }
                if ($i < $n) {
                    $pairs[] = [$i, null, false];
                }
                if ($i < $m) {
                    $pairs[] = [null, $i, false];
                }
            }
            return self::withMoves([...$pairs, ...$tail], $keyA, $keyB);
        }

        $countA = array_count_values(array_slice($keyA, $head, $n - $head));
        $countB = array_count_values(array_slice($keyB, $head, $m - $head));
        $bagsA  = $bagsB = [];
        $score  = function (int $i, int $j) use ($a, $b, $kindA, $kindB, $keyA, $keyB, $countA, $countB, &$bagsA, &$bagsB): float {
            if ($keyA[$i] === $keyB[$j]) {
                return 12.0;
            }
            if ($kindA[$i] !== $kindB[$j]
                || ($countB[$keyA[$i]] ?? 0) >= $countA[$keyA[$i]]
                || ($countA[$keyB[$j]] ?? 0) >= $countB[$keyB[$j]]) {
                return 0.0;
            }
            $x = $bagsA[$i] ??= self::bag($a[$i]);
            $y = $bagsB[$j] ??= self::bag($b[$j]);
            $all = count($x) + count($y);
            return 1.0 + ($all === 0 ? 0.0 : 20.0 * count(array_intersect_key($x, $y)) / $all);
        };
        $pair = $best = [];
        for ($i = $n; $i >= $head; $i--) {
            for ($j = $m; $j >= $head; $j--) {
                if ($i === $n || $j === $m) {
                    $best[$i][$j] = 0.0;
                    continue;
                }
                $pair[$i][$j] = $score($i, $j);
                $best[$i][$j] = max($pair[$i][$j] > 0 ? $pair[$i][$j] + $best[$i + 1][$j + 1] : 0.0, $best[$i + 1][$j], $best[$i][$j + 1]);
            }
        }
        for ($i = $j = $head; $i < $n || $j < $m;) {
            if ($i < $n && $j < $m && $pair[$i][$j] > 0 && $pair[$i][$j] + $best[$i + 1][$j + 1] === $best[$i][$j]) {
                $pairs[] = [$i++, $j++, false];
            } elseif ($j >= $m || ($i < $n && $best[$i + 1][$j] === $best[$i][$j])) {
                $pairs[] = [$i++, null, false];
            } else {
                $pairs[] = [null, $j++, false];
            }
        }
        return self::withMoves([...$pairs, ...$tail], $keyA, $keyB);
    }

    /** Removed here and added there unchanged = moved. */
    private static function withMoves(array $pairs, array $keyA, array $keyB): array
    {
        $gone = [];
        foreach ($pairs as $p => [$i, $j]) {
            if ($j === null) {
                $gone[$keyA[$i]][] = $p;
            }
        }
        foreach ($pairs as $p => [$i, $j]) {
            if ($i === null && ($gone[$keyB[$j]] ?? []) !== []) {
                $from = array_shift($gone[$keyB[$j]]);
                $pairs[$p] = [$pairs[$from][0], $j, true];
                unset($pairs[$from]);
            }
        }
        return array_values($pairs);
    }

    /** @return array<string, true> the different words of an entry, its keys left out */
    private static function bag(mixed $value): array
    {
        $text = '';
        $data = [$value];
        array_walk_recursive($data, static function (mixed $v) use (&$text): void {
            $text .= ' ' . ContentDiff::text($v);
        });
        return array_fill_keys(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], true);
    }

    // ─── Values ───

    /** @return list<mixed> */
    private static function blocksOf(string $body): array
    {
        $body   = trim($body);
        $blocks = $body === '' ? [] : BodyBlocks::parse($body) ?? [['type' => 'text', 'body' => $body]];
        // One empty text block is what the form writes for a page without content.
        return count($blocks) === 1 && self::blockCanon($blocks[0]) === self::blockCanon(['type' => 'text']) ? [] : $blocks;
    }

    private static function typeKey(mixed $block): string
    {
        $type = BodyBlocks::typeOf($block);
        return $type === null ? 'untyped' : 'type ' . $type;
    }

    private static function blockCanon(mixed $block): string
    {
        return self::typeKey($block) . ':' . self::canon(is_array($block) ? array_diff_key($block, ['type' => 1]) : $block);
    }

    /** A value in one spelling: key order, empty / missing keys and `3` / `"3"` make no difference. */
    private static function canon(mixed $value): string
    {
        $plain = static function (mixed $v) use (&$plain): mixed {
            if (!is_array($v)) {
                return $v === false ? '' : ContentDiff::text($v);
            }
            $out = [];
            foreach ($v as $k => $x) {
                $x = $plain($x);
                // An empty row keeps its place, an empty key says nothing.
                if (is_int($k) || ($x !== '' && $x !== [])) {
                    $out[$k] = $x;
                }
            }
            ksort($out);
            return $out;
        };
        $value = $plain($value);
        return serialize($value === [] ? '' : $value);
    }

    private static function isRows(mixed $value): bool
    {
        return $value === null || $value === '' || (is_array($value) && array_is_list($value));
    }

    /** null / '' or a list of scalars, with at least one side being a list (see html()). */
    private static function isPlainList(mixed $value): bool
    {
        return $value === null || (is_array($value) && array_is_list($value) && array_filter($value, is_scalar(...)) === $value);
    }

    private static function bool(mixed $value): ?bool
    {
        return match (true) {
            $value === null || $value === '' || $value === false || $value === 'false' => false,
            $value === true || $value === 'true'                                       => true,
            default                                                                    => null,
        };
    }

    /** @return list<string>|null the stored option values, null when there is more to it */
    private static function choices(array $def, mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === false) {
            return [];
        }
        if (!is_array($value)) {
            return is_scalar($value) && !is_bool($value) ? [ContentDiff::text($value)] : null;
        }
        $values = FieldSchema::multiValues($value);
        return array_is_list($value) && count($values) === count($value) ? $values : null;
    }

    /**
     * Option labels of the values; two options with one label get their value
     * added, a value that is no option (any more) is marked.
     *
     * @param list<string> $values
     * @return array<string, string> `k<value>` ⇒ label
     */
    private function names(array $def, array $values): array
    {
        $id = md5(serialize($def));
        if (!isset($this->labels[$id])) {
            $this->labels[$id] = [];
            foreach ($this->options->resolve($def) as $option) {
                $this->labels[$id]['k' . $option['value']] ??= trim($option['label']);
            }
        }
        $out     = [];
        $missing = FieldOptions::failed($def) ? '' : ' (' . $this->t('select_missing_option', 'not found') . ')';
        foreach ($values as $value) {
            $label = $this->labels[$id]['k' . $value] ?? $value . $missing;
            $out['k' . $value] = $label === '' ? $value : $label;
        }
        $uses = array_count_values($out);
        foreach ($out as $k => $label) {
            $out[$k] = $uses[$label] > 1 ? $label . ' (' . substr($k, 1) . ')' : $label;
        }
        return $out;
    }

    /** A stored structure as indented `key: value` lines, without YAML's quoting. */
    private static function outline(mixed $value, string $indent = ''): string
    {
        if (!is_array($value)) {
            return ContentDiff::text($value === false ? null : $value);
        }
        if ($indent === '' && self::isPlainList($value)) {
            return implode(', ', array_map(ContentDiff::text(...), $value));
        }
        ksort($value);
        $lines = [];
        foreach ($value as $key => $v) {
            if (!is_int($key) && in_array($v, [null, '', [], false], true)) {
                continue;
            }
            $text    = self::outline($v, $indent . '  ');
            $name    = is_int($key) ? '–' : $key . ':';
            $lines[] = $indent . $name . (is_array($v) || str_contains($text, "\n")
                ? "\n" . (is_array($v) ? $text : $indent . '  ' . str_replace("\n", "\n" . $indent . '  ', $text))
                : ' ' . $text);
        }
        return implode("\n", $lines);
    }

    /** The last resort for two values that read the same: exactly what is stored. */
    private static function stored(mixed $before, mixed $after): string
    {
        $a = ContentDiff::text($before);
        $b = ContentDiff::text($after);
        if ($a === $b || is_array($before) || is_array($after)) {
            [$a, $b] = [Yaml::dump($before, 4, 2), Yaml::dump($after, 4, 2)];
        }
        return ContentDiff::words(rtrim($a), rtrim($b));
    }

    private static function fileName(string $value): string
    {
        return str_starts_with($value, '/media/') ? basename($value) : $value;
    }

    private static function cut(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }

    /** Values that are replaced as a whole: "old → new". */
    private static function swap(string $before, string $after): string
    {
        return ContentDiff::mark('del', $before) . ($before !== '' && $after !== '' ? ' → ' : '') . ContentDiff::mark('ins', $after);
    }

    /** @return array<string, mixed> */
    private static function row(string $key, string $label, string $kind, ?string $html = null, ?array $rows = null, bool $tag = false, string $was = ''): array
    {
        return ['key' => $key, 'label' => $label, 'kind' => $kind, 'html' => $html, 'rows' => $rows, 'list' => false, 'tag' => $tag, 'was' => $was];
    }

    /** @return array<string, mixed> */
    private static function moved(string $key, string $label, string $was, string $excerpt): array
    {
        return self::row($key, $label, 'moved', htmlspecialchars($excerpt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), null, true, $was);
    }

    private function t(string $key, string $default): string
    {
        return is_string($this->t[$key] ?? null) ? $this->t[$key] : $default;
    }
}
