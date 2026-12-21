<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Seo;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\Seo\AiBots;
use Station0\Plugin\Seo\Plugin;
use Station0\Plugin\Seo\Resolver;
use Station0\Plugin\Seo\Text;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** The bundled `seo` plugin on a TestSite (head, sitemap, robots, languages). */
final class SeoAppTest extends TestCase
{
    use BootsApp;

    private const LAYOUT = '<html><head>{{ head_tags() }}{% if not ((seo.title ?? false) and page is defined and page and (status ?? 200) == 200) %}<title>own</title>{% endif %}</head><body>{{ content|raw }}</body></html>';

    private function app(array $options = [], ?\Closure $prepare = null, ?int $role = null): App
    {
        $options += ['canonicalBase' => 'https://example.com', 'siteName' => 'Studio'];
        return $this->boot(['seo' => $options], $role, self::LAYOUT, function (TestSite $site) use ($prepare) {
            $site->write('site/templates/404.twig', '<head>{{ head_tags() }}{% if not ((seo.title ?? false) and page is defined and page and (status ?? 200) == 200) %}<title>own</title>{% endif %}</head>gone');
            if ($prepare !== null) {
                $prepare($site);
            }
        });
    }

    private function html(App $app, string $path): string
    {
        return (string) $this->get($app, $path)->getBody();
    }

    private static function png(string $file, int $w, int $h): void
    {
        $img = imagecreatetruecolor($w, $h);
        imagepng($img, $file);
    }

    // ── Head ─────────────────────────────────────────────────────────────

    public function testHeadTagsOfAPage(): void
    {
        $app = $this->app(['twitter' => 'studio'], function (TestSite $site) {
            $site->write('site/content/pages/about/page.txt',
                "Title: About\nMetatitle: About us\nStatus: published\nSeo_description: We make **chairs** & tables.\n---\nAbout body\n");
        });
        $html = $this->html($app, '/about');

        self::assertStringContainsString('<title>About us · Studio</title>', $html);
        self::assertStringNotContainsString('<title>own</title>', $html);
        self::assertStringContainsString('<meta name="description" content="We make chairs &amp; tables.">', $html);
        self::assertStringContainsString('<meta name="robots" content="index, follow, max-image-preview:large">', $html);
        self::assertStringContainsString('<link rel="canonical" href="https://example.com/about">', $html);
        self::assertStringContainsString('<meta property="og:type" content="website">', $html);
        self::assertStringContainsString('<meta property="og:site_name" content="Studio">', $html);
        self::assertStringContainsString('<meta property="og:title" content="About us">', $html);
        self::assertStringContainsString('<meta property="og:url" content="https://example.com/about">', $html);
        self::assertStringContainsString('<meta name="twitter:card" content="summary">', $html);
        self::assertStringContainsString('<meta name="twitter:site" content="@studio">', $html);
        self::assertStringNotContainsString('hreflang', $html);
    }

    public function testDescriptionFallsBackToTheTextAndShareImageIsCropped(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD needed');
        }
        $app = $this->app([], function (TestSite $site) {
            self::png($site->dir . '/site/content/pages/about/hero.png', 1600, 900);
            $site->write('site/content/pages/about/page.txt',
                "Title: About\nStatus: published\nSeo_image: hero.png\n---\n# Heading\n\nFirst paragraph of the page.\n");
        });
        $html = $this->html($app, '/about');

