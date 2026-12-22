<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Feed;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\Feed\Plugin;
use Station0\Plugin\Plugins;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** The bundled `feed` plugin: RSS / Atom feeds of streams on a TestSite. */
final class FeedAppTest extends TestCase
{
    use BootsApp;

    private const LAYOUT = '<html><head>{{ head_tags() }}</head><body>{{ content|raw }}'
        . '{% for f in feeds(page) %}<a class="feed" href="{{ f.url }}">{{ f.title }}</a>{% endfor %}</body></html>';

    private function app(array $options = [], ?\Closure $prepare = null, ?int $role = null): App
    {
        return $this->boot(['feed' => $options], $role, self::LAYOUT, function (TestSite $site) use ($prepare) {
            $site->configure(['baseUrl' => 'https://example.com', 'name' => 'Studio', 'locale' => 'cs_CZ']);
            $site->write('site/content/pages/blog/page.txt',
                "Title: Blog\nStatus: published\nAllowedChildTemplates: article\nSummary: News & notes.\n---\nBlog\n");
            $site->write('site/content/pages/blog/post/article.txt',
                "Title: Post\nStatus: published\nPublishedAt: 2026-03-01 10:00\nAuthor: Jana\nPerex: The *first* post.\n---\n"
                . "## Heading\n\nPost body with [a link](/about) and ![Photo](photo.jpg).\n");
            $site->write('site/content/pages/blog/post/photo.jpg', self::jpeg());
            $site->write('site/content/pages/blog/older/article.txt',
                "Title: Older\nStatus: published\nPublishedAt: 2025-03-01\n---\nOlder text **bold** & more.\n");
            $site->write('site/content/pages/blog/newer/article.txt',
                "Title: Newer ]]> & <tag>\nStatus: published\nPublishedAt: 2026-10-01\n---\nNewer\n");
            $site->write('site/content/pages/blog/draft/article.txt', "Title: Draft\nStatus: draft\nPublishedAt: 2026-11-01\n---\nDraft\n");
            $site->write('site/content/pages/blog/later/article.txt',
                "Title: Later\nStatus: published\nPublishAt: 2099-01-01 10:00\n---\nLater\n");
            $site->write('site/content/pages/blog/secret/article.txt',
                "Title: Secret\nStatus: published\nAccess: members\nPublishedAt: 2026-09-01\n---\nSecret\n");
            $site->write('site/content/pages/blog/hidden/article.txt',
                "Title: Hidden\nStatus: published\nListing: unlisted\nPublishedAt: 2026-09-02\n---\nHidden\n");
            $site->write('site/templates/article.twig', '{% extends "page.twig" %}');
            if ($prepare !== null) {
                $prepare($site);
            }
        });
    }

    private static function jpeg(): string
    {
        $img = imagecreatetruecolor(1600, 900);
        ob_start();
        imagejpeg($img);
        return (string) ob_get_clean();
    }

    private function xml(App $app, string $path, array $headers = []): \SimpleXMLElement
    {
        $res = $this->get($app, $path, $headers);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $xml = simplexml_load_string((string) $res->getBody());
        self::assertNotFalse($xml, 'well-formed XML');
        return $xml;
    }

    /** @return list<string> */
    private static function titles(\SimpleXMLElement $xml): array
    {
        $out = [];
        foreach ($xml->channel->item ?? [] as $item) {
            $out[] = (string) $item->title;
        }
        foreach ($xml->entry ?? [] as $entry) {
            $out[] = (string) $entry->title;
        }
        return $out;
    }

