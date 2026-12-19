<?php

declare(strict_types=1);

namespace Station0\Support;

/**
 * Pending revisions (0.57): a contributor's proposed change to live content,
 * kept next to the file it would replace until an editor publishes it.
 *
 *   page.txt          → page.pending.txt
 *   page.en.txt       → page.pending.en.txt
 *   item.txt          → item.pending.txt
 *   item.en.txt       → item.pending.en.txt
 *
 * The file is front matter + body like a content file, holding only the
 * text the form edits (Title, Metatitle, fields, body) and the revision's
 * own keys: `RevisionState` (draft | pending), `RevisionBy` (user id),
 * `RevisionAt`, `RevisionBase` (ContentVersion of the live file the change
 * started from) and `ReviewNote` (set when an editor returns it). Structure
 * and visibility always come from the live file: publishing lays the
 * revision over the live entry and saves that (ContentRepository /
 * CollectionRepository `withRevision()`).
 *
 * The name never counts as content: ContentIndex skips it when picking a
 * page folder's content file, `/media` and uploads refuse it, items only
 * know `item.txt` / `item.<code>.txt`. It travels with its folder (rename,
 * move, delete) like translations do.
 */
final class Revision
{
    public const DRAFT   = 'draft';
    public const PENDING = 'pending';

    /** Front-matter keys of the revision itself (lower-cased, as read). */
    public const KEYS = ['revisionstate', 'revisionby', 'revisionat', 'revisionbase', 'reviewnote'];

    /** `page.txt` → `page.pending.txt`; with $lang the translation's `page.pending.en.txt`. */
    public static function fileFor(string $contentFile, string $lang = ''): string
    {
        $file = substr($contentFile, 0, -4) . '.pending.txt';
        return $lang === '' ? $file : substr($file, 0, -4) . '.' . $lang . '.txt';
    }

    /** True for a revision file name (`*.pending.txt`, `*.pending.<code>.txt`), any case. */
    public static function isRevisionFile(string $file): bool
    {
        return preg_match('/\.pending(\.[a-z0-9-]+)?\.txt$/i', basename($file)) === 1;
    }

    /**
     * The revision stored in $file: parsed front matter (lower-cased keys),
     * body and its own fields; null when there is none.
     *
     * @return array{meta: array<string, mixed>, body: string, state: string, by: ?int, at: ?string, base: string, note: ?string, file: string}|null
     */
    public static function read(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        [$meta, $body] = FrontMatter::parse($raw);
        $state = strtolower(trim((string) ($meta['revisionstate'] ?? '')));
        $by    = $meta['revisionby'] ?? null;
        $note  = isset($meta['reviewnote']) && is_scalar($meta['reviewnote']) ? trim((string) $meta['reviewnote']) : '';
        return [
            'meta'  => $meta,
            'body'  => $body,
            'state' => $state === self::PENDING ? self::PENDING : self::DRAFT,
            'by'    => is_scalar($by) && ctype_digit(trim((string) $by)) && (int) $by > 0 ? (int) $by : null,
            'at'    => isset($meta['revisionat']) && is_scalar($meta['revisionat']) ? (string) $meta['revisionat'] : null,
            'base'  => isset($meta['revisionbase']) && is_scalar($meta['revisionbase']) ? trim((string) $meta['revisionbase']) : '',
            'note'  => $note !== '' ? $note : null,
            'file'  => $file,
        ];
    }

    /**
     * Write a revision: the revision keys first, then $fields (already
     * capitalized front-matter keys), then the body. Atomic (tmp + rename).
     *
     * @param array<string, mixed> $fields
     */
    public static function write(string $file, string $state, ?int $by, string $base, ?string $note, array $fields, string $body): void
    {
        $head = [
            'RevisionState' => $state === self::PENDING ? self::PENDING : self::DRAFT,
            'RevisionBy'    => $by !== null ? (string) $by : null,
            'RevisionAt'    => date('Y-m-d H:i:s'),
            'RevisionBase'  => $base,
            'ReviewNote'    => $note,
        ];
        foreach ($fields as $key => $value) {
            if (!in_array(strtolower((string) $key), self::KEYS, true)) {
                $head[(string) $key] = $value;
            }
        }
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, FrontMatter::serialize($head, $body));
        rename($tmp, $file);
    }

    /** Change only the state / note of a stored revision (return to author). */
    public static function mark(string $file, string $state, ?string $note): bool
    {
        $rev = self::read($file);
        if ($rev === null) {
            return false;
        }
        $fields = [];
        foreach ($rev['meta'] as $key => $value) {
            if (!in_array($key, self::KEYS, true)) {
                $fields[ucfirst((string) $key)] = $value;
            }
        }
        $head = [
            'RevisionState' => $state === self::PENDING ? self::PENDING : self::DRAFT,
            'RevisionBy'    => $rev['by'] !== null ? (string) $rev['by'] : null,
            'RevisionAt'    => $rev['at'],
            'RevisionBase'  => $rev['base'],
            'ReviewNote'    => $note,
        ] + $fields;
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, FrontMatter::serialize($head, $rev['body']));
        rename($tmp, $file);
        return true;
    }

    public static function delete(string $file): bool
    {
        return is_file($file) && @unlink($file);
    }
}
