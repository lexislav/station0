<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\TestCase;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Support\FrontMatter;
use Station0\Support\PageOrder;

/** `ChildOrder:` — order of a parent page's children (PageOrder). */
final class ChildOrderTest extends TestCase
{
    private string $pagesDir;

    protected function setUp(): void
    {
        $this->pagesDir = sys_get_temp_dir() . '/s0-childorder-' . bin2hex(random_bytes(6));
        @mkdir($this->pagesDir, 0775, true);
        $this->addPage('/', 'page', 'Home');
        $this->addPage('/blog', 'blog', 'Blog', "AllowedChildTemplates: article\n");
        $this->addPage('/blog/beta', 'article', 'Beta', "PublishedAt: 2026-03-01\nSort: 10\n");
        $this->addPage('/blog/alpha', 'article', 'alpha', "PublishedAt: 2026-01-15\nSort: 30\n");
        $this->addPage('/blog/gamma', 'article', 'Gamma', "PublishAt: 2026-02-01 09:00\nSort: 20\n");
        $this->addPage('/about', 'page', 'About', "Sort: 20\n");
        $this->addPage('/contact', 'page', 'Contact', "Sort: 10\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->pagesDir));
    }

    private function addPage(string $path, string $template, string $title, string $frontMatter = ''): void
    {
        $dir = rtrim($this->pagesDir . $path, '/');
        @mkdir($dir, 0775, true);
        file_put_contents("{$dir}/{$template}.txt", "Title: {$title}\nStatus: published\n{$frontMatter}---\nBody\n");
    }

    private function setMeta(string $file, string $key, string $value): void
    {
        $path = $this->pagesDir . $file;
        $text = (string) file_get_contents($path);
        file_put_contents($path, preg_replace('/^---$/m', "{$key}: {$value}\n---", $text, 1));
    }

    /** @return list<string> */
    private function slugs(array $pages): array
    {
        return array_map(fn ($p) => $p->slug, $pages);
    }

    public function testStreamDefaultsToNewestFirst(): void
    {
        $repo = new ContentRepository($this->pagesDir);
        self::assertSame(PageOrder::DATE_DESC, $repo->childOrderOf('/blog'));
        self::assertSame(PageOrder::DATE_DESC, $repo->find('/blog')->childOrderMode());
        // PublishedAt beats Sort; gamma has only PublishAt.
        self::assertSame(['beta', 'gamma', 'alpha'], $this->slugs($repo->children('/blog')));
    }

    public function testOrdinaryParentKeepsSortThenTitle(): void
    {
        $repo = new ContentRepository($this->pagesDir);
        self::assertSame(PageOrder::CUSTOM, $repo->childOrderOf('/'));
        self::assertSame(['contact', 'about', 'blog'], $this->slugs($repo->children('/')));
    }

    public function testEveryModeFromFrontMatter(): void
    {
        $cases = [
            'date-asc'   => ['alpha', 'gamma', 'beta'],
            'title-asc'  => ['alpha', 'beta', 'gamma'],   // case-insensitive
            'title-desc' => ['gamma', 'beta', 'alpha'],
            'custom'     => ['beta', 'gamma', 'alpha'],   // Sort 10, 20, 30
            'Date-Desc'  => ['beta', 'gamma', 'alpha'],
            'nonsense'   => ['beta', 'gamma', 'alpha'],   // unknown ⇒ stream default
        ];
        foreach ($cases as $mode => $expected) {
            $file = $this->pagesDir . '/blog/blog.txt';
            file_put_contents($file, "Title: Blog\nStatus: published\nAllowedChildTemplates: article\nChildOrder: {$mode}\n---\n");
            touch($file, time() + 1 + count($expected));
            clearstatcache();
            $repo = new ContentRepository($this->pagesDir);
            self::assertSame($expected, $this->slugs($repo->children('/blog')), $mode);
        }
    }

    public function testChildOrderWorksOnAnyParent(): void
    {
        $this->setMeta('/page.txt', 'ChildOrder', 'title-desc');
        $repo = new ContentRepository($this->pagesDir);
        self::assertSame(['contact', 'blog', 'about'], $this->slugs($repo->children('/')));
        self::assertSame(['contact', 'blog', 'about'], $this->slugs($repo->navChildren('/')));
        // all() (the admin tree) follows the same order.
        $top = array_values(array_filter($repo->all(), fn ($p) => $p->depth() === 1));
        self::assertSame(['contact', 'blog', 'about'], $this->slugs($top));
    }

    public function testOrderArgumentOverridesTheParent(): void
    {
        $repo = new ContentRepository($this->pagesDir);
        self::assertSame(['alpha', 'beta', 'gamma'], $this->slugs($repo->children('/blog', false, 'title-asc')));
        self::assertSame(['beta', 'gamma', 'alpha'], $this->slugs($repo->children('/blog', false, 'custom')));
        self::assertSame(['about', 'blog', 'contact'], $this->slugs($repo->navChildren('/', 'title-asc')));
        // Unknown override ⇒ the parent's order.
        self::assertSame(['beta', 'gamma', 'alpha'], $this->slugs($repo->children('/blog', false, 'bogus')));
    }

    public function testDateFallsBackToUpdatedAndUndatedGoLast(): void
    {
        $this->addPage('/blog/delta', 'article', 'Delta', "Updated: 2026-02-15 10:00\n");
        $this->addPage('/blog/omega', 'article', 'Omega');
        $repo = new ContentRepository($this->pagesDir);
        // omega has no date in front matter ⇒ its file mtime (now) ⇒ newest.
        self::assertSame(['omega', 'beta', 'delta', 'gamma', 'alpha'], $this->slugs($repo->children('/blog')));

        self::assertNull(PageOrder::dateOf($repo->find('/blog/omega')));
        $pages = PageOrder::sort($repo->children('/blog'), PageOrder::DATE_ASC);   // no mtime fallback
        self::assertSame(['alpha', 'gamma', 'delta', 'beta', 'omega'], $this->slugs($pages));
    }

    public function testTiesBreakOnTitleThenSlug(): void
    {
        $this->addPage('/blog/b-same', 'article', 'Same', "PublishedAt: 2026-04-01\n");
        $this->addPage('/blog/a-same', 'article', 'Same', "PublishedAt: 2026-04-01\n");
        $this->addPage('/blog/aardvark', 'article', 'Aardvark', "PublishedAt: 2026-04-01\n");
        $repo = new ContentRepository($this->pagesDir);
        self::assertSame(['aardvark', 'a-same', 'b-same'], array_slice($this->slugs($repo->children('/blog')), 0, 3));
    }

    public function testTitlesCollateInTheSiteLocale(): void
    {
        $this->addPage('/blog/cesta', 'article', 'Cesta');
        $this->addPage('/blog/cokolada', 'article', 'Čokoláda');
        $this->addPage('/blog/dum', 'article', 'Dům');
        $repo = new ContentRepository($this->pagesDir);
        $repo->setCollation('cs_CZ');
        $titles = array_map(fn ($p) => $p->title, $repo->children('/blog', false, 'title-asc'));
        self::assertSame(['alpha', 'Beta', 'Cesta', 'Čokoláda', 'Dům', 'Gamma'], $titles);
    }

    public function testSwitchingToCustomSeedsSortFromTheVisibleOrder(): void
    {
        $repo = new ContentRepository($this->pagesDir);
        self::assertTrue($repo->setChildOrder('/blog', 'custom'));

        $meta = FrontMatter::parse((string) file_get_contents($this->pagesDir . '/blog/blog.txt'))[0];
        self::assertSame('custom', $meta['childorder']);
        // Date order beta, gamma, alpha becomes Sort 10, 20, 30 — nothing jumps.
        self::assertSame(['beta', 'gamma', 'alpha'], $this->slugs($repo->children('/blog')));
        self::assertSame([10, 20, 30], array_map(fn ($p) => $p->sort, $repo->children('/blog')));

        // Away from custom: Sort stays as it is.
        self::assertTrue($repo->setChildOrder('/blog', 'title-desc'));
        self::assertSame(['gamma', 'beta', 'alpha'], $this->slugs($repo->children('/blog')));
        self::assertSame(30, $repo->find('/blog/alpha')->sort);

        self::assertFalse($repo->setChildOrder('/blog', 'sideways'));
        self::assertFalse($repo->setChildOrder('/missing', 'custom'));
    }

    public function testSetChildOrderOnTheTopLevel(): void
    {
        $repo = new ContentRepository($this->pagesDir);
        self::assertTrue($repo->setChildOrder('/', 'title-asc'));
        self::assertStringContainsString('ChildOrder: title-asc', (string) file_get_contents($this->pagesDir . '/page.txt'));
        self::assertSame(['about', 'blog', 'contact'], $this->slugs($repo->children('/')));
    }

    public function testChildOrderIsSharedAcrossTranslations(): void
    {
        $languages = new Languages(['cs' => [], 'en' => []]);
        file_put_contents($this->pagesDir . '/blog/blog.en.txt', "Title: Blog EN\nChildOrder: title-asc\n---\n");
        foreach (['beta' => 'Zulu', 'alpha' => 'Yankee', 'gamma' => 'Xray'] as $slug => $title) {
            file_put_contents("{$this->pagesDir}/blog/{$slug}/article.en.txt", "Title: {$title}\n---\n");
        }
        $repo = new ContentRepository($this->pagesDir, null, null, $languages);
        // The translation's ChildOrder is ignored: date-desc in both languages.
        self::assertSame(['beta', 'gamma', 'alpha'], $this->slugs($repo->in('en')->children('/blog')));

        // A title order follows the titles of the language read.
        self::assertSame(['alpha', 'beta', 'gamma'], $this->slugs($repo->in('cs')->children('/blog', false, 'title-asc')));
        self::assertSame(['gamma', 'alpha', 'beta'], $this->slugs($repo->in('en')->children('/blog', false, 'title-asc')));

        // Setting it through a translated view writes the default file only.
        self::assertTrue($repo->in('en')->setChildOrder('/blog', 'title-desc'));
        self::assertStringContainsString('ChildOrder: title-desc', (string) file_get_contents($this->pagesDir . '/blog/blog.txt'));
        self::assertStringContainsString('ChildOrder: title-asc', (string) file_get_contents($this->pagesDir . '/blog/blog.en.txt'));
    }

    public function testOrderingReadsNoContentFile(): void
    {
        (new ContentRepository($this->pagesDir))->children('/blog');   // builds + persists nothing (in-memory index)
        $repo = new ContentRepository($this->pagesDir);
        $repo->children('/blog', false, 'title-asc');
        foreach ($repo->children('/blog') as $page) {
            $ref = new \ReflectionProperty($page, 'bodyLoader');
            self::assertNotNull($ref->getValue($page), 'bodies stay unread');
        }
    }
}
