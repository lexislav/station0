<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Seo;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\Seo\Plugin;
use Station0\Plugin\Seo\Resolver;
use Station0\Plugin\Seo\Schema;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\Fixtures\SchemaPlugin;
use Station0\Tests\Plugin\TestSite;

/** The `seo` plugin's structured data: one JSON-LD @graph per indexable page. */
final class SeoSchemaAppTest extends TestCase
{
    use BootsApp;

    private const LAYOUT = '<html><head>{{ head_tags() }}</head><body>{{ content|raw }}</body></html>';

    private function app(array $options = [], ?\Closure $prepare = null, ?int $role = null, array $plugins = []): App
    {
        $options += ['canonicalBase' => 'https://example.com', 'siteName' => 'Studio', 'locale' => 'cs_CZ'];
        return $this->boot(['seo' => $options] + $plugins, $role, self::LAYOUT, function (TestSite $site) use ($prepare) {
            $site->write('site/templates/404.twig', '<head>{{ head_tags() }}</head>gone');
            if ($prepare !== null) {
                $prepare($site);
            }
        });
    }

    private function html(App $app, string $path): string
    {
        return (string) $this->get($app, $path)->getBody();
    }

    /**
     * The page's graph, keyed by @id (nodes without one by `#n`); asserts one
     * script, valid JSON and the required properties of every node.
     *
     * @return array<string, array<string, mixed>>
     */
    private function graph(string $html): array
    {
        self::assertSame(1, preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m), 'one JSON-LD script');
        $doc = json_decode($m[1][0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://schema.org', $doc['@context']);
        $out = [];
        foreach ($doc['@graph'] as $i => $node) {
            self::assertRequired($node);
            $out[$node['@id'] ?? '#' . $i] = $node;
        }
        return $out;
    }

    private static function assertNoGraph(string $html): void
    {
        self::assertStringNotContainsString('application/ld+json', $html);
    }

    /** The properties each emitted type needs (schema.org / Google rich results). */
    private static function assertRequired(array $node): void
    {
        $types = (array) $node['@type'];
        $need  = static function (string ...$keys) use ($node, $types): void {
            foreach ($keys as $key) {
                $value = $node;
                foreach (explode('.', $key) as $part) {
                    $value = $value[$part] ?? null;
                }
                self::assertNotEmpty($value, implode('/', $types) . " needs {$key}");
            }
        };
        foreach ($types as $type) {
            match (true) {
                $type === 'WebSite'                                          => $need('@id', 'url', 'name'),
                in_array($type, ['Organization', 'Restaurant', 'LocalBusiness'], true) => $need('@id', 'name', 'url'),
                $type === 'Person'                                           => $need('name'),
                in_array($type, Resolver::WEBPAGE_TYPES, true)               => $need('@id', 'url', 'name', 'isPartOf.@id'),
                $type === 'BreadcrumbList'                                   => $need('@id', 'itemListElement'),
                in_array($type, Resolver::ARTICLE_TYPES, true)               => $need('@id', 'headline', 'datePublished', 'dateModified', 'author.name', 'publisher.@id', 'mainEntityOfPage.@id'),
                $type === 'Product'                                          => $need('@id', 'name', 'offers.price', 'offers.priceCurrency'),
                $type === 'Event'                                            => $need('name', 'startDate', 'location.name'),
                default                                                      => null,
            };
        }
        if (in_array('FAQPage', $types, true)) {
            $need('mainEntity');
            foreach ($node['mainEntity'] as $q) {
                self::assertSame('Question', $q['@type']);
                self::assertNotEmpty($q['name']);
                self::assertNotEmpty($q['acceptedAnswer']['text']);
            }
        }
        foreach ($node['itemListElement'] ?? [] as $i => $item) {
            self::assertSame(['@type' => 'ListItem', 'position' => $i + 1] + $item, $item);
            self::assertNotEmpty($item['name']);
            self::assertStringStartsWith('https://example.com/', $item['item']);
        }
    }

    // ── Site + page ──────────────────────────────────────────────────────

    public function testGraphOfAPage(): void
    {
        $app = $this->app([
            'organization' => ['logo' => '/assets/logo.png', 'email' => 'hi@example.com', 'legalName' => 'Studio s.r.o.'],
            'social'       => ['https://mastodon.social/@studio', 'https://github.com/studio', 'not a url'],
            'searchUrl'    => '/search?q={query}',
            'description'  => ['cs' => 'Výchozí popis'],
        ], function (TestSite $site) {
            $site->write('site/content/pages/about/page.txt',
                "Title: About\nMetatitle: About us\nStatus: published\nSeo_description: We make chairs.\n---\nAbout body\n");
        });
        $html  = $this->html($app, '/about');
        $graph = $this->graph($html);

        self::assertSame(['https://example.com/#website', 'https://example.com/#organization',
            'https://example.com/about#webpage', 'https://example.com/about#breadcrumb'], array_keys($graph));

        $site = $graph['https://example.com/#website'];
        self::assertSame('https://example.com/', $site['url']);
        self::assertSame('Studio', $site['name']);
        self::assertSame('Výchozí popis', $site['description']);
        self::assertSame('cs-CZ', $site['inLanguage']);
        self::assertSame(['@id' => 'https://example.com/#organization'], $site['publisher']);
        self::assertSame('https://example.com/search?q={search_term_string}', $site['potentialAction']['target']['urlTemplate']);

        $org = $graph['https://example.com/#organization'];
        self::assertSame('Organization', $org['@type']);
        self::assertSame('Studio', $org['name']);
        self::assertSame('Studio s.r.o.', $org['legalName']);
        self::assertSame('https://example.com/assets/logo.png', $org['logo']['url']);
        self::assertSame('hi@example.com', $org['email']);
        self::assertSame(['https://mastodon.social/@studio', 'https://github.com/studio'], $org['sameAs']);

        $page = $graph['https://example.com/about#webpage'];
        self::assertSame('WebPage', $page['@type']);
        self::assertSame('https://example.com/about', $page['url']);
        self::assertSame('About us', $page['name']);
        self::assertSame('We make chairs.', $page['description']);
        self::assertSame('cs-CZ', $page['inLanguage']);
        self::assertSame(['@id' => 'https://example.com/#website'], $page['isPartOf']);
        self::assertSame(['@id' => 'https://example.com/about#breadcrumb'], $page['breadcrumb']);

        self::assertSame([
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => 'https://example.com/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'About us', 'item' => 'https://example.com/about'],
        ], $graph['https://example.com/about#breadcrumb']['itemListElement']);

        self::assertStringContainsString('<link rel="me" href="https://mastodon.social/@studio">', $html);
        self::assertStringContainsString('<link rel="me" href="https://github.com/studio">', $html);
        self::assertStringNotContainsString('not a url', $html);
    }

    public function testHomePageAndAutoDescription(): void
    {
        $app  = $this->app(['organization' => false]);
        $home = $this->graph($this->html($app, '/'));
        self::assertSame(['https://example.com/#website', 'https://example.com/#webpage'], array_keys($home));
        self::assertArrayNotHasKey('publisher', $home['https://example.com/#website']);
        self::assertArrayNotHasKey('breadcrumb', $home['https://example.com/#webpage']);

        // The start of the text is a meta description, but not the page's own.
        $quiet = $this->graph($this->html($this->reboot(null), '/quiet'));
        self::assertArrayNotHasKey('description', $quiet['https://example.com/quiet#webpage']);
    }

    public function testPublisherTypes(): void
    {
        $app = $this->app(['organization' => [
            'type'         => 'Restaurant',
            'name'         => ['cs' => 'U Studia', 'en' => 'Studio Diner'],
            'image'        => '/assets/front.jpg',
            'telephone'    => '+420 123 456 789',
            'address'      => ['streetAddress' => 'Dlouhá 1', 'addressLocality' => 'Praha', 'postalCode' => '110 00', 'addressCountry' => 'CZ'],
            'geo'          => ['latitude' => 50.09, 'longitude' => 14.42],
            'openingHours' => ['Mo-Fr 11:00-22:00'],
            'priceRange'   => '$$',
        ]]);
        $org = $this->graph($this->html($app, '/'))['https://example.com/#organization'];
        self::assertSame('Restaurant', $org['@type']);
        self::assertSame('U Studia', $org['name']);
        self::assertSame('PostalAddress', $org['address']['@type']);
        self::assertSame('Praha', $org['address']['addressLocality']);
        self::assertSame(['@type' => 'GeoCoordinates', 'latitude' => 50.09, 'longitude' => 14.42], $org['geo']);
        self::assertSame(['Mo-Fr 11:00-22:00'], $org['openingHours']);
        self::assertSame('https://example.com/assets/front.jpg', $org['image']['url']);

        $app    = $this->app(['organization' => ['type' => 'Person', 'name' => 'Jana Nováková', 'logo' => '/assets/me.jpg', 'jobTitle' => 'Designer']]);
        $graph  = $this->graph($this->html($app, '/'));
        $person = $graph['https://example.com/#person'];
        self::assertSame('Person', $person['@type']);
        self::assertSame('https://example.com/assets/me.jpg', $person['image']['url']);
        self::assertArrayNotHasKey('logo', $person);
        self::assertSame(['@id' => 'https://example.com/#person'], $graph['https://example.com/#website']['publisher']);
    }

    // ── When there is no graph ───────────────────────────────────────────

    public function testNoGraphOnNoindexPreviewErrorAndVariantPages(): void
    {
        $app = $this->app(['social' => ['https://github.com/studio']], function (TestSite $site) {
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\nSeo_noindex: true\n---\nAbout\n");
            $site->write('site/content/pages/quiet/page.txt', "Title: Quiet\nStatus: draft\n---\nQuiet\n");
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: published\nSeo_canonical: /about\n---\nBlog\n");
        }, Role::ADMIN);

        self::assertNoGraph($this->html($app, '/about'));
        $preview = $this->html($app, '/quiet');
        self::assertStringContainsString('noindex, nofollow', $preview);
        self::assertNoGraph($preview);
        self::assertStringNotContainsString('rel="me"', $preview);
        self::assertNoGraph($this->html($app, '/blog'));            // canonical elsewhere
        self::assertNoGraph($this->html($app, '/nowhere'));
        self::assertNoGraph($this->html($app, '/blog/post?utm_source=x'));
        $this->graph($this->html($app, '/blog/post'));

        self::assertNoGraph($this->html($this->app(['jsonld' => false]), '/about'));
        self::assertNoGraph($this->html($this->app(['indexing' => false]), '/about'));
    }

    // ── Breadcrumbs ──────────────────────────────────────────────────────

    public function testBreadcrumbsSkipHiddenAncestors(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nMetatitle: Our blog\nStatus: published\n---\nBlog\n");
            $site->write('site/content/pages/blog/post/page.txt', "Title: Post\nStatus: published\n---\nPost\n");
            $site->write('site/content/pages/blog/post/deep/page.txt', "Title: Deep\nStatus: published\n---\nDeep\n");
        });
        $crumbs = fn (string $path) => array_column($this->graph($this->html($this->reboot(null), $path))['https://example.com' . $path . '#breadcrumb']['itemListElement'], 'name');
        self::assertSame(['Home', 'Our blog', 'Post', 'Deep'], $crumbs('/blog/post/deep'));

