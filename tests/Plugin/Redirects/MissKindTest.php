<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Redirects;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Station0\Plugin\Redirects\MissKind;

/** Whose miss it is, from header sets as they really come. */
final class MissKindTest extends TestCase
{
    private const FIREFOX = ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0', 'Accept-Language' => 'cs,en;q=0.5'];
    private const PHONE   = ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 'Accept-Language' => 'en-GB'];

    public static function requests(): iterable
    {
        yield 'Firefox' => ['people', self::FIREFOX];
        yield 'iPhone from another page' => ['people', self::PHONE + ['Referer' => 'https://site.test/about']];
        yield 'from the home page' => ['people', self::FIREFOX + ['Referer' => 'https://site.test/']];
        yield 'no Sec-Fetch headers alone prove nothing' => ['people', self::FIREFOX + ['Accept' => 'text/html']];
        yield 'another site\'s page with the same path' => ['people', self::FIREFOX + ['Referer' => 'https://other.example/en/shop']];

        yield 'Googlebot' => ['engines', ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']];
        yield 'Googlebot smartphone' => ['engines', ['User-Agent' => 'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']];
        yield 'Bing' => ['engines', ['User-Agent' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm) Chrome/116.0.1938.76 Safari/537.36']];
        yield 'Seznam' => ['engines', ['User-Agent' => 'Mozilla/5.0 (compatible; SeznamBot/4.0; +https://o-seznam.cz/napoveda/vyhledavani/en/seznambot-crawler/)']];
        yield 'AI search' => ['engines', ['User-Agent' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot']];

        yield 'AI training' => ['bots', ['User-Agent' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)']];
        yield 'Google Ads' => ['bots', ['User-Agent' => 'AdsBot-Google (+http://www.google.com/adsbot.html)']];
        yield 'SEO crawler' => ['bots', ['User-Agent' => 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)', 'Accept-Language' => 'en']];
        yield 'curl' => ['bots', ['User-Agent' => 'curl/8.7.1', 'Accept' => '*/*']];
        yield 'no headers' => ['bots', []];
        yield 'browser without a language' => ['bots', ['User-Agent' => self::FIREFOX['User-Agent']]];
        yield 'prefetch' => ['bots', self::FIREFOX + ['Sec-Purpose' => 'prefetch;prerender']];
        yield 'the address as its own referrer' => ['bots', self::FIREFOX + ['Referer' => 'http://www.site.test/en/shop/']];
        yield 'a false Googlebot giving itself away' => ['bots', ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Referer' => 'https://site.test/en/shop']];
    }

    #[DataProvider('requests')]
    public function testKind(string $kind, array $headers): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://site.test/en/shop/');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        self::assertSame($kind, MissKind::of($request, '/en/shop'));
    }

    public function testFilterValues(): void
    {
        self::assertSame(['bots', 'all', 'people', 'people', 'people'],
            array_map(MissKind::filter(...), ['bots', 'all', 'nonsense', null, ['bots']]));
    }
}
