<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Seo;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\Seo\HtmlToMarkdown;
use Station0\Plugin\Seo\Markdown;
use Station0\Plugin\Plugins;
use Station0\Plugin\Redirects\Rules;
use Station0\Plugin\Seo\Plugin;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** The `seo` plugin for AI readers: /llms.txt, /llms-full.txt, Markdown versions of pages. */
final class SeoLlmsAppTest extends TestCase
{
    use BootsApp;

    private const LAYOUT = '<html><head>{{ head_tags() }}</head><body>{{ content|raw }}</body></html>';

    private function app(array $options = [], ?\Closure $prepare = null, ?int $role = null): App
    {
        $options += ['canonicalBase' => 'https://example.com', 'siteName' => 'Studio'];
        return $this->boot(['seo' => $options], $role, self::LAYOUT, function (TestSite $site) use ($prepare) {
            $site->write('site/content/pages/page.txt', "Title: Home\nStatus: published\nSummary: Chairs and tables from Brno.\n---\nHome body\n");
            $site->write('site/content/pages/about/page.txt',
                "Title: About\nStatus: published\nSeo_description: Who we are.\nPublishedAt: 2026-01-05\nUpdated: 2026-11-30 10:00:00\n---\n"
                . "# About us\n\nSee [the blog](/blog), [the PDF](price-list.pdf) and [mail](mailto:a@b.cz).\n\n![Team](team.jpg)\n\n"
                . "Repeated line\nRepeated line\n\n\n\n[ref]: /blog/post\n\n```\n[keep](/as-is)\n```\n");
            $site->write('site/content/pages/blog/post/page.txt', "Title: Post\nStatus: published\nPublishedAt: 2026-03-01\n---\nPost\n");
            $site->write('site/content/pages/blog/older/page.txt', "Title: Older\nStatus: published\nPublishedAt: 2025-03-01\nSummary: An older one.\n---\nOlder\n");
            $site->write('site/content/pages/blog/newer/page.txt', "Title: Newer\nStatus: published\nPublishedAt: 2026-10-01\n---\nNewer\n");
            $site->write('site/content/pages/quiet/page.txt', "Title: Quiet\nStatus: draft\n---\nQuiet\n");
            $site->write('site/content/pages/gone/page.txt', "Title: Gone\nStatus: archived\n---\nGone\n");
            $site->write('site/content/pages/team/page.txt', "Title: Team\nStatus: published\nAccess: members\n---\nTeam secret\n");
            $site->write('site/content/pages/hidden/page.txt', "Title: Hidden\nStatus: published\nSeo_noindex: true\n---\nHidden\n");
            if ($prepare !== null) {
                $prepare($site);
            }
        });
    }

    private function body(App $app, string $path, array $headers = []): string
    {
        return (string) $this->get($app, $path, $headers)->getBody();
    }

