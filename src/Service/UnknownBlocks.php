<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\AtomicFile;
use Station0\Support\BlockMerge;
use Station0\Support\BodyBlocks;
use Station0\Support\ContentVersion;
use Station0\Support\FrontMatter;

/**
 * Blocks in stored content whose type no longer exists on the site
 * ({@see BlockRegistry::known()}: no schema, no template). They are not
 * rendered and every save keeps them; only remove() — an admin's choice on
 * `{adminPath}/settings/unknown-blocks` — or × in the page form deletes them.
 *
 * find() reads every body, so it runs on that screen only.
 *
 * remove() works per page / item in all its languages at once: translated
 * blocks are matched to the default's by index (BlockMerge), so taking a
 * block out of one file alone would shift the others. Only the body is
 * rewritten; front matter (also `Updated:`) stays byte for byte, and no
 * content event is fired — nothing visible changes.
 */
final class UnknownBlocks
{
    private const PREVIEW_MAX = 2000;

    public function __construct(
        private readonly ContentRepository $pages,
        private readonly CollectionRepository $collections,
        private readonly BlockRegistry $blocks,
        private readonly FileCache $cache,
    ) {}

    /**
     * Unknown types with the entries that hold them, both sorted by name.
     *
     * @return list<array{type: string, count: int, entries: list<array{key: string, kind: string, title: string, path: string, langs: list<string>, count: int, version: string, preview: string}>}>
     */
    public function find(): array
    {
        $types = [];
        foreach ($this->entries() as $key => $e) {
            $perType = [];
            foreach ($e['files'] as $lang => $file) {
                foreach ($this->unknownIn(self::bodyOf($file)) as $block) {
                    $type = (string) $block['type'];
                    $perType[$type]['langs'][$lang] = true;
                    $perType[$type]['blocks'][]     = $block;
                }
            }
            foreach ($perType as $type => $found) {
                $types[$type][] = [
                    'key'     => $key,
                    'kind'    => $e['kind'],
                    'title'   => $e['title'],
                    'path'    => $e['path'],
                    'langs'   => array_values(array_filter(array_map('strval', array_keys($found['langs'])))),
                    'count'   => count($found['blocks']),
                    'version' => self::versionOf($e['files']),
                    'preview' => mb_strimwidth(BlockMerge::dump($found['blocks']), 0, self::PREVIEW_MAX, '…'),
                ];
            }
        }
        ksort($types, SORT_NATURAL | SORT_FLAG_CASE);
        $out = [];
        foreach ($types as $type => $entries) {
            usort($entries, static fn (array $a, array $b): int => [$a['kind'] !== 'page', $a['path']] <=> [$b['kind'] !== 'page', $b['path']]);
            $out[] = ['type' => (string) $type, 'count' => array_sum(array_column($entries, 'count')), 'entries' => $entries];
        }
        return $out;
    }

    /**
     * Delete the blocks of $type from the chosen entries. An entry whose
     * files changed since find() ($versions: key ⇒ its `version`) or that
     * is gone is skipped, as is a file that cannot be written.
     *
     * @param array<string, string> $versions
     * @return array{removed: int, skipped: int}
     */
    public function remove(string $type, array $versions): array
    {
        $removed = $skipped = 0;
        if ($this->blocks->known($type)) {
            return ['removed' => 0, 'skipped' => count($versions)];
        }
        $entries = $this->entries();
        foreach ($versions as $key => $version) {
            $e = $entries[$key] ?? null;
            if ($e === null || !hash_equals(self::versionOf($e['files']), $version)) {
                $skipped++;
                continue;
            }
            try {
                $removed += $this->removeFrom($e['files'], $type, $e['kind'] === 'page' ? $this->pages->history() : $this->collections->history());
            } catch (\RuntimeException) {
                $skipped++;
            }
            $e['kind'] === 'page'
                ? $this->pages->index()->pagesChanged(dirname($e['files']['']))
                : $this->collections->index()->collectionChanged(...explode('/', $e['path'], 2));
        }
        if ($removed > 0) {
            $this->cache->flush();
        }
        return ['removed' => $removed, 'skipped' => $skipped];
    }

