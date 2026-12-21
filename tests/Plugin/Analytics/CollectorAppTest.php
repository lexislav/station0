<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Support\AfterResponse;

/** Which requests the analytics plugin counts, and what it keeps. */
final class CollectorAppTest extends TestCase
{
    use BootsAnalytics;

    public function testPublicPageViewIsCountedWithoutCookieOrPersonalData(): void
    {
        $app = $this->boot();
        $res = $this->visit($app, '/about?utm_source=Newsletter&utm_campaign=Spring&x=secret', ['Referer' => 'https://www.google.com/search?q=private']);

        self::assertSame(200, $res->getStatusCode());
        self::assertSame([], $res->getHeader('Set-Cookie'));
        self::assertSame(0, count($this->hits()), 'nothing is written before the response is done');
        self::assertSame(1, $this->flush());

        $hits = $this->hits();
        self::assertCount(1, $hits);
        $hit = $hits[0];
        self::assertSame('/about', $hit['path']);
        self::assertSame('google.com', $hit['source']);
        self::assertSame('search', $hit['channel']);
        self::assertSame('google.com', $hit['ref']);
        self::assertSame('newsletter', $hit['utm_source']);
        self::assertSame('spring', $hit['utm_campaign']);
        self::assertSame('desktop', $hit['device']);
        self::assertSame('Safari', $hit['browser']);
        self::assertSame('macOS', $hit['os']);
        self::assertSame(1, (int) $hit['entry']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $hit['visitor']);

        // No IP (full or truncated), no user agent, no query anywhere in the file.
        $raw = (string) file_get_contents($this->dbFile()) . (string) @file_get_contents($this->dbFile() . '-wal');
        foreach (['203.0.113.42', '203.0.113.0', '203.0.113', 'Mozilla', 'AppleWebKit', 'q=private', 'secret'] as $needle) {
            self::assertStringNotContainsString($needle, $raw, $needle);
        }
    }

    public function testTheWriteIsDeferredThroughTheCoreAfterResponse(): void
    {
        $app   = $this->boot();
        $after = new AfterResponse(null, manual: true);
        $this->container->set(AfterResponse::class, $after);

        self::assertSame(200, $this->visit($app, '/about')->getStatusCode());
        self::assertSame(1, $after->pending());
        self::assertSame([], $this->hits());

        $after->run();
        self::assertSame(['/about'], array_column($this->hits(), 'path'));
        self::assertSame(0, $after->pending());
    }

    public function testNoSetCookieOnAnyPublicResponse(): void
    {
        $app = $this->boot(['collect' => 'both']);
        foreach (['/', '/about', '/blog/post', '/missing', '/_s0/a?t=p&v=0123456789abcdef&p=/about'] as $path) {
            $res = $this->visit($app, $path, ['Sec-Fetch-Site' => 'same-origin']);
            self::assertSame([], $res->getHeader('Set-Cookie'), $path);
        }
        $this->flush();
    }

    public function testWhatIsNotCounted(): void
    {
        $app = $this->boot(['excludePaths' => "/quiet\n/blog/*"], null, function ($site) {
            $site->write('site/content/pages/draft/page.txt', "Title: Draft\nStatus: draft\n---\nx\n");
        });
        $cases = [
            'bot'         => ['/about', ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']],
            'ai bot'      => ['/about', ['User-Agent' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)']],
            'curl'        => ['/about', ['User-Agent' => 'curl/8.4.0']],
            'no lang'     => ['/about', ['Accept-Language' => null]],
            'gpc'         => ['/about', ['Sec-GPC' => '1']],
            'dnt'         => ['/about', ['DNT' => '1']],
            'prefetch'    => ['/about', ['Sec-Purpose' => 'prefetch']],
            'purpose'     => ['/about', ['Purpose' => 'prefetch']],
            'excluded'    => ['/quiet', []],
            'excluded glob' => ['/blog/post', []],
            'admin'       => ['/admin/login', []],
            'media'       => ['/media/about/x.jpg', []],
            'thumb'       => ['/thumb/100x0/abc/about/x.jpg', []],
            '404'         => ['/nowhere', []],
            'draft'       => ['/draft', []],
            'redirect'    => ['/About/', []],
        ];
        foreach ($cases as $name => [$path, $headers]) {
            $this->visit($app, $path, $headers);
        }
        $this->visit($app, '/about', [], '203.0.113.42', 'HEAD');
        $this->flush();
        self::assertSame([], $this->hits());
        // The same request without the marker counts.
        $this->visit($app, '/about');
        $this->flush();
        self::assertCount(1, $this->hits());
    }

    public function testGpcIsCountedWhenRespectGpcIsOff(): void
    {
        $app = $this->boot(['respectGpc' => false]);
        $this->visit($app, '/about', ['Sec-GPC' => '1']);
        $this->flush();
        self::assertCount(1, $this->hits());
    }

    public function testStaffIsNotCountedUnlessCountStaff(): void
    {
        $app = $this->boot([], Role::EDITOR, function ($site) {
            $site->write('site/content/pages/draft/page.txt', "Title: Draft\nStatus: draft\n---\nx\n");
        });
        $this->visit($app, '/about');
        $this->visit($app, '/draft');   // preview
        $this->flush();
        self::assertSame([], $this->hits());

        $this->site->configure(['plugins' => ['analytics' => ['countStaff' => true]]]);
        $this->flush();
        $app = $this->reboot(Role::EDITOR);
        $this->visit($app, '/about');
        $this->visit($app, '/draft');   // a preview is never counted
        $this->flush();
        self::assertCount(1, $this->hits());
    }

    public function testVisitsEntryExitAndBounce(): void
    {
        $app = $this->boot();
        $this->visit($app, '/', ['Referer' => 'https://news.example.net/a?b=1']);
        $this->visit($app, '/about', ['Referer' => 'http://example.org/']);
        $this->visit($app, '/blog', ['Referer' => 'http://example.org/about']);
        $this->visit($app, '/about', [], '198.51.100.7');        // another visitor, one page
        $this->flush();

        $hits = $this->hits();
        self::assertCount(4, $hits);
        self::assertSame($hits[0]['visitor'], $hits[1]['visitor']);
        self::assertNotSame($hits[0]['visitor'], $hits[3]['visitor']);
        self::assertSame([1, 0, 0, 1], array_map(fn ($h) => (int) $h['entry'], $hits));
        // The visit keeps its source; internal referrers keep host + path.
        self::assertSame(['news.example.net', 'news.example.net', 'news.example.net', ''], array_column($hits, 'source'));
        self::assertSame('example.org/about', $hits[2]['ref']);

        $report = $this->container->get(\Station0\Plugin\Analytics\Report::class);
        $t = $report->totals($report->range('today')['from'], $report->range('today')['to']);
        self::assertSame(2, $t['visitors']);
        self::assertSame(2, $t['visits']);
        self::assertSame(4, $t['pageviews']);
        self::assertSame(1, $t['bounces']);
        self::assertSame(50.0, $t['bounceRate']);
        $range = $report->range('today');
        self::assertSame(['/', '/about'], array_column($report->dimension('entry', $range['from'], $range['to']), 'value'));
        $exits = array_column($report->dimension('exit', $range['from'], $range['to']), 'value');
        sort($exits);
        self::assertSame(['/about', '/blog'], $exits);
    }
}
