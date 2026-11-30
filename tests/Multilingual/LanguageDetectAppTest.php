<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** `languageDetect`: `/` sends a first visit to the browser's language. */
final class LanguageDetectAppTest extends TestCase
{
    use BootsApp;

    private function app(array $config = ['languageDetect' => true], bool $translatedHome = true): App
    {
        return $this->boot([], null, null, function (TestSite $site) use ($config, $translatedHome): void {
            $site->configure($config + ['languages' => ['cs' => [], 'en' => []]]);
            if ($translatedHome) {
                $site->write('site/content/pages/page.en.txt', "Title: Home EN\n---\nWelcome\n");
            }
        });
    }

    public function testRedirectsToTheBestLanguage(): void
    {
        $res = $this->get($this->app(), '/?utm=x', ['Accept-Language' => 'en-US,en;q=0.9,cs;q=0.5']);
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('/en?utm=x', $res->getHeaderLine('Location'));
        self::assertSame('Accept-Language', $res->getHeaderLine('Vary'));
        self::assertStringContainsString('no-store', $res->getHeaderLine('Cache-Control'));
    }

    public function testDefaultLanguageOrNoMatchServesHomeWithVary(): void
    {
        $res = $this->get($this->app(), '/', ['Accept-Language' => 'cs,en;q=0.5']);
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('<h1>Home</h1>', (string) $res->getBody());
        self::assertStringContainsString('Accept-Language', $res->getHeaderLine('Vary'));
        self::assertSame(200, $this->get($this->reboot(null), '/', ['Accept-Language' => 'fr'])->getStatusCode());
    }

    public function testSwitcherClicksAreNotRedirected(): void
    {
        $res = $this->get($this->app(), 'http://site.test/', [
            'Accept-Language' => 'en', 'Referer' => 'http://site.test/en/about',
        ]);
        self::assertSame(200, $res->getStatusCode());
        $res = $this->get($this->reboot(null), 'http://site.test/', [
            'Accept-Language' => 'en', 'Referer' => 'https://www.google.com/',
        ]);
        self::assertSame(302, $res->getStatusCode());
    }

    public function testOnlyTheHomePageAndOnlyWhenTheTargetExists(): void
    {
        self::assertSame(200, $this->get($this->app(), '/about', ['Accept-Language' => 'en'])->getStatusCode());
        self::assertSame(200, $this->get($this->reboot(null), '/en', ['Accept-Language' => 'cs'])->getStatusCode());
        // '404' fallback and no English home: stay.
        self::assertSame(200, $this->get($this->app(translatedHome: false), '/', ['Accept-Language' => 'en'])->getStatusCode());
    }

    public function testOffByDefault(): void
    {
        $res = $this->get($this->app([]), '/', ['Accept-Language' => 'en']);
        self::assertSame(200, $res->getStatusCode());
        self::assertStringNotContainsString('Accept-Language', $res->getHeaderLine('Vary'));
    }
}