    public function testStreamFeedIsRssOfLiveChildrenNewestFirst(): void
    {
        $res = $this->get($this->app(), '/blog/feed.xml');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('application/rss+xml; charset=utf-8', $res->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=300', $res->getHeaderLine('Cache-Control'));
        self::assertNotSame('', $res->getHeaderLine('ETag'));
        self::assertNotSame('', $res->getHeaderLine('Last-Modified'));

        $xml = simplexml_load_string((string) $res->getBody());
        self::assertSame('2.0', (string) $xml['version']);
        // Drafts, scheduled, members-only and unlisted pages never appear.
        self::assertSame(['Newer ]]> & <tag>', 'Post', 'Older'], self::titles($xml));
        self::assertSame('Blog – Studio', (string) $xml->channel->title);
        self::assertSame('https://example.com/blog', (string) $xml->channel->link);
        self::assertSame('News & notes.', (string) $xml->channel->description);
        self::assertSame('cs-cz', (string) $xml->channel->language);

        $post = $xml->channel->item[1];
        self::assertSame('https://example.com/blog/post', (string) $post->link);
        self::assertSame('https://example.com/blog/post', (string) $post->guid);
        self::assertSame(gmdate(DATE_RSS, strtotime('2026-03-01 10:00')), (string) $post->pubDate);
        self::assertSame('The first post.', (string) $post->description);
        self::assertSame('Jana', (string) $post->children('http://purl.org/dc/elements/1.1/')->creator);
        self::assertSame('https://example.com/media/blog/post/photo.jpg', (string) $post->enclosure['url']);
        self::assertSame('image/jpeg', (string) $post->enclosure['type']);
        self::assertGreaterThan(0, (int) $post->enclosure['length']);
        $media = $post->children('http://search.yahoo.com/mrss/')->content;
        self::assertStringStartsWith('https://example.com/thumb/1200x0/', (string) $media->attributes()['url']);
        // Summary-only by default: no content:encoded.
        self::assertCount(0, $post->children('http://purl.org/rss/1.0/modules/content/'));
        // No summary field ⇒ the start of the text, tags removed.
        self::assertSame('Older text bold & more.', (string) $xml->channel->item[2]->description);
    }

    public function testAtomFullContentAndLimit(): void
    {
        $app = $this->app(['format' => 'atom', 'fullContent' => true, 'limit' => 2]);
        $res = $this->get($app, '/blog/feed.xml');
        self::assertSame('application/atom+xml; charset=utf-8', $res->getHeaderLine('Content-Type'));
        $xml = simplexml_load_string((string) $res->getBody());
        self::assertSame('http://www.w3.org/2005/Atom', $xml->getNamespaces()['']);
        self::assertSame(['Newer ]]> & <tag>', 'Post'], self::titles($xml));
        self::assertSame('https://example.com/blog/feed.xml', (string) $xml->id);
        self::assertSame('Studio', (string) $xml->author->name);
        $post = $xml->entry[1];
        self::assertSame('https://example.com/blog/post', (string) $post->id);
        self::assertSame('Jana', (string) $post->author->name);
        self::assertSame(gmdate(DATE_ATOM, strtotime('2026-03-01 10:00')), (string) $post->published);
        $html = (string) $post->content;
        self::assertSame('html', (string) $post->content['type']);
        self::assertStringContainsString('href="https://example.com/about"', $html);
        self::assertMatchesRegularExpression('#src="https://example\.com/(thumb|media)/#', $html);
        self::assertStringNotContainsString('src="/', $html);
        self::assertSame('image/jpeg', (string) $post->link[1]['type']);
        self::assertSame('enclosure', (string) $post->link[1]['rel']);
    }

    public function testRssFullContentIsCdata(): void
    {
        $body = (string) $this->get($this->app(['fullContent' => true]), '/blog/feed.xml')->getBody();
        self::assertStringContainsString('<content:encoded><![CDATA[', $body);
        $xml = simplexml_load_string($body);
        $content = (string) $xml->channel->item[1]->children('http://purl.org/rss/1.0/modules/content/')->encoded;
        self::assertStringContainsString('<h2>Heading</h2>', $content);
    }

    public function testSiteFeedAndConfiguredFeeds(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/content/pages/events/page.txt', "Title: Events\nStatus: published\nAllowedChildTemplates: event\n---\n");
            $site->write('site/content/pages/events/gala/event.txt', "Title: Gala\nStatus: published\nPublishedAt: 2026-06-01\n---\nGala\n");
            $site->write('site/templates/event.twig', '{% extends "page.twig" %}');
        });
        self::assertSame(['Gala'], self::titles($this->xml($app, '/events/feed.xml')));
        $site = $this->xml($app, '/feed.xml');
        self::assertSame(['Newer ]]> & <tag>', 'Gala', 'Post', 'Older'], self::titles($site));
        self::assertSame('Studio', (string) $site->channel->title);
        self::assertSame('https://example.com/', (string) $site->channel->link);

