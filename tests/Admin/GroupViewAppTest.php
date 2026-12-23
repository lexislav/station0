<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Menu group view (/admin/groups/{id}): page subtrees, every stream and the
 * collections share one section layout — heading row with its actions, then
 * the card.
 */
final class GroupViewAppTest extends TestCase
{
    use BootsApp;

    private function app(string $locale = 'en'): App
    {
        return $this->boot([], prepare: function (TestSite $site) use ($locale): void {
            $site->configure(['admin_locale' => $locale]);
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\nGroup: Shop\n---\nAbout\n");
            $site->write('site/content/pages/news/page.txt', "Title: News\nStatus: published\nGroup: Shop\nAllowedChildTemplates: page\n---\nNews\n");
            $site->write('site/content/pages/news/first/page.txt', "Title: First\nStatus: published\n---\nFirst\n");
            $site->write('site/content/pages/news/second/page.txt', "Title: Second\nStatus: published\nUpdated: 2026-03-04\n---\nSecond\n");
            $site->write('site/content/pages/docs/page.txt', "Title: Docs\nStatus: published\nGroup: Shop\nAllowedChildTemplates: page\n---\nDocs\n");
            $site->write('site/content/pages/docs/intro/page.txt', "Title: Intro\nStatus: published\n---\nIntro\n");
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\ngroup: Shop\n");
            $site->write('site/content/collections/products/mug/item.txt', "Title: Mug\nStatus: published\n---\n");
            touch($site->dir . '/site/content/pages/news/first/page.txt', mktime(12, 0, 0, 2, 1, 2026));
        });
    }

    /** @return list<string> the h2 of every section head, in order */
    private function sectionTitles(string $html): array
    {
        preg_match_all('/<div class="section-head[^"]*">\s*<div class="section-title">\s*<h2>([^<]+)<\/h2>/', $html, $m);
        return $m[1];
    }

    public function testEverySectionHasTheSameHeadingRow(): void
    {
        $html = (string) $this->get($this->app(), '/admin/groups/shop')->getBody();

        self::assertSame(['Pages', 'Docs', 'News', 'Collections'], $this->sectionTitles($html));
        self::assertSame(4, preg_match_all('/class="[^"]*\bview-section\b/', $html), 'pages, two streams, collections');
        // Every stream of a group is shown, without the Streams tab's selector.
        self::assertStringNotContainsString('<div class="stream-selector">', $html);
        self::assertSame(2, substr_count($html, 'class="stream-records-view view-section active"'));
        // The record button sits in its stream's heading row.
        self::assertMatchesRegularExpression(
            '#<div class="section-actions">\s*<a class="btn primary" href="/admin/pages/new\?parent=%2Fnews">#',
            $html,
        );
        // A single page subtree gets its "New page" button in its heading row too.
        self::assertMatchesRegularExpression(
            '#<div class="section-actions">\s*<a class="btn primary" href="/admin/pages/new\?parent=%2Fabout">#',
            $html,
        );
    }

    public function testRecordsShowTheirUpdatedDate(): void
    {
        $html = (string) $this->get($this->app(), '/admin/groups/shop')->getBody();
        $list = substr($html, (int) strpos($html, 'data-parent="/news"'));
        $list = substr($list, 0, (int) strpos($list, '</ul>'));

        self::assertStringContainsString("<span class=\"updated\">Mar\u{A0}4,\u{A0}2026</span>", $list, 'Updated: value');
        self::assertStringContainsString("<span class=\"updated\">Feb\u{A0}1,\u{A0}2026</span>", $list, 'file time without Updated:');
    }

    public function testCollectionsTableIsTranslated(): void
    {
        $html = (string) $this->get($this->app('cs'), '/admin/groups/shop')->getBody();
        $table = substr($html, (int) strpos($html, 'id="view-group-collections"'));

        self::assertStringContainsString('<th>Kolekce</th>', $table);
        self::assertStringContainsString('<th>Položky</th>', $table);
        self::assertStringContainsString('Spravovat →', $table);
        self::assertStringNotContainsString('Manage', $table);
    }
}