    public function testABlockSchemaEditReachesTheCachedMarkdown(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/templates/blocks/note/schema.yaml', "label: Note\nfields:\n  body: {type: markdown, label: Body}\n");
            $site->write('site/templates/blocks/note/template.twig', '<div>{{ block.body }}</div>');
            $site->write('site/content/pages/about/page.txt',
                "Title: About\nStatus: published\n---\n- type: note\n  body: |\n    ## Noted\n");
        });
        self::assertStringContainsString('## Noted', $this->body($app, '/about.md'));
        self::assertStringContainsString('## Noted', $this->body($app, '/llms-full.txt'));

        // The field's format narrows (hand edit of the schema, no cache:clear).
        $schema = 'site/templates/blocks/note/schema.yaml';
        $this->site->write($schema, "label: Note\nfields:\n  body: {type: markdown, label: Body, format: inline}\n");
        touch($this->site->dir . '/' . $schema, time() + 5);
        $app = $this->reboot(null);
        foreach (['/about.md', '/llms-full.txt'] as $path) {
            $body = $this->body($app, $path);
            self::assertStringContainsString('Noted', $body, $path);
            self::assertStringNotContainsString('# Noted', $body, $path);
        }
    }

    // ── llms.txt ─────────────────────────────────────────────────────────

    public function testLlmsTxtStructureAndInclusion(): void
    {
        $res = $this->get($this->app(), '/llms.txt');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('text/plain; charset=utf-8', $res->getHeaderLine('Content-Type'));
        self::assertSame(<<<'TXT'
            # Studio

            > Chairs and tables from Brno.

            ## Pages

            - [Home](https://example.com/index.md): Chairs and tables from Brno.
            - [About](https://example.com/about.md): Who we are.

            ## Blog

            - [Blog](https://example.com/blog.md)
            - [Newer](https://example.com/blog/newer.md)
            - [Older](https://example.com/blog/older.md): An older one.
            - [Post](https://example.com/blog/post.md)

            TXT, (string) $res->getBody());
    }

    public function testLlmsOptions(): void
    {
        $app = $this->app(['llms' => [
            'summary'     => 'Our own summary.',
            'intro'       => "# Facts\n\nWe are in [Brno](/about).\n\n## Contact\n\nhello@example.com",
            'sections'    => ['/blog' => 'Articles', '/'],
            'newestFirst' => ['/blog'],
            'links'       => 'html',
        ]]);
        self::assertSame(<<<'TXT'
            # Studio

            > Our own summary.

            ### Facts

            We are in [Brno](https://example.com/about).

            #### Contact

            hello@example.com

            ## Articles

            - [Blog](https://example.com/blog)
            - [Newer](https://example.com/blog/newer)
            - [Post](https://example.com/blog/post)
            - [Older](https://example.com/blog/older): An older one.

            ## Pages

            - [Home](https://example.com/): Chairs and tables from Brno.
            - [About](https://example.com/about): Who we are.

            TXT, $this->body($app, '/llms.txt'));
    }

    public function testLlmsCanBeTurnedOff(): void
    {
        $app = $this->app(['llms' => false, 'markdown' => false]);
        self::assertSame(404, $this->get($app, '/llms.txt')->getStatusCode());
        self::assertSame(404, $this->get($app, '/about.md')->getStatusCode());
        self::assertStringNotContainsString('text/markdown', $this->body($app, '/about'));
    }

    public function testCacheIsFlushedOnSave(): void
    {
        $app = $this->app([], null, Role::ADMIN);
        self::assertStringContainsString('[About](', $this->body($app, '/llms.txt'));
        self::assertStringContainsString('# About', $this->body($app, '/llms-full.txt'));
        $res = $this->post($app, '/admin/pages/about/update', ['title' => 'About the studio', 'slug' => 'about', 'template' => 'page'], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());

        $app = $this->reboot(null);
        self::assertStringContainsString('[About the studio](https://example.com/about.md)', $this->body($app, '/llms.txt'));
        self::assertStringContainsString('## About the studio', $this->body($app, '/llms-full.txt'));
        self::assertStringStartsWith('# About the studio', $this->body($app, '/about.md'));
    }

    public function testStagingListsNothing(): void
    {
        $app = $this->app(['indexing' => false]);
        self::assertSame("# Studio\n\n> Chairs and tables from Brno.\n", $this->body($app, '/llms.txt'));
    }

    // ── llms-full.txt ────────────────────────────────────────────────────

    public function testLlmsFullSkipsBrokenPagesAndHonoursExcludeAndLimit(): void
    {
        $prepare = function (TestSite $site) {
            $site->write('site/templates/blocks/broken/schema.yaml', "label: Broken\nfields: {}\n");
            $site->write('site/templates/blocks/broken/template.twig', '{{ include("blocks/missing.twig") }}');
            $site->write('site/templates/blocks/quote/schema.yaml', "label: Quote\nfields:\n  text: {type: textarea}\n  by: {type: text}\n");
            $site->write('site/templates/blocks/quote/template.twig', '<blockquote>{{ block.text }}</blockquote>');
            $site->write('site/templates/blocks/quote/markdown.twig', "> {{ block.text }}\n>\n> — {{ block.by }}");
            $site->write('site/content/pages/blog/post/page.txt', "Title: Post\nStatus: published\n---\n- type: broken\n");
            $site->write('site/content/pages/about/page.txt',
                "Title: About\nStatus: published\n---\n- type: text\n  body: Intro & more\n- type: quote\n  text: Less is <more>\n  by: Mies\n");
            $site->write('site/templates/article.twig', '{{ content|raw }}');
            $site->write('site/content/pages/blog/older/page.txt', "Title: Older\nTemplate: article\nStatus: published\n---\nOlder\n");
        };
        $app  = $this->app(['llms' => ['fullExclude' => ['article']]], $prepare);
        $full = $this->body($app, '/llms-full.txt');

        self::assertStringStartsWith("# Studio\n\n> Chairs and tables from Brno.\n\n## Home\n", $full);
        self::assertStringContainsString("## About\n\n- URL: https://example.com/about\n", $full);
        self::assertStringContainsString("Intro & more\n\n> Less is <more>\n>\n> — Mies", $full);
        self::assertStringNotContainsString('## Post', $full);           // broken block: skipped
        self::assertStringNotContainsString('## Older', $full);          // fullExclude
        self::assertStringContainsString('## Newer', $full);
        self::assertStringNotContainsString('Team secret', $full);
        self::assertTrue($this->log->hasWarningThatContains('llms-full.txt skipped /blog/post'));

        // The broken page's own .md answers 500, the others still work.
        self::assertSame(500, $this->get($app, '/blog/post.md')->getStatusCode());

        $app = $this->app(['llms' => ['fullLimit' => 2]], $prepare);
        self::assertSame(2, substr_count($this->body($app, '/llms-full.txt'), '- URL: '));
    }

    // ── Markdown versions ────────────────────────────────────────────────

    public function testMarkdownVersionOfAPage(): void
    {
        $app = $this->app();
        $res = $this->get($app, '/about.md');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('text/markdown; charset=utf-8', $res->getHeaderLine('Content-Type'));
        self::assertSame('<https://example.com/about>; rel="canonical"', $res->getHeaderLine('Link'));
        self::assertSame('', $res->getHeaderLine('X-Robots-Tag'));
        $md = (string) $res->getBody();

        self::assertStringStartsWith("# About\n\n> Who we are.\n\n- URL: https://example.com/about\n- Published: 2026-01-05\n- Updated: 2026-11-30\n\n## About us\n", $md);
        self::assertStringContainsString('See [the blog](https://example.com/blog), [the PDF](https://example.com/media/about/price-list.pdf) and [mail](mailto:a@b.cz).', $md);
        self::assertStringContainsString('![Team](https://example.com/media/about/team.jpg)', $md);
        self::assertStringContainsString("Repeated line\n\n[ref]: https://example.com/blog/post", $md);
        self::assertStringContainsString("```\n[keep](/as-is)\n```", $md);
        self::assertStringNotContainsString("\n\n\n", $md);

        self::assertStringStartsWith('# Home', $this->body($app, '/index.md'));
        self::assertStringContainsString('<link rel="alternate" type="text/markdown" href="https://example.com/about.md">', $this->body($app, '/about'));
    }

    public function testMarkdownFollowsTheHtmlRules(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->configure(['access' => ['redirect' => '/', 'loginPath' => '/login']]);
            $site->write('site/content/pages/about/notes.md', "# Notes file\n");
            $site->write('site/content/pages/about/page.md', "# Not a page\n");
        });
        self::assertSame(404, $this->get($app, '/nowhere.md')->getStatusCode());
        self::assertSame(404, $this->get($app, '/quiet.md')->getStatusCode());
        self::assertSame(410, $this->get($app, '/gone.md')->getStatusCode());
        self::assertSame(404, $this->get($app, '/about/page.md')->getStatusCode());  // a file, never a page
        self::assertSame(404, $this->get($app, '/admin/pages.md')->getStatusCode());

        $gated = $this->get($app, '/team.md');
        self::assertSame(302, $gated->getStatusCode());
        self::assertSame('/', $gated->getHeaderLine('Location'));

        // /media files are never shadowed by the .md route.
        $file = $this->get($app, '/media/about/notes.md');
        self::assertSame(200, $file->getStatusCode());
        self::assertSame("# Notes file\n", (string) $file->getBody());

        // A live but noindex page: served, marked noindex, not advertised.
        $hidden = $this->get($app, '/hidden.md');
        self::assertSame(200, $hidden->getStatusCode());
        self::assertSame('noindex', $hidden->getHeaderLine('X-Robots-Tag'));
        self::assertStringNotContainsString('text/markdown', $this->body($app, '/hidden'));

        // Members see members-only pages, never cached publicly.
        $member = $this->get($this->reboot(Role::EDITOR), '/team.md');
        self::assertSame(200, $member->getStatusCode());
        self::assertSame('private, no-store', $member->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('Team secret', (string) $member->getBody());
        self::assertStringNotContainsString('Team', $this->body($this->reboot(null), '/llms.txt'));
    }

    public function testAcceptNegotiation(): void
    {
        $app = $this->app();
        $md  = $this->get($app, '/about', ['Accept' => 'text/markdown, text/html;q=0.9, */*;q=0.1']);
        self::assertSame('text/markdown; charset=utf-8', $md->getHeaderLine('Content-Type'));
        self::assertSame('Accept', $md->getHeaderLine('Vary'));
        self::assertStringStartsWith('# About', (string) $md->getBody());

        $html = $this->get($app, '/about', ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
        self::assertStringContainsString('<html>', (string) $html->getBody());

        // Not a page ⇒ the usual HTML answers.
        self::assertSame(404, $this->get($app, '/nowhere', ['Accept' => 'text/markdown'])->getStatusCode());
        self::assertStringNotContainsString('# Studio', $this->body($app, '/robots.txt', ['Accept' => 'text/markdown']));
        $gated = $this->get($app, '/team', ['Accept' => 'text/markdown']);
        self::assertSame(302, $gated->getStatusCode());
    }

    public function testBlocksWithoutMarkdownTemplateAreConvertedFromHtml(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/templates/blocks/cards/schema.yaml', "label: Cards\nfields:\n  image: {type: image}\n");
            $site->write('site/templates/blocks/cards/template.twig',
                '<section><h2>Our <em>work</em></h2><script>alert(1)</script><ul><li><a href="/blog">Blog</a></li><li>Two</li></ul>'
                . '<img src="{{ block.image }}" alt="Card"><nav>skip me</nav><p>Same</p><p>Same</p></section>');
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n- type: cards\n  image: card.png\n");
        });
        $md = $this->body($app, '/about.md');
        self::assertStringContainsString("## Our *work*\n\n- [Blog](https://example.com/blog)\n- Two\n\n![Card](https://example.com/media/about/card.png)\n\nSame\n", $md);
        self::assertStringNotContainsString('alert', $md);
        self::assertStringNotContainsString('skip me', $md);
        self::assertSame(1, substr_count($md, 'Same'));
    }

    // ── Languages ────────────────────────────────────────────────────────

    private function multilingual(array $options = []): App
    {
        return $this->app($options, function (TestSite $site) {
            $site->configure(['languages' => ['cs' => ['label' => 'Čeština'], 'en' => ['label' => 'English']]]);
            $site->write('site/content/pages/page.en.txt', "Title: Home EN\nSummary: Chairs in English.\n---\nHome\n");
            $site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: published\n---\nViz [blog](/blog/post).\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About\nSlug: about-us\nSeo_description: English text.\n---\nSee [the post](/about).\n");
        });
    }

    public function testMultilingualMarkdownAndLlms(): void
    {
        $app = $this->multilingual();

        $en = $this->get($app, '/en/about-us.md');
        self::assertSame(200, $en->getStatusCode());
        $md = (string) $en->getBody();
        self::assertStringStartsWith("# About\n\n> English text.\n\n- URL: https://example.com/en/about-us\n", $md);
        self::assertStringContainsString('- Language: en', $md);
        self::assertStringContainsString('See [the post](https://example.com/en/about-us).', $md);
        self::assertStringContainsString('<link rel="alternate" type="text/markdown" href="https://example.com/en/about-us.md">', $this->body($app, '/en/about-us'));

        self::assertStringStartsWith('# About', $this->body($app, '/en/about-us', ['Accept' => 'text/markdown']));

        $folder = $this->get($app, '/en/about.md');
        self::assertSame(301, $folder->getStatusCode());
        self::assertSame('/en/about-us.md', $folder->getHeaderLine('Location'));
        self::assertSame(404, $this->get($app, '/en/blog.md')->getStatusCode());   // '404' fallback: untranslated

        $txt = $this->body($app, '/llms.txt');
        self::assertStringContainsString("## Stránky\n\n- [Home](https://example.com/index.md): Chairs and tables from Brno.\n- [O nás](https://example.com/about.md)\n", $txt);
        self::assertStringContainsString("## English\n\n### Pages\n\n- [Home EN](https://example.com/en/index.md): Chairs in English.\n- [About](https://example.com/en/about-us.md): English text.\n", $txt);
        self::assertSame(404, $this->get($app, '/en/llms.txt')->getStatusCode());
    }

    public function testPerLanguageFiles(): void
    {
        $app = $this->multilingual(['llms' => ['perLanguage' => true]]);
        $en  = $this->body($app, '/en/llms.txt');
        self::assertStringStartsWith("# Studio\n\n> Chairs in English.\n\n## Pages\n", $en);
        self::assertStringNotContainsString('O nás', $en);
        self::assertStringNotContainsString('English', $this->body($this->reboot(null), '/llms.txt'));
        self::assertStringContainsString('## About', $this->body($this->reboot(null), '/en/llms-full.txt'));
    }

    public function testIntroFieldOnTheHomePage(): void
    {
        $app = $this->app(['llms' => ['intro' => 'From the option.']], function (TestSite $site) {
            $site->write('site/content/pages/page.txt', "Title: Home\nStatus: published\nSeo_llms_intro: |\n  # Who\n\n  Furniture from [Brno](/about).\n---\nHome body\n");
        });
        $txt = $this->body($app, '/llms.txt');
        self::assertStringContainsString("### Who\n\nFurniture from [Brno](https://example.com/about).", $txt);
        self::assertStringNotContainsString('From the option', $txt);

        // The field is on the home page's form only.
        $app = $this->reboot(Role::ADMIN);
        self::assertStringContainsString('data-field="seo_llms_intro"', $this->body($app, '/admin/pages/~/edit'));
        self::assertStringNotContainsString('data-field="seo_llms_intro"', $this->body($this->reboot(Role::ADMIN), '/admin/pages/about/edit'));
    }

    public function testHomeTextAndSectionTitlesOnlyWhenPublic(): void
    {
        // A home page still in draft (and a draft section) keep their text
        // out of the public llms.txt (0.60.4).
        $app = $this->app(['llms' => ['intro' => 'From the option.']], function (TestSite $site) {
            $site->write('site/content/pages/page.txt', "Title: Home\nStatus: draft\nSeo_description: Private home words.\n"
                . "Seo_llms_intro: Private intro.\n---\nHome body\n");
            $site->write('site/content/pages/plans/page.txt', "Title: Secret plans\nStatus: draft\nCascade: false\n---\nPlans\n");
            $site->write('site/content/pages/plans/open/page.txt', "Title: Open child\nStatus: published\n---\nOpen\n");
        });
        $txt = $this->body($app, '/llms.txt');
        self::assertStringNotContainsString('Private', $txt);
        self::assertStringContainsString('From the option.', $txt);
        self::assertStringNotContainsString('Secret plans', $txt);
        self::assertStringContainsString('Open child', $txt);
    }

    public function testHtmlAnswerOfAPageVariesByAccept(): void
    {
        $app = $this->app(['markdown' => true]);
        self::assertStringContainsString('Accept', $this->get($app, '/about')->getHeaderLine('Vary'));
        self::assertStringNotContainsString('Accept', $this->get($app, '/robots.txt')->getHeaderLine('Vary'));
    }

    public function testPageTemplateMarkdown(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/templates/product.twig', '{{ content|raw }}');
            $site->write('site/templates/product.blocks.yaml', "fields:\n  price:\n    type: number\n  photo:\n    type: image\n");
            $site->write('site/templates/product.markdown.twig', "Price: {{ fields.price }} & up\n\n![Photo]({{ fields.photo }})\n\n{{ content }}");
            $site->write('site/content/pages/chair/page.txt', "Title: Chair\nTemplate: product\nStatus: published\nPrice: 120\nPhoto: chair.jpg\n---\nA [sturdy](/about) chair.\n");
        });
        $md = $this->body($app, '/chair.md');
        self::assertStringContainsString("Price: 120 & up\n\n![Photo](https://example.com/media/chair/chair.jpg)\n\nA [sturdy](https://example.com/about) chair.", $md);
    }

    public function testMarkdownSuffixIsReserved(): void
    {
        $this->boot(['seo' => ['canonicalBase' => 'https://example.com'], 'redirects' => []]);
        $c = (new \ReflectionProperty($this, 'site'))->getValue($this);
        $config = $c->config();
        $container = \Station0\Bootstrap::container($config, require dirname(__DIR__, 3) . '/config/roles.php', dirname(__DIR__, 3), \Station0\Bootstrap::plugins($config));
        $reserved = \Station0\Plugin\Redirects\Plugin::reservedPrefixes($container);
        self::assertContains('*.md', $reserved);
        self::assertContains('/llms.txt', $reserved);

        $errors = fn (array $rule): array => Rules::validate(Rules::normalize($rule), $reserved);
        self::assertNotSame([], $errors(['from' => '/old.md', 'to' => '/new']));
        self::assertNotSame([], $errors(['from' => '/docs/{path*}.md', 'to' => '/new']));
        self::assertNotSame([], $errors(['from' => '^/a/(.*)\.md$', 'type' => 'regex', 'to' => '/b/$1']));
        self::assertSame([], $errors(['from' => '/old.mdx', 'to' => '/new']));
        self::assertSame([], $errors(['from' => '/old', 'to' => '/new.md']));

        self::assertTrue(Plugins::isReserved('/a/b.MD', '*.md'));
        self::assertFalse(Plugins::isReserved('.md', '*.md'));
        self::assertTrue(Plugins::isReserved('/llms.txt', '/llms.txt'));
        self::assertFalse(Plugins::isReserved('/llms.txt2', '/llms.txt'));
    }

    public function testExactPageTarget(): void
    {
        $home  = new \Station0\Service\Page('', 'Home', '');
        $home->urlPath = '/';
        $about = new \Station0\Service\Page('about', 'About', '');
        $about->urlPath = '/about';
        self::assertTrue(Plugins::targets('page:=/', 'page', $home));
        self::assertFalse(Plugins::targets('page:=/', 'page', $about));
        self::assertTrue(Plugins::targets('page:=/about', 'page', $about));
        self::assertTrue(Plugins::targets('page:/', 'page', $about));
    }

    public function testConsoleCommand(): void
    {
        $this->app();
        $run = function (string ...$args): array {
            $root = dirname(__DIR__, 3);
            $cmd  = 'SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' ' . escapeshellarg(PHP_BINARY)
                . ' ' . escapeshellarg($root . '/bin/console') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
            exec('cd ' . escapeshellarg($root) . ' && ' . $cmd, $out, $code);
            return [$code, implode("\n", $out)];
        };
        [$code, $txt] = $run('seo:llms');
        self::assertSame(0, $code, $txt);
        self::assertStringStartsWith("# Studio\n\n> Chairs and tables from Brno.", $txt);
        [$code, $full] = $run('seo:llms', '--full');
        self::assertSame(0, $code, $full);
        self::assertStringContainsString("## About\n\n> Who we are.", $full);
    }

    // ── Units ────────────────────────────────────────────────────────────

    public function testHelpers(): void
    {
        self::assertTrue(Markdown::prefersMarkdown('text/markdown'));
        self::assertTrue(Markdown::prefersMarkdown('text/markdown, text/html'));
        self::assertFalse(Markdown::prefersMarkdown('text/html, text/markdown;q=0.5'));
        self::assertFalse(Markdown::prefersMarkdown('*/*'));
        self::assertFalse(Markdown::prefersMarkdown('text/markdown;q=0'));

        self::assertSame("### A\n\n#### B\n\n```\n# code\n```", Markdown::demote("# A\n\n## B\n\n```\n# code\n```", 3));
        self::assertSame("## A", Markdown::demote('## A', 2));
        self::assertSame("a\n\nb\n\n---\n---", Markdown::tidy("a \na\n\n\n\nb\r\n\n---\n---"));

        $link = static fn (string $u): string => 'https://x.cz' . $u;
        self::assertSame("1. One\n2. **Two**\n\n| a | b |\n| --- | --- |\n| c | d |", HtmlToMarkdown::convert('<ol><li>One</li><li><b>Two</b></li></ol><table><tr><th>a</th><th>b</th></tr><tr><td>c</td><td>d</td></tr></table>', $link));

        $o = Plugin::llms(['sections' => ['/blog/', '/docs' => 'Docs'], 'fullLimit' => '2MB']);
        self::assertSame(['/blog' => null, '/docs' => 'Docs'], $o['sections']);
        self::assertSame(2 * 1024 * 1024, $o['fullBytes']);
        self::assertNull($o['fullPages']);
        self::assertSame(10, Plugin::llms(['fullLimit' => 10])['fullPages']);
    }
}