        // An own list replaces the automatic one; path / title / template / deep.
        $app = $this->app(['site' => false, 'feeds' => [
            ['source' => '/', 'deep' => true, 'template' => 'article', 'path' => '/news.xml', 'title' => 'All news', 'format' => 'atom'],
        ]]);
        $xml = $this->xml($app, '/news.xml');
        self::assertSame('All news', (string) $xml->title);
        self::assertSame(['Newer ]]> & <tag>', 'Post', 'Older'], self::titles($xml));
        self::assertSame(404, $this->get($app, '/blog/feed.xml')->getStatusCode());
        self::assertSame(404, $this->get($app, '/feed.xml')->getStatusCode());
    }

    public function testNoFeedForDraftOrMembersOnlyStream(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: draft\nAllowedChildTemplates: article\n---\n");
            $site->write('site/content/pages/club/page.txt', "Title: Club\nStatus: published\nAccess: members\nAllowedChildTemplates: article\n---\n");
            $site->write('site/content/pages/club/news/article.txt', "Title: News\nStatus: published\n---\n");
        });
        self::assertSame(404, $this->get($app, '/blog/feed.xml')->getStatusCode());
        self::assertSame(404, $this->get($app, '/club/feed.xml')->getStatusCode());
        self::assertSame(404, $this->get($app, '/feed.xml')->getStatusCode());
        self::assertSame(404, $this->get($app, '/about/feed.xml')->getStatusCode());
    }

    public function testConditionalRequests(): void
    {
        $app  = $this->app();
        $res  = $this->get($app, '/blog/feed.xml');
        $etag = $res->getHeaderLine('ETag');
        $lm   = $res->getHeaderLine('Last-Modified');

        $hit = $this->get($app, '/blog/feed.xml', ['If-None-Match' => $etag]);
        self::assertSame(304, $hit->getStatusCode());
        self::assertSame('', (string) $hit->getBody());
        self::assertSame(304, $this->get($app, '/blog/feed.xml', ['If-Modified-Since' => $lm])->getStatusCode());
        self::assertSame(200, $this->get($app, '/blog/feed.xml', ['If-None-Match' => '"other"', 'If-Modified-Since' => $lm])->getStatusCode());

        // A changed entry is a new ETag (hand edit, no cache:clear).
        $this->site->write('site/content/pages/blog/post/article.txt', "Title: Post renamed\nStatus: published\nPublishedAt: 2026-03-01 10:00\n---\nX\n");
        touch($this->site->dir . '/site/content/pages/blog/post/article.txt', time() + 5);
        $app = $this->reboot(null);
        $res = $this->get($app, '/blog/feed.xml', ['If-None-Match' => $etag]);
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('Post renamed', (string) $res->getBody());
    }

    public function testABlockSchemaEditIsANewDocument(): void
    {
        $app = $this->app(['fullContent' => true], function (TestSite $site) {
            $site->write('site/templates/blocks/note/schema.yaml', "label: Note\nfields:\n  body: {type: markdown, label: Body}\n");
            $site->write('site/templates/blocks/note/template.twig', '<div>{{ block.body }}</div>');
            $site->write('site/content/pages/blog/post/article.txt',
                "Title: Post\nStatus: published\nPublishedAt: 2026-03-01 10:00\n---\n- type: note\n  body: |\n    ## Noted\n");
        });
        $res  = $this->get($app, '/blog/feed.xml');
        $etag = $res->getHeaderLine('ETag');
        self::assertStringContainsString('<h2>Noted</h2>', (string) $res->getBody());

        // The field's format narrows (hand edit of the schema, no cache:clear).
        $schema = 'site/templates/blocks/note/schema.yaml';
        $this->site->write($schema, "label: Note\nfields:\n  body: {type: markdown, label: Body, format: inline}\n");
        touch($this->site->dir . '/' . $schema, time() + 5);
        $app = $this->reboot(null);
        $res = $this->get($app, '/blog/feed.xml', ['If-None-Match' => $etag]);
        self::assertSame(200, $res->getStatusCode());
        self::assertNotSame($etag, $res->getHeaderLine('ETag'));
        self::assertStringNotContainsString('<h2>Noted</h2>', (string) $res->getBody());
    }

    public function testScheduledEntryAppearsOnTime(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/content/pages/blog/later/article.txt',
                "Title: Later\nStatus: published\nPublishAt: " . date('Y-m-d H:i:s', time() + 2) . "\n---\nLater\n");
        });
        self::assertNotContains('Later', self::titles($this->xml($app, '/blog/feed.xml')));
        sleep(3);
        $app = $this->reboot(null);
        self::assertContains('Later', self::titles($this->xml($app, '/blog/feed.xml')));
    }

    public function testAutodiscoveryAndTwigFunction(): void
    {
        $app = $this->app();
        $home = (string) $this->get($app, '/')->getBody();
        self::assertStringContainsString('<link rel="alternate" type="application/rss+xml" title="Blog – Studio" href="https://example.com/blog/feed.xml">', $home);
        self::assertStringContainsString('<link rel="alternate" type="application/rss+xml" title="Studio" href="https://example.com/feed.xml">', $home);

        $app  = $this->reboot(null);
        $post = (string) $this->get($app, '/blog/post')->getBody();
        self::assertStringContainsString('href="https://example.com/blog/feed.xml"', $post);
        self::assertStringNotContainsString('href="https://example.com/feed.xml"', $post);
        self::assertStringContainsString('<a class="feed" href="https://example.com/blog/feed.xml">Blog – Studio</a>', $post);

        $app   = $this->reboot(null);
        $about = (string) $this->get($app, '/about')->getBody();
        self::assertStringNotContainsString('application/rss+xml', $about);

        $app = $this->app(['autodiscovery' => false]);
        self::assertStringNotContainsString('application/rss+xml', (string) $this->get($app, '/')->getBody());
    }

    public function testSignedInGetsAnonymousViewPrivately(): void
    {
        $app = $this->app([], null, \Delight\Auth\Role::ADMIN);
        $res = $this->get($app, '/blog/feed.xml');
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        self::assertNotContains('Secret', self::titles(simplexml_load_string((string) $res->getBody())));
    }

    public function testMultilingualFeeds(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->configure(['languages' => ['cs' => ['locale' => 'cs_CZ'], 'en' => ['locale' => 'en_GB']]]);
            $site->write('site/content/pages/blog/page.en.txt', "Title: News\nSlug: news\nStatus: published\n---\n");
            $site->write('site/content/pages/blog/post/article.en.txt', "Title: Post EN\nSlug: post-en\nStatus: published\n---\nEnglish\n");
        });
        $cs = $this->xml($app, '/blog/feed.xml');
        self::assertSame('cs-cz', (string) $cs->channel->language);
        self::assertContains('Post', self::titles($cs));

        $app = $this->reboot(null);
        $en  = $this->xml($app, '/en/news/feed.xml');
        self::assertSame(['Post EN'], self::titles($en));   // "404" fallback: untranslated pages left out
        self::assertSame('en-gb', (string) $en->channel->language);
        self::assertSame('https://example.com/en/news/post-en', (string) $en->channel->item[0]->link);
        self::assertSame('https://example.com/en/news', (string) $en->channel->link);
        self::assertSame('News – Studio', (string) $en->channel->title);
        $self = $en->channel->children('http://www.w3.org/2005/Atom')->link->attributes();
        self::assertSame('https://example.com/en/news/feed.xml', (string) $self['href']);

        $app = $this->reboot(null);
        self::assertSame(200, $this->get($app, '/en/blog/feed.xml')->getStatusCode());   // folder slug works too
        $app = $this->reboot(null);
        self::assertStringContainsString('href="https://example.com/en/news/feed.xml"', (string) $this->get($app, '/en/news/post-en')->getBody());
    }

    /** @return array{0: \SimpleXMLElement, 1: \SimpleXMLElement} RSS and Atom of /blog with the SEO plugin on */
    private function withSeo(array $seo, array $feed = []): array
    {
        $out = [];
        foreach (['rss', 'atom'] as $format) {
            $this->app();
            $config = $this->site->config();
            $this->site->configure(['plugins' => ['feed' => $feed + ['format' => $format, 'fullContent' => true], 'seo' => $seo]] + $config);
            $out[] = $this->xml($this->reboot(null), '/blog/feed.xml');
        }
        return $out;
    }

    public function testUrlsFollowTheSeoCanonicalBaseAndIdsStay(): void
    {
        [$rss, $atom] = $this->withSeo(['canonicalBase' => 'https://www.example.org/']);
        self::assertSame('https://www.example.org/blog', (string) $rss->channel->link);
        $self = $rss->channel->children('http://www.w3.org/2005/Atom')->link->attributes();
        self::assertSame('https://www.example.org/blog/feed.xml', (string) $self['href']);
        $post = $rss->channel->item[1];
        self::assertSame('https://www.example.org/blog/post', (string) $post->link);
        self::assertStringStartsWith('https://www.example.org/media/', (string) $post->enclosure['url']);
        self::assertStringContainsString('href="https://www.example.org/about"',
            (string) $post->children('http://purl.org/rss/1.0/modules/content/')->encoded);
        // Subscribers know the entry by its id: unchanged.
        self::assertSame('https://example.com/blog/post', (string) $post->guid);
        self::assertSame('false', (string) $post->guid['isPermaLink']);

        self::assertSame('https://example.com/blog/feed.xml', (string) $atom->id);
        self::assertSame('https://example.com/blog/post', (string) $atom->entry[1]->id);
        self::assertSame('https://www.example.org/blog/post', (string) $atom->entry[1]->link['href']);
    }

    public function testFeedBaseUrlWinsAndWithoutCanonicalBaseNothingChanges(): void
    {
        [$rss, $atom] = $this->withSeo(['canonicalBase' => 'https://www.example.org'], ['baseUrl' => 'https://feeds.example.net']);
        self::assertSame('https://feeds.example.net/blog/post', (string) $rss->channel->item[1]->link);
        self::assertSame('https://feeds.example.net/blog/post', (string) $rss->channel->item[1]->guid);
        self::assertSame('https://feeds.example.net/blog/post', (string) $atom->entry[1]->id);

        [$rss] = $this->withSeo([]);
        self::assertSame('https://example.com/blog/post', (string) $rss->channel->item[1]->link);
        self::assertSame('https://example.com/blog/post', (string) $rss->channel->item[1]->guid);
        self::assertSame('true', (string) $rss->channel->item[1]->guid['isPermaLink']);
    }

    public function testReservedPathsAndAbsentWhenNotListed(): void
    {
        $this->app();
        $reserved = $this->container->get(Plugins::class)->reservedPaths();
        self::assertContains('/blog/feed.xml', $reserved);
        self::assertContains('/feed.xml', $reserved);

        $this->boot([], null);
        $app = $this->reboot(null);
        self::assertSame(404, $this->get($app, '/blog/feed.xml')->getStatusCode());
        self::assertStringNotContainsString('rss', (string) $this->get($app, '/')->getBody());
    }

    public function testOptionsAreChecked(): void
    {
        foreach ([['format' => 'json'], ['feeds' => 'all'], ['feeds' => [['path' => '/x.xml']]],
            ['feeds' => [['source' => '/a', 'path' => '/a/../b.xml']]], ['baseUrl' => 'example.com']] as $bad) {
            try {
                new Plugin($bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        self::assertSame('/blog/feed.xml', (new Plugin(['feeds' => [['source' => 'blog']]]))->config('feeds')[0]['path']);
    }
}
