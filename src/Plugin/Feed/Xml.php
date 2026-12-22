<?php

declare(strict_types=1);

namespace Station0\Plugin\Feed;

/**
 * Writes a feed document — RSS 2.0 or Atom 1.0 — from the plain data
 * Feeds::document() collects. Every value is escaped here; HTML content
 * goes into `content:encoded` as CDATA (RSS) or escaped `type="html"`
 * text (Atom).
 *
 * Feed:  title, link (page URL), self (feed URL), id, description, language,
 *        updated (Unix time), author (site name), generator
 * Entry: title, url, id (= url unless the origin changed), published, updated (Unix time), author, summary
 *        (plain text), content (HTML or null), image (enclosure / thumb)
 */
final class Xml
{
    public const TYPES = [
        'rss'  => 'application/rss+xml',
        'atom' => 'application/atom+xml',
    ];

    /** @param array<string, mixed> $feed @param list<array<string, mixed>> $entries */
    public static function render(string $format, array $feed, array $entries): string
    {
        return $format === 'atom' ? self::atom($feed, $entries) : self::rss($feed, $entries);
    }

    /** @param array<string, mixed> $feed @param list<array<string, mixed>> $entries */
    public static function rss(array $feed, array $entries): string
    {
        $media = false;
        foreach ($entries as $e) {
            $media = $media || ($e['image']['thumb'] ?? null) !== null;
        }
        $out = ['<?xml version="1.0" encoding="UTF-8"?>',
            '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/"' . ($media ? ' xmlns:media="http://search.yahoo.com/mrss/"' : '') . '>',
            '  <channel>',
            '    <title>' . self::esc($feed['title']) . '</title>',
            '    <link>' . self::esc($feed['link']) . '</link>',
            '    <description>' . self::esc($feed['description'] !== '' ? $feed['description'] : $feed['title']) . '</description>',   // required
            '    <atom:link href="' . self::esc($feed['self']) . '" rel="self" type="' . self::TYPES['rss'] . '"/>',
        ];
        if ($feed['language'] !== '') {
            $out[] = '    <language>' . self::esc($feed['language']) . '</language>';
        }
        $out[] = '    <lastBuildDate>' . gmdate(DATE_RSS, $feed['updated']) . '</lastBuildDate>';
        $out[] = '    <generator>' . self::esc($feed['generator']) . '</generator>';
        foreach ($entries as $e) {
            $out[] = '    <item>';
            $out[] = '      <title>' . self::esc($e['title']) . '</title>';
            $out[] = '      <link>' . self::esc($e['url']) . '</link>';
            $out[] = '      <guid isPermaLink="' . ($e['id'] === $e['url'] ? 'true' : 'false') . '">' . self::esc($e['id']) . '</guid>';
            $out[] = '      <pubDate>' . gmdate(DATE_RSS, $e['published']) . '</pubDate>';
            if ($e['author'] !== '') {
                $out[] = '      <dc:creator>' . self::esc($e['author']) . '</dc:creator>';
            }
            $out[] = '      <description>' . self::esc($e['summary']) . '</description>';
            if ($e['content'] !== null) {
                $out[] = '      <content:encoded>' . self::cdata($e['content']) . '</content:encoded>';
            }
            if (($img = $e['image']) !== null) {
                $out[] = '      <enclosure url="' . self::esc($img['url']) . '" length="' . $img['length'] . '" type="' . self::esc($img['type']) . '"/>';
                if ($img['thumb'] !== null) {
                    $out[] = '      <media:content url="' . self::esc($img['thumb']) . '" medium="image"'
                        . ($img['width'] !== null ? ' width="' . $img['width'] . '" height="' . $img['height'] . '"' : '') . '/>';
                }
            }
            $out[] = '    </item>';
        }
        $out[] = '  </channel>';
        $out[] = '</rss>';
        return implode("\n", $out) . "\n";
    }

    /** @param array<string, mixed> $feed @param list<array<string, mixed>> $entries */
    public static function atom(array $feed, array $entries): string
    {
        $out = ['<?xml version="1.0" encoding="UTF-8"?>',
            '<feed xmlns="http://www.w3.org/2005/Atom"' . ($feed['language'] !== '' ? ' xml:lang="' . self::esc($feed['language']) . '"' : '') . '>',
            '  <id>' . self::esc($feed['id']) . '</id>',
            '  <title>' . self::esc($feed['title']) . '</title>',
        ];
        if ($feed['description'] !== '') {
            $out[] = '  <subtitle>' . self::esc($feed['description']) . '</subtitle>';
        }
        $out[] = '  <link rel="self" type="' . self::TYPES['atom'] . '" href="' . self::esc($feed['self']) . '"/>';
        $out[] = '  <link rel="alternate" type="text/html" href="' . self::esc($feed['link']) . '"/>';
        $out[] = '  <updated>' . gmdate(DATE_ATOM, $feed['updated']) . '</updated>';
        // Atom needs an author for every entry: the site stands in.
        $out[] = '  <author><name>' . self::esc($feed['author']) . '</name></author>';
        $out[] = '  <generator>' . self::esc($feed['generator']) . '</generator>';
        foreach ($entries as $e) {
            $out[] = '  <entry>';
            $out[] = '    <id>' . self::esc($e['id']) . '</id>';
            $out[] = '    <title>' . self::esc($e['title']) . '</title>';
            $out[] = '    <link rel="alternate" type="text/html" href="' . self::esc($e['url']) . '"/>';
            $out[] = '    <published>' . gmdate(DATE_ATOM, $e['published']) . '</published>';
            $out[] = '    <updated>' . gmdate(DATE_ATOM, $e['updated']) . '</updated>';
            if ($e['author'] !== '') {
                $out[] = '    <author><name>' . self::esc($e['author']) . '</name></author>';
            }
            if ($e['summary'] !== '') {
                $out[] = '    <summary type="text">' . self::esc($e['summary']) . '</summary>';
            }
            if ($e['content'] !== null) {
                $out[] = '    <content type="html">' . self::esc($e['content']) . '</content>';
            }
            if (($img = $e['image']) !== null) {
                $out[] = '    <link rel="enclosure" type="' . self::esc($img['type']) . '" length="' . $img['length'] . '" href="' . self::esc($img['url']) . '"/>';
            }
            $out[] = '  </entry>';
        }
        $out[] = '</feed>';
        return implode("\n", $out) . "\n";
    }

    /** Text for XML: escaped, characters XML 1.0 forbids dropped. */
    public static function esc(string $s): string
    {
        return htmlspecialchars(self::clean($s), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** CDATA section; a `]]>` inside is split across two sections. */
    public static function cdata(string $s): string
    {
        return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', self::clean($s)) . ']]>';
    }

    private static function clean(string $s): string
    {
        $s = mb_scrub($s, 'UTF-8');
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
    }
}