    /** @param array<string, string> $files language ('' = default) ⇒ content file */
    private function removeFrom(array $files, string $type, ?ContentHistory $history): int
    {
        $removed      = 0;
        $defaultEmpty = false;
        foreach ($files as $lang => $file) {
            $raw  = (string) file_get_contents($file);
            $body = FrontMatter::parse($raw)[1];
            $new  = self::without($body, $type, $n);
            if ($n > 0) {
                // An empty translation means "follow the default": `[]` = no blocks here.
                $new = $new === '' && $lang !== '' && !$defaultEmpty ? '[]' : $new;
                $before = $history?->snapshot($file);
                $after  = FrontMatter::replaceBody($raw, $new);
                AtomicFile::write($file, $after);
                $history?->saved($files[''], (string) $lang, $before, $after, static fn (): bool => false);
                $removed += $n;
                $body = $new;
            }
            if ($lang === '') {
                $defaultEmpty = trim($body) === '' || BodyBlocks::parse($body) === [];
            }
        }
        return $removed;
    }

    /**
     * $body without the blocks of $type (top level and in Layout columns);
     * '' when none is left. $count = how many went.
     */
    private static function without(string $body, string $type, ?int &$count = null): string
    {
        $count  = 0;
        $blocks = BodyBlocks::parse($body) ?? [];
        $is     = static fn (mixed $b): bool => is_array($b) && is_scalar($b['type'] ?? null) && (string) $b['type'] === $type;
        $gone   = [];
        $nested = false;
        foreach ($blocks as $i => $block) {
            if ($is($block)) {
                $gone[$i] = true;
                $count++;
                continue;
            }
            if (!BodyBlocks::isContainer($block) || !is_array($block['columns'] ?? null)) {
                continue;
            }
            foreach ($block['columns'] as $c => $col) {
                if (!is_array($col) || !is_array($col['blocks'] ?? null)) {
                    continue;
                }
                $left = array_values(array_filter($col['blocks'], static fn (mixed $b): bool => !$is($b)));
                if (count($left) !== count($col['blocks'])) {
                    $count += count($col['blocks']) - count($left);
                    $blocks[$i]['columns'][$c]['blocks'] = $left;
                    $nested = true;
                }
            }
        }
        if ($count === 0) {
            return $body;
        }
        $left = array_values(array_diff_key($blocks, $gone));
        if ($left === []) {
            return '';
        }
        if (!$nested) {
            // Cut the elements out of the text, so the others keep their
            // spelling (comments, dates, quotes).
            $parts = preg_split('/^(?=-(?:\s|$))/m', $body) ?: [];
            $head  = str_starts_with($parts[0] ?? '', '-') ? '' : (string) array_shift($parts);
            $text  = $head . implode('', array_diff_key($parts, $gone));
            if (count($parts) === count($blocks) && BodyBlocks::parse($text) == $left) {
                return $text;
            }
        }
        return BlockMerge::dump($left);
    }

    /** @return list<array<string, mixed>> */
    private function unknownIn(string $body): array
    {
        $out = [];
        BodyBlocks::each(BodyBlocks::parse($body) ?? [], function (array $block) use (&$out): void {
            if (is_scalar($block['type'] ?? null) && !$this->blocks->known((string) $block['type'])) {
                $out[] = $block;
            }
        });
        return $out;
    }

    /**
     * Every page and item, any state, with its content files.
     *
     * @return array<string, array{kind: string, title: string, path: string, files: array<string, string>}>
     */
    private function entries(): array
    {
        $out = [];
        foreach ($this->pages->in('')->all() as $page) {
            $out['page:' . $page->urlPath] = ['kind' => 'page', 'title' => $page->title, 'path' => $page->urlPath,
                'files' => self::filesOf($page->filePath, $page->translations)];
        }
        foreach ($this->collections->names() as $name) {
            foreach ($this->collections->in('')->items($name, true) as $item) {
                $path = $name . '/' . $item->slug;
                $out['item:' . $path] = ['kind' => 'item', 'title' => $item->title, 'path' => $path,
                    'files' => self::filesOf($item->filePath, $item->translations)];
            }
        }
        return $out;
    }

    /**
     * @param list<string> $langs
     * @return array<string, string>
     */
    private static function filesOf(string $file, array $langs): array
    {
        $files = ['' => $file];
        foreach ($langs as $lang) {
            $translation = Languages::translationFile($file, $lang);
            if (is_file($translation)) {
                $files[$lang] = $translation;
            }
        }
        return $files;
    }

    private static function bodyOf(string $file): string
    {
        return FrontMatter::parse((string) @file_get_contents($file))[1];
    }

    /** @param array<string, string> $files */
    private static function versionOf(array $files): string
    {
        return implode('.', array_map(ContentVersion::of(...), $files));
    }
}
