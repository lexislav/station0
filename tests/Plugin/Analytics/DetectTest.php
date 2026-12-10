<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use PHPUnit\Framework\TestCase;
use Station0\Plugin\Analytics\Detect;
use Station0\Plugin\Analytics\Plugin;

final class DetectTest extends TestCase
{
    public function testIpIsTruncated(): void
    {
        self::assertSame('203.0.113.0', Detect::truncateIp('203.0.113.42'));
        self::assertSame('2001:db8:85a3::', Detect::truncateIp('2001:db8:85a3:8d3:1319:8a2e:370:7348'));
        self::assertSame('', Detect::truncateIp('nonsense'));
    }

    public function testReferrerChannels(): void
    {
        self::assertSame(['', '', 'direct'], Detect::referrer('', 'example.org'));
        self::assertSame(['example.org/blog', '', 'internal'], Detect::referrer('https://www.example.org/blog?x=1', 'example.org'));
        self::assertSame(['google.cz', 'google.cz', 'search'], Detect::referrer('https://www.google.cz/url?q=secret', 'example.org'));
        self::assertSame(['search.seznam.cz', 'search.seznam.cz', 'search'], Detect::referrer('https://search.seznam.cz/?q=a', 'example.org'));
        self::assertSame(['t.co', 't.co', 'social'], Detect::referrer('https://t.co/abc', 'example.org'));
        self::assertSame(['m.facebook.com', 'm.facebook.com', 'social'], Detect::referrer('https://m.facebook.com/', 'example.org'));
        self::assertSame(['blog.example.net', 'blog.example.net', 'referral'], Detect::referrer('https://blog.example.net/post', 'example.org'));
        self::assertSame(['notgoogle.com', 'notgoogle.com', 'referral'], Detect::referrer('https://notgoogle.com/', 'example.org'));
        self::assertSame(['', '', 'direct'], Detect::referrer('javascript:alert(1)', 'example.org'));
    }

    public function testUserAgentClasses(): void
    {
        $chromeWin = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
        $edge = $chromeWin . ' Edg/131.0.0.0';
        $android = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';
        $ipad = 'Mozilla/5.0 (iPad; CPU OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1';
        $firefox = 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0';
        self::assertSame(['Chrome', 'Windows', 'desktop'], [Detect::browser($chromeWin), Detect::os($chromeWin), Detect::device($chromeWin)]);
        self::assertSame('Edge', Detect::browser($edge));
        self::assertSame(['Chrome', 'Android', 'mobile'], [Detect::browser($android), Detect::os($android), Detect::device($android)]);
        self::assertSame(['Safari', 'iOS', 'tablet'], [Detect::browser($ipad), Detect::os($ipad), Detect::device($ipad)]);
        self::assertSame(['Firefox', 'Linux'], [Detect::browser($firefox), Detect::os($firefox)]);
        foreach ([$chromeWin, $android, $ipad, $firefox] as $ua) {
            self::assertFalse(Detect::isBot($ua), $ua);
        }
        foreach (['', 'curl/8', 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
            'Mozilla/5.0 (compatible; SeznamBot/4.0; +https://o-seznam.cz/napoveda/vyhledavani/en/seznambot-crawler/)',
            'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0.0.0 Safari/537.36',
            'facebookexternalhit/1.1'] as $ua) {
            self::assertTrue(Detect::isBot($ua), $ua);
        }
    }

    public function testSignalsAndHelpers(): void
    {
        self::assertTrue(Detect::optedOut('1', ''));
        self::assertTrue(Detect::optedOut('', '1'));
        self::assertFalse(Detect::optedOut('', '0'));
        self::assertTrue(Detect::isPrefetch(['prefetch;anonymous-client-ip']));
        self::assertFalse(Detect::isPrefetch(['', '']));
        self::assertSame('CZ', Detect::country(' cz '));
        self::assertSame('', Detect::country('XX'));
        self::assertSame(['source' => 'news', 'medium' => '', 'campaign' => 'jaro'], Detect::utm(['utm_source' => ' News', 'utm_campaign' => 'Jaro', 'utm_medium' => ['x']]));
        self::assertSame(['/a', '/b/*', '*.pdf'], Plugin::globs("a\n /b/* ,*.pdf\n\n"));
    }

    public function testOptionsAreValidated(): void
    {
        self::assertSame("/x\n/y/*", (new Plugin(['excludePaths' => ['/x', 'y/*']]))->config('excludePaths'));
        self::assertSame(1, (new Plugin(['rawDays' => -5]))->config('rawDays'));
        $this->expectException(\InvalidArgumentException::class);
        new Plugin(['collect' => 'everything']);
    }
}