        // A noindex ancestor (without "apply to subpages") drops out of the trail.
        $this->site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: published\nSeo_noindex: true\n---\nBlog\n");
        self::assertSame(['Home', 'Post', 'Deep'], $crumbs('/blog/post/deep'));
    }

    // ── Template mapping ─────────────────────────────────────────────────

    public function testArticleWithAuthorFromACollection(): void
    {
        $app = $this->app(['schema' => ['article' => ['type' => 'BlogPosting', 'author' => 'writer']]], function (TestSite $site) {
            $site->write('site/templates/article.twig', self::LAYOUT);
            $site->write('site/templates/article.blocks.yaml',
                "fields:\n  writer:\n    type: select\n    label: Author\n    options_from: collection:authors\n");
            $site->write('site/content/collections/authors/jane/item.txt',
                "Title: Jane Doe\nStatus: published\nUrl: /about\nSame_as:\n  - https://github.com/jane\nJob_title: Editor\n---\n");
            $site->write('site/content/pages/blog/hello/article.txt',
                "Title: Hello world\nStatus: published\nPublishedAt: 2026-11-01\nUpdated: 2026-11-20 10:00:00\nWriter: jane\nSummary: First post.\n---\nHello\n");
        });
        $graph = $this->graph($this->html($app, '/blog/hello'));
        $post  = $graph['https://example.com/blog/hello#main'];

        self::assertSame('BlogPosting', $post['@type']);
        self::assertSame('Hello world', $post['headline']);
        self::assertSame('First post.', $post['description']);
        self::assertSame(date('c', strtotime('2026-11-01')), $post['datePublished']);
        self::assertSame(date('c', strtotime('2026-11-20 10:00:00')), $post['dateModified']);
        self::assertSame(['@id' => 'https://example.com/blog/hello#webpage'], $post['mainEntityOfPage']);
        self::assertSame(['@id' => 'https://example.com/#organization'], $post['publisher']);
        self::assertSame([
            '@type'    => 'Person',
            '@id'      => 'https://example.com/#person-authors-jane',
            'name'     => 'Jane Doe',
            'url'      => 'https://example.com/about',
            'jobTitle' => 'Editor',
            'sameAs'   => ['https://github.com/jane'],
        ], $post['author']);
        self::assertSame('WebPage', $graph['https://example.com/blog/hello#webpage']['@type']);
    }

    public function testArticleTemplatesDefaultToArticleWithAuthorFrontMatter(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/templates/article.twig', self::LAYOUT);
            $site->write('site/content/pages/blog/hello/article.txt',
                "Title: Hello\nStatus: published\nPublishedAt: 2026-11-01\nAuthor: Petr Novák\n---\nHello\n");
        });
        $post = $this->graph($this->html($app, '/blog/hello'))['https://example.com/blog/hello#main'];
        self::assertSame('Article', $post['@type']);
        self::assertSame(['@type' => 'Person', 'name' => 'Petr Novák'], $post['author']);
        // No Updated: the file's modification time, never "now".
        self::assertSame(date('c', filemtime($this->site->dir . '/site/content/pages/blog/hello/article.txt')), $post['dateModified']);
    }

    public function testProductAndEventFieldMapping(): void
    {
        $app = $this->app(['schema' => [
            'product' => ['type' => 'Product', 'map' => ['offers.price' => 'price', 'offers.priceCurrency' => 'EUR', 'sku' => 'code']],
            'event'   => ['type' => 'Event', 'map' => ['startDate' => 'date', 'location.name' => 'venue', 'eventStatus' => 'https://schema.org/EventScheduled']],
            'contact' => 'ContactPage',
        ]], function (TestSite $site) {
            foreach (['product', 'event', 'contact'] as $t) {
                $site->write("site/templates/{$t}.twig", self::LAYOUT);
            }
            $site->write('site/templates/product.blocks.yaml', "fields:\n  price:\n    type: number\n    label: Price\n  code:\n    type: text\n    label: SKU\n");
            $site->write('site/content/pages/chair/product.txt', "Title: Chair\nStatus: published\nPrice: 149.5\nCode: CH-1\n---\nA chair\n");
            $site->write('site/content/pages/concert/event.txt', "Title: Concert\nStatus: published\nDate: 2026-12-24 19:00\nVenue: Hall\n---\nMusic\n");
            $site->write('site/content/pages/contact/contact.txt', "Title: Contact\nStatus: published\n---\nWrite us\n");
        });

        $product = $this->graph($this->html($app, '/chair'))['https://example.com/chair#main'];
        self::assertSame('Product', $product['@type']);
        self::assertSame('Chair', $product['name']);
        self::assertSame('CH-1', $product['sku']);
        self::assertSame(['@type' => 'Offer', 'price' => 149.5, 'priceCurrency' => 'EUR'], $product['offers']);

        $event = $this->graph($this->html($this->reboot(null), '/concert'))['https://example.com/concert#main'];
        self::assertSame(date('c', strtotime('2026-12-24 19:00')), $event['startDate']);
        self::assertSame(['@type' => 'Place', 'name' => 'Hall'], $event['location']);
        self::assertSame('https://schema.org/EventScheduled', $event['eventStatus']);

        $contact = $this->graph($this->html($this->reboot(null), '/contact'));
        self::assertSame('ContactPage', $contact['https://example.com/contact#webpage']['@type']);
        self::assertArrayNotHasKey('https://example.com/contact#main', $contact);
    }

    public function testStreamsAreCollectionPagesAndFaqBlocks(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: published\nAllowedChildTemplates: page\n---\nBlog\n");
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n"
                . "- type: text\n  body: Intro\n"
                . "- type: faq\n  items:\n    - question: Do you ship?\n      answer: Yes, **worldwide**.\n    - question: ''\n      answer: skipped\n");
        });
        self::assertSame('CollectionPage', $this->graph($this->html($app, '/blog'))['https://example.com/blog#webpage']['@type']);

        $about = $this->graph($this->html($this->reboot(null), '/about'))['https://example.com/about#webpage'];
        self::assertSame('FAQPage', $about['@type']);
        self::assertSame([[
            '@type' => 'Question', 'name' => 'Do you ship?',
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Yes, worldwide.'],
        ]], $about['mainEntity']);
    }

    public function testFaqAnswersAreRenderedMarkdownAsPlainText(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n"
                . "- type: faq\n  items:\n    - question: How?\n      answer: |\n"
                . "        Turn off *AI training* in **Settings →\n"
                . "        Plugins → seo** (or `ai.training: false`).\n"
                . "\n"
                . "        Keep \\*literal* stars and snake_case_names.\n");
        });
        $about = $this->graph($this->html($app, '/about'))['https://example.com/about#webpage'];
        self::assertSame(
            'Turn off AI training in Settings → Plugins → seo (or ai.training: false). Keep *literal* stars and snake_case_names.',
            $about['mainEntity'][0]['acceptedAnswer']['text'],
        );
    }

    // ── Languages ────────────────────────────────────────────────────────

    public function testMultilingualIdsAndTranslationLinks(): void
    {
        $app = $this->app(['workTranslation' => true, 'organization' => ['name' => ['cs' => 'Studio CZ', 'en' => 'Studio EN']]], function (TestSite $site) {
            $site->configure(['languages' => ['cs' => ['locale' => 'cs_CZ'], 'en' => ['locale' => 'en-gb']]]);
            $site->write('site/content/pages/page.en.txt', "Title: Home EN\n---\nHome\n");
            $site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: published\n---\nO nás\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About\nSlug: about-us\n---\nAbout\n");
        });
        $en = $this->graph($this->html($app, '/en/about-us'));
        $page = $en['https://example.com/en/about-us#webpage'];
        self::assertSame('en', $page['inLanguage']);
        self::assertSame(['@id' => 'https://example.com/about#webpage'], $page['translationOfWork']);
        self::assertSame(['cs', 'en'], $en['https://example.com/#website']['inLanguage']);
        self::assertSame('Studio EN', $en['https://example.com/#organization']['name']);
        self::assertSame(['Home EN', 'About'], array_column($en['https://example.com/en/about-us#breadcrumb']['itemListElement'], 'name'));
        self::assertStringStartsWith('https://example.com/en', $en['https://example.com/en/about-us#breadcrumb']['itemListElement'][0]['item']);

        $cs = $this->graph($this->html($this->reboot(null), '/about'))['https://example.com/about#webpage'];
        self::assertSame('cs', $cs['inLanguage']);
        self::assertSame([['@id' => 'https://example.com/en/about-us#webpage']], $cs['workTranslation']);
    }

    // ── Escape hatches ───────────────────────────────────────────────────

    public function testSeoJsonldIsMergedAndValidated(): void
    {
        $json = '{"@context": "https://schema.org", "@graph": ['
            . '{"@id": "#webpage", "@type": "AboutPage", "about": {"@id": "/#organization"}},'
            . '{"@type": "Event", "@id": "#launch", "name": "Launch", "startDate": "2026-12-24", "location": {"@type": "Place", "name": "Online"}}]}';
        $app = $this->app([], function (TestSite $site) use ($json) {
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\nSeo_jsonld: " . $json . "\n---\nAbout\n");
            $site->write('site/content/pages/quiet/page.txt', "Title: Quiet\nStatus: published\nSeo_jsonld: '{\"name\": oops'\n---\nQuiet\n");
        });
        $graph = $this->graph($this->html($app, '/about'));
        $page  = $graph['https://example.com/about#webpage'];
        self::assertSame('AboutPage', $page['@type']);
        self::assertSame(['@id' => 'https://example.com/#organization'], $page['about']);
        self::assertSame('About', $page['name']);                                     // built-in properties stay
        self::assertSame('Launch', $graph['https://example.com/about#launch']['name']);

        // Invalid JSON is ignored on the site and flagged in the admin tree.
        self::assertCount(4, $this->graph($this->html($this->reboot(null), '/quiet')));
        self::assertStringContainsString('JSON-LD ✕', $this->html($this->reboot(Role::ADMIN), '/admin/pages'));
    }

    public function testTemplateAndPluginsExtendTheGraph(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/templates/layout.twig', '<html><head>{{ head_tags() }}</head><body>{% block body %}{% endblock %}</body></html>');
            $site->write('site/templates/special.twig', "{% extends 'layout.twig' %}"
                . "{% set seo_schema = {'@id': '#webpage', 'keywords': 'chairs, tables', 'mentions': {'@type': 'Thing', 'name': '</script><b>x'}} %}"
                . '{% block body %}{{ content|raw }}{% endblock %}');
            $site->write('site/content/pages/special/special.txt', "Title: Special\nStatus: published\n---\nx\n");
        }, null, [SchemaPlugin::class => []]);
        $html  = $this->html($app, '/special');
        $graph = $this->graph($html);
        $page  = $graph['https://example.com/special#webpage'];
        self::assertSame('chairs, tables', $page['keywords']);
        self::assertSame('</script><b>x', $page['mentions']['name']);
        self::assertSame('From a plugin', $graph['https://example.com/special#plugin-event']['name']);
        self::assertStringNotContainsString('</script><b>', $html);
        self::assertStringContainsString('\\u003C/script\\u003E\\u003Cb\\u003Ex', $html);
    }

    // ── Units ────────────────────────────────────────────────────────────

    public function testHelpers(): void
    {
        self::assertSame(['a' => 1, 'b' => ['x' => false], 'c' => ['k']], Schema::prune(
            ['a' => 1, 'b' => ['x' => false, 'y' => null, 'z' => ['q' => '']], 'c' => ['', 'k', []], 'd' => '  ']));
        self::assertSame('{"a":"\\u003C/script\\u003E","u":"https://x.cz/č"}', Schema::encode(['a' => '</script>', 'u' => 'https://x.cz/č']));
        self::assertNull(Schema::parseCustom('')['error']);
        self::assertStringStartsWith('invalid JSON', (string) Schema::parseCustom('{x')['error']);
        self::assertNotNull(Schema::parseCustom('[{"name": "no type"}]')['error']);
        self::assertSame([['@type' => 'Thing']], Schema::parseCustom('{"@context": "https://schema.org", "@type": "Thing"}')['nodes']);
        self::assertSame(
            [['@id' => 'a', 'x' => 1, 'o' => ['p' => 1, 'q' => 2]], ['@type' => 'T']],
            Schema::merge([['@id' => 'a', 'x' => 0, 'o' => ['p' => 1]]], [['@id' => 'a', 'x' => 1, 'o' => ['q' => 2]], ['@type' => 'T']]),
        );
        self::assertSame(['type' => 'Product', 'image' => null, 'author' => null, 'map' => []], Plugin::schemaMap(['p' => 'Product'])['p']);
        $this->expectException(\InvalidArgumentException::class);
        Plugin::schemaMap(['p' => ['type' => 'not a type']]);
    }

    public function testFaqFollowsWhatThePageRendersAsBlocks(): void
    {
        $faq = "- type: faq\n  items:\n    - question: Do you ship?\n      answer: Yes.\n";
        $app = $this->app([], function (TestSite $site) use ($faq) {
            // First element without a type: the whole body renders as Markdown.
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n- Price: 10\n" . $faq);
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: published\n---\n- type: text\n  body: A\n- body: B\n- words\n" . $faq);
        });
        self::assertSame('WebPage', $this->graph($this->html($app, '/about'))['https://example.com/about#webpage']['@type']);
        self::assertSame('FAQPage', $this->graph($this->html($this->reboot(null), '/blog'))['https://example.com/blog#webpage']['@type']);
    }
}
