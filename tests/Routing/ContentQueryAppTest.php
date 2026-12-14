<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\RelationIndex;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * pages(), collection(name, {...}) and referrers() in templates; the admin
 * "Used by" card on page and item edit forms; console relations:rebuild.
 */
final class ContentQueryAppTest extends TestCase
{
    use BootsApp;

    private const TEMPLATE = '<h1>{{ page.title }}</h1>'
        . '{% set res = pages({parent: "/blog", template: "page", sort: "-publishedat", limit: 1, page: query.p ?? 1}) %}'
        . 'P{{ res.page }}/{{ res.pageCount }}T{{ res.total }}{% for p in res %}[{{ p.title }}]{% endfor %}'
        . '{% for i in collection("products", {where: {material: "wood"}}) %}({{ i.title }}){% endfor %}'
        . '{% for i in collection("products") %}<{{ i.title }}>{% endfor %}'
        . '{% for r in referrers("products/chair") %}<<{{ r.title }}>>{% endfor %}'
        . '{% set f = pages({parent: "/blog", where: {product: "chair"}, facets: ["product"], count: true}) %}'
        . 'F{{ f.total }}/{{ f|length }}/{{ f.facet("product", "CHAIR") }}/{% for v, n in f.facets.product %}{{ v }}={{ n }};{% endfor %}'
        . '{% set m = collection("products", {facets: "material", count: true}) %}M{% for v, n in m.facets.material %}{{ v }}={{ n }};{% endfor %}';

    private function site(?int $role = null): App
    {
        return $this->boot([], $role, self::TEMPLATE, function (TestSite $site): void {
            $site->write('site/templates/page.blocks.yaml', "fields:\n  product: { type: select, options_from: 'collection:products' }\n");
            $site->write('site/content/pages/blog/post/page.txt', "Title: Post\nStatus: published\nPublishedAt: 2026-01-01\nProduct: chair\n---\nPost\n");
            $site->write('site/content/pages/blog/second/page.txt', "Title: Second\nStatus: published\nPublishedAt: 2026-02-01\n---\nSecond\n");
            $site->write('site/content/pages/blog/draft/page.txt', "Title: Draft\nStatus: draft\nProduct: chair\n---\n");
            $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\nMaterial: Wood\n---\n");
            $site->write('site/content/collections/products/lamp/item.txt', "Title: Lamp\nStatus: published\nMaterial: brass\n---\n");
        });
    }

    public function testTemplateFunctions(): void
    {
        $app  = $this->site();
        $html = (string) $this->get($app, '/about')->getBody();
        self::assertStringContainsString('P1/2T2[Second]', $html);
        self::assertStringContainsString('(Chair)<Chair><Lamp>', $html);
        self::assertStringContainsString('<<Post>>', $html);
        self::assertStringNotContainsString('<<Draft>>', $html);
        self::assertStringContainsString('F1/0/1/chair=1;', $html, 'count + facets, the draft left out');
        self::assertStringContainsString('Mbrass=1;wood=1;', $html);
        self::assertStringContainsString('P2/2T2[Post]', (string) $this->get($this->reboot(null), '/about?p=2')->getBody());
        self::assertFileExists($this->site->dir . '/writable/cache/' . RelationIndex::FILE);
    }

    public function testAdminUsedByCard(): void
    {
        $this->site(\Delight\Auth\Role::ADMIN);
        $item = (string) $this->get($this->reboot(), '/admin/collections/products/chair/edit')->getBody();
        self::assertStringContainsString('id="used-by"', $item);
        self::assertStringContainsString('href="/admin/pages/blog/post/edit"', $item);
        self::assertStringContainsString('href="/admin/pages/blog/draft/edit"', $item, 'any state in the admin');
        self::assertStringContainsString('product', $item);

        $lamp = (string) $this->get($this->reboot(), '/admin/collections/products/lamp/edit')->getBody();
        self::assertStringNotContainsString('id="used-by"', $lamp);
    }

    public function testRelationsRebuildCommand(): void
    {
        $this->site();
        $root = dirname(__DIR__, 2);
        $cmd  = 'SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' ' . escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg($root . '/bin/console') . ' relations:rebuild 2>&1';
        exec('cd ' . escapeshellarg($root) . ' && ' . $cmd, $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertMatchesRegularExpression('/2 odkazů/', implode("\n", $out));
    }
}
