<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * `list:` in `_collection.yaml`: configurable columns and sorting of the
 * collection item list (Service\ListColumns, @admin/_list_cell.twig).
 */
final class CollectionListColumnsAppTest extends TestCase
{
    use BootsApp;

    private function app(bool $configured = true): App
    {
        return $this->boot([], \Delight\Auth\Role::ADMIN, null, function (TestSite $site) use ($configured): void {
            $list = $configured ? <<<'YAML'

                list:
                  columns: [title, position, publishAt, expireAt, status, color]
                  sort: -publishAt
                YAML : '';
            $site->write('site/content/collections/banners/_collection.yaml', <<<YAML
                label: Banners
                fields:
                  position: { type: select, label: Position, options: { top: Top bar, side: Sidebar } }
                  color: { type: color, label: Accent }
                {$list}
                YAML);
            $items = [
                'spring' => "Title: Spring sale\nStatus: published\nPosition: top\nPublishAt: 2026-03-01 08:00\nExpireAt: 2026-03-31 23:59\nColor: #ff0000\n",
                'winter' => "Title: Winter sale\nStatus: published\nPosition: side\nPublishAt: 2026-11-01 08:00\n",
                'draft'  => "Title: Draft idea\nStatus: draft\nPosition: gone\n",
            ];
            foreach ($items as $slug => $meta) {
                @mkdir($site->dir . "/site/content/collections/banners/{$slug}", 0775, true);
                $site->write("site/content/collections/banners/{$slug}/item.txt", $meta . "---\n");
            }
        });
    }

    /** @return list<string> */
    private function headers(string $html): array
    {
        preg_match('~<thead>(.*?)</thead>~s', $html, $m);
        preg_match_all('~<th[^>]*>(.*?)</th>~s', $m[1] ?? '', $th);
        return array_map(fn ($h) => trim(preg_replace('/\s+/', ' ', strip_tags($h))), $th[1]);
    }

    /** @return list<string> */
    private function order(string $html): array
    {
        preg_match_all('~<code class="cell-code">([a-z-]+)</code>~', $html, $m);
        return $m[1];
    }

    public function testWithoutListTheTableIsUnchanged(): void
    {
        $html = (string) $this->get($this->app(false), '/admin/collections/banners')->getBody();
        self::assertSame(['Title', 'Status', 'Sort', ''], $this->headers($html));
        self::assertStringNotContainsString('class="th-sort', $html, 'no sort links');
        self::assertSame(['draft', 'spring', 'winter'], $this->order($html), 'stored order: Sort, then title');
        self::assertMatchesRegularExpression('~<td class=" muted">—</td>~', $html, 'sort cell as before');
    }

    public function testConfiguredColumnsAndDefaultSort(): void
    {
        $html = (string) $this->get($this->app(), '/admin/collections/banners')->getBody();
        self::assertSame(['Title', 'Position', 'Publish ↓', 'Expires', 'Status', 'Accent', ''], $this->headers($html));
        self::assertSame(['winter', 'spring', 'draft'], $this->order($html), '-publishAt, undated last');
        self::assertStringContainsString('aria-sort="descending"', $html);
        self::assertStringContainsString('Top bar', $html, 'select label, not the stored value');
        self::assertStringContainsString('gone (not found)', $html);
        self::assertStringContainsString('<time datetime="2026-03-31T23:59:00', $html);
        self::assertStringContainsString("Mar\u{A0}31,\u{A0}2026\u{A0}23:59", $html);
        self::assertStringContainsString('<span class="cell-swatch" style="background: #ff0000"></span>', $html);
        self::assertStringNotContainsString('list-sort-reset', $html, 'default order: no reset link');
    }

    public function testSortFromTheQueryAndInvalidFallsBack(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/collections/banners?sort=position&dir=asc')->getBody();
        self::assertSame(['draft', 'winter', 'spring'], $this->order($html), 'by shown text: gone (not found) < Sidebar < Top bar');
        self::assertStringContainsString('href="?sort=position&amp;dir=desc"', $html, 'active column toggles');
        self::assertStringContainsString('list-sort-reset', $html);

        $html = (string) $this->get($this->reboot(), '/admin/collections/banners?sort=expireAt&dir=desc')->getBody();
        self::assertSame(['spring', 'draft', 'winter'], $this->order($html), 'one expiry date, the rest by title');

        $html = (string) $this->get($this->reboot(), '/admin/collections/banners?sort=body')->getBody();
        self::assertSame(['winter', 'spring', 'draft'], $this->order($html), 'unknown key ⇒ default order');
    }
}
