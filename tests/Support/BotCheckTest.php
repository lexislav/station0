<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Station0\Support\BotCheck;

final class BotCheckTest extends TestCase
{
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    public function testUserAgents(): void
    {
        foreach ([self::CHROME,
            'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
            'Mozilla/5.0 (iPad; CPU OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1',
            'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'] as $ua) {
            self::assertFalse(BotCheck::isBot($ua), $ua);
        }
        foreach (['', 'curl/8', 'rychlost-bench/1.0', 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
            'Mozilla/5.0 (compatible; SeznamBot/4.0; +https://o-seznam.cz/napoveda/vyhledavani/en/seznambot-crawler/)',
            'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0.0.0 Safari/537.36',
            self::CHROME . ' Chrome-Lighthouse',
            'facebookexternalhit/1.1'] as $ua) {
            self::assertTrue(BotCheck::isBot($ua), $ua);
        }
    }

    public function testPrefetch(): void
    {
        self::assertTrue(BotCheck::isPrefetch(['prefetch;anonymous-client-ip']));
        self::assertFalse(BotCheck::isPrefetch(['', '']));
    }

    public function testRequest(): void
    {
        $browser = (new ServerRequestFactory())->createServerRequest('GET', '/')
            ->withHeader('User-Agent', self::CHROME)->withHeader('Accept-Language', 'cs');
        self::assertFalse(BotCheck::isAutomated($browser));
        self::assertTrue(BotCheck::isAutomated($browser->withoutHeader('Accept-Language')));
        self::assertTrue(BotCheck::isAutomated($browser->withHeader('User-Agent', 'curl/8.7.1')));
        self::assertTrue(BotCheck::isAutomated($browser->withHeader('Sec-Purpose', 'prefetch')));
    }
}