        self::assertStringContainsString('<meta name="description" content="First paragraph of the page.">', $html);
        self::assertMatchesRegularExpression('#<meta property="og:image" content="https://example.com/thumb/1200x630-c/[a-f0-9]{12}/about/hero.png">#', $html);
        self::assertStringContainsString('<meta property="og:image:type" content="image/png">', $html);
        self::assertStringContainsString('<meta property="og:image:width" content="1200">', $html);
        self::assertStringContainsString('<meta property="og:image:height" content="630">', $html);
        self::assertStringContainsString('<meta property="og:image:alt" content="About">', $html);
        self::assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);
    }

    public function testWebpShareImagesAreSkipped(): void
    {
        if (!function_exists('imagewebp')) {
            self::markTestSkipped('GD WebP needed');
        }
        $app = $this->app(['image' => '/assets/og.jpg'], function (TestSite $site) {
            imagewebp(imagecreatetruecolor(1600, 900), $site->dir . '/site/content/pages/about/hero.webp');
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\nSeo_image: hero.webp\n---\nx\n");
        });
        self::assertStringContainsString('<meta property="og:image" content="https://example.com/assets/og.jpg">', $this->html($app, '/about'));
    }

    public function testVariantAndPaginatedRequests(): void
    {
        $app = $this->app();

        $variant = $this->html($app, '/about?utm_source=x&sort=new');
        self::assertStringContainsString('<meta name="robots" content="noindex, follow">', $variant);
        self::assertStringContainsString('<link rel="canonical" href="https://example.com/about">', $variant);

        $paged = $this->html($app, '/blog?page=2');
        self::assertStringContainsString('<meta name="robots" content="index, follow, max-image-preview:large">', $paged);
        self::assertStringContainsString('<link rel="canonical" href="https://example.com/blog?page=2">', $paged);
    }

    public function testErrorPagesAreNoindexOnly(): void
    {
        $res = $this->get($this->app(), '/nowhere');
        self::assertSame(404, $res->getStatusCode());
        self::assertSame('<head><meta name="robots" content="noindex"><title>own</title></head>gone', (string) $res->getBody());
    }

    public function testVerificationOnTheHomePageAndTitleRaw(): void
    {
        $app = $this->app([
            'verification' => ['google' => 'abc123', 'seznam' => '<meta name="seznam-wmt" content="XyZ" />'],
            'titleHome'    => '{site} – {title}',
        ]);
        $home = $this->html($app, '/');
        self::assertStringContainsString('<title>Studio – Home</title>', $home);
        self::assertStringContainsString('<meta name="google-site-verification" content="abc123">', $home);
        self::assertStringContainsString('<meta name="seznam-wmt" content="XyZ">', $home);
        self::assertStringNotContainsString('verification', $this->html($app, '/about'));
    }

    // ── Indexability: head + sitemap agree ───────────────────────────────

    public function testNoindexDraftsMembersAndSubtrees(): void
    {
        $app = $this->app(['noindexTemplates' => ['quiet']], function (TestSite $site) {
            $site->write('site/content/pages/blog/page.txt',
                "Title: Blog\nStatus: published\nSeo_noindex: true\nSeo_subtree: true\n---\nBlog\n");
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\nListing: unlisted\nUpdated: 2026-11-30 10:00:00\n---\nAbout\n");
            $site->write('site/content/pages/quiet/page.txt', "Title: Quiet\nStatus: draft\n---\nQuiet\n");
            $site->write('site/content/pages/team/page.txt', "Title: Team\nStatus: published\nAccess: members\n---\nTeam\n");
            $site->write('site/templates/quiet.twig', 'q');
        });

        self::assertStringContainsString('content="noindex, follow"', $this->html($app, '/blog/post'));

        $sitemap = $this->get($app, '/sitemap.xml');
        self::assertSame('application/xml; charset=utf-8', $sitemap->getHeaderLine('Content-Type'));
        $xml = (string) $sitemap->getBody();
        self::assertStringContainsString('<loc>https://example.com/</loc>', $xml);
        self::assertStringContainsString("<loc>https://example.com/about</loc>\n    <lastmod>", $xml);
        self::assertStringContainsString(date('c', strtotime('2026-11-30 10:00:00')), $xml);
        foreach (['/blog<', '/blog/post', '/quiet', '/team'] as $missing) {
            self::assertStringNotContainsString('example.com' . $missing, $xml);
        }
        self::assertStringNotContainsString('xhtml', $xml);
    }

    public function testUnlistedPagesCanBeExcluded(): void
    {
        $app = $this->app(['unlistedIndex' => false], function (TestSite $site) {
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\nListing: unlisted\n---\nAbout\n");
        });
        self::assertStringContainsString('content="noindex, follow"', $this->html($app, '/about'));
        self::assertStringNotContainsString('/about<', $this->html($this->reboot(null), '/sitemap.xml'));
    }

    public function testSitemapShortcutAndReservedPaths(): void
    {
        $app = $this->boot(['seo' => [], 'redirects' => []]);
        $res = $this->get($app, '/sitemap');
        self::assertSame(301, $res->getStatusCode());
        self::assertSame('/sitemap.xml', $res->getHeaderLine('Location'));
        self::assertTrue($this->log->hasRecords('error') === false);
    }

    // ── robots.txt, AI policy, staging ───────────────────────────────────

    public function testRobotsTxtWithAiPolicy(): void
    {
        $app = $this->app(['ai' => ['training' => false, 'agents' => ['CCBot' => 'allow', 'FooBot' => 'block']]], function (TestSite $site) {
            $site->configure(['access' => ['loginPath' => '/login']]);
        });
        $txt = $this->html($app, '/robots.txt');

        self::assertStringStartsWith("User-agent: *\nDisallow: /admin/\nDisallow: /login\nContent-Signal: search=yes, ai-input=yes, ai-train=no\nAllow: /\n", $txt);
        self::assertStringContainsString("User-agent: GPTBot\nDisallow: /", $txt);
        self::assertStringContainsString("User-agent: FooBot\nDisallow: /", $txt);
        self::assertStringNotContainsString('CCBot', $txt);
        self::assertStringNotContainsString('OAI-SearchBot', $txt);
        self::assertStringEndsWith("Sitemap: https://example.com/sitemap.xml\n", $txt);

        self::assertStringContainsString('<meta name="tdm-reservation" content="1">', $this->html($app, '/about'));
        $tdm = $this->get($app, '/.well-known/tdmrep.json');
        self::assertSame(200, $tdm->getStatusCode());
        self::assertSame([['location' => '/*', 'tdm-reservation' => 1]], json_decode((string) $tdm->getBody(), true));
    }

    public function testDefaultPolicyBlocksNothing(): void
    {
        $app = $this->app();
        $txt = $this->html($app, '/robots.txt');
        self::assertStringNotContainsString('GPTBot', $txt);
        self::assertStringContainsString('ai-train=yes', $txt);
        self::assertSame(404, $this->get($app, '/.well-known/tdmrep.json')->getStatusCode());
    }

    public function testStagingClosesEverything(): void
    {
        $app = $this->app(['indexing' => false]);
        $robots = $this->get($app, '/robots.txt');
        self::assertSame("User-agent: *\nDisallow: /\n", (string) $robots->getBody());
        self::assertSame('noindex, nofollow', $robots->getHeaderLine('X-Robots-Tag'));

        $page = $this->get($app, '/about');
        self::assertSame('noindex, nofollow', $page->getHeaderLine('X-Robots-Tag'));
        self::assertStringContainsString('content="noindex, follow"', (string) $page->getBody());
        self::assertStringNotContainsString('<loc>', $this->html($app, '/sitemap.xml'));
    }

    public function testMembersOnlySiteDisallowsAll(): void
    {
        $app = $this->app([], fn (TestSite $s) => $s->configure(['access' => ['mode' => 'members', 'public' => ['/']]]));
        self::assertSame("User-agent: *\nDisallow: /\n", $this->html($app, '/robots.txt'));
    }

    // ── Languages ────────────────────────────────────────────────────────

    public function testMultilingualAlternatesLocaleAndSitemap(): void
    {
        $app = $this->app(['image' => ''], function (TestSite $site) {
            $site->configure([
                'languages'        => ['cs' => ['locale' => 'cs_CZ'], 'en' => ['locale' => 'en-gb']],
                'languageFallback' => 'content',
            ]);
            $site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: published\nSeo_description: Česky\n---\nO nás\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About\nSlug: about-us\nSeo_description: English\n---\nAbout\n");
        });

        $en = $this->html($app, '/en/about-us');
        self::assertStringContainsString('<link rel="canonical" href="https://example.com/en/about-us">', $en);
        self::assertStringContainsString('<link rel="alternate" hreflang="cs" href="https://example.com/about">', $en);
        self::assertStringContainsString('<link rel="alternate" hreflang="en" href="https://example.com/en/about-us">', $en);
        self::assertStringContainsString('<link rel="alternate" hreflang="x-default" href="https://example.com/about">', $en);
        self::assertStringContainsString('<meta property="og:locale" content="en_GB">', $en);
        self::assertStringContainsString('<meta property="og:locale:alternate" content="cs_CZ">', $en);
        self::assertStringContainsString('content="English"', $en);

        // No alternates on a variant URL.
        self::assertStringNotContainsString('hreflang', $this->html($app, '/en/about-us?utm_source=x'));

        // Untranslated page served with the default text: noindex, canonical to the default.
        $quiet = $this->html($app, '/en/quiet');
        self::assertStringContainsString('content="noindex, follow"', $quiet);
        self::assertStringContainsString('<link rel="canonical" href="https://example.com/quiet">', $quiet);

        $xml = $this->html($this->reboot(null), '/sitemap.xml');
        self::assertStringContainsString('xmlns:xhtml="http://www.w3.org/1999/xhtml"', $xml);
        self::assertStringContainsString('<loc>https://example.com/en/about-us</loc>', $xml);
        self::assertStringContainsString('<xhtml:link rel="alternate" hreflang="en" href="https://example.com/en/about-us"/>', $xml);
        self::assertStringContainsString('<xhtml:link rel="alternate" hreflang="x-default" href="https://example.com/about"/>', $xml);
        self::assertStringNotContainsString('/en/quiet', $xml);
    }

    public function testSitemapListsALiveTranslationOfADraftDefault(): void
    {
        $app = $this->app(['image' => ''], function (TestSite $site) {
            $site->configure(['languages' => ['cs' => [], 'en' => [], 'de' => []]]);
            $site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: draft\n---\nO nás\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About\nStatus: published\nSlug: about-us\n---\nAbout\n");
            $site->write('site/content/pages/quiet/page.txt', "Title: Ticho\nStatus: draft\n---\nTicho\n");
        });
        self::assertSame(200, $this->get($app, '/en/about-us')->getStatusCode());

        $xml = simplexml_load_string($this->html($this->reboot(null), '/sitemap.xml'));
        $urls = [];
        foreach ($xml->url as $url) {
            $urls[(string) $url->loc] = count($url->children('http://www.w3.org/1999/xhtml')->link);
        }
        self::assertArrayHasKey('https://example.com/en/about-us', $urls);
        self::assertSame(0, $urls['https://example.com/en/about-us'], 'no hreflang pair to the draft');
        self::assertArrayNotHasKey('https://example.com/about', $urls);
        self::assertArrayNotHasKey('https://example.com/quiet', $urls);
    }

    // ── Admin ────────────────────────────────────────────────────────────

    public function testPageFormSectionsByRole(): void
    {
        $app  = $this->app([], null, Role::ADMIN);
        $html = $this->html($app, '/admin/pages/about/edit');
        self::assertStringContainsString('<legend>Search &amp; sharing</legend>', $html);
        self::assertStringContainsString('data-field="seo_description"', $html);
        self::assertStringContainsString('data-field="seo_canonical"', $html);

        $editor = $this->html($this->reboot(Role::EDITOR), '/admin/pages/about/edit');
        self::assertStringContainsString('data-field="seo_description"', $editor);
        self::assertStringNotContainsString('data-field="seo_canonical"', $editor);
    }

    // ── Units ────────────────────────────────────────────────────────────

    public function testHelpers(): void
    {
        self::assertSame(['google-site-verification' => 'a1', 'msvalidate.01' => 'B2', 'custom-name' => 'c3'], Plugin::verification([
            'google' => ' a1 ', 'bing' => '<meta name="msvalidate.01" content="B2" />', 'other' => '<meta name="custom-name" content="c3">', 'bad' => '<meta>',
        ]));
        self::assertSame('pt-BR', Resolver::hreflang('pt-br'));
        self::assertSame('cs_CZ', Resolver::ogLocale('cs-cz'));
        self::assertSame('Hello world and more…', Text::plain('<p>Hello <b>world</b></p> and more text here', 21));
        self::assertSame('Built on Twig 3. Every page', Text::plain("Built on **Twig 3.** Every page"));
        self::assertSame('Intro One Two', Text::plain("## Intro\n\n- One\n2. Two"));
        self::assertSame(['ClaudeBot'], array_values(array_diff(AiBots::blocked(false, true, ['GPTBot' => 'allow']), array_diff(AiBots::TRAINING, ['ClaudeBot']))));
        self::assertNotContains('GPTBot', AiBots::blocked(false, true, ['GPTBot' => 'allow']));
    }
}
