<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use PHPUnit\Framework\TestCase;
use Station0\Plugin\Analytics\Beacon;

/** collect: beacon | both — the head script and the /_s0/a endpoint. */
final class BeaconAppTest extends TestCase
{
    use BootsAnalytics;

    private const LAYOUT = '<html><head>{{ head_tags() }}</head><body>{{ content|raw }}</body></html>';

    public function testScriptUsesNoStorageApiAndNoCookies(): void
    {
        $js = Beacon::script('/about', 'en', null);
        foreach (['localStorage', 'sessionStorage', 'indexedDB', 'document.cookie', 'caches.', 'openDatabase', 'sendBeacon',
            'canvas', 'getContext', 'plugins', 'hardwareConcurrency', 'deviceMemory', 'userAgent'] as $api) {
            self::assertStringNotContainsString($api, $js, $api);
        }
        self::assertStringContainsString('credentials:"omit"', $js);
        self::assertStringContainsString('globalPrivacyControl', $js);
        self::assertStringContainsString('doNotTrack', $js);
        self::assertLessThan(1024, strlen($js));
        // Values are JSON with HTML escaped.
        self::assertStringContainsString('<', Beacon::script('/a</script>', ''));
    }

    public function testServerModePrintsNoScript(): void
    {
        $app  = $this->boot([], null, fn ($site) => $site->write('site/templates/page.twig', self::LAYOUT));
        $html = (string) $this->visit($app, '/about')->getBody();
        self::assertStringNotContainsString('<script', $html);
        $this->flush();
    }

    public function testBothModeConfirmsAndEngagesTheServerHit(): void
    {
        $app  = $this->boot(['collect' => 'both'], null, fn ($site) => $site->write('site/templates/page.twig', self::LAYOUT));
        $html = (string) $this->visit($app, '/about')->getBody();
        self::assertMatchesRegularExpression('#<script>\(function\(C\).*"v":"([0-9a-f]{16})".*"p":"/about"#', $html);
        preg_match('#"v":"([0-9a-f]{16})"#', $html, $m);
        $this->flush();
        self::assertSame($m[1], $this->hits()[0]['pv']);
        self::assertSame(0, (int) $this->hits()[0]['human']);

        $app = $this->reboot();
        $res = $this->visit($app, '/_s0/a?t=p&v=' . $m[1] . '&p=/about', ['Sec-Fetch-Site' => 'same-origin']);
        self::assertSame(204, $res->getStatusCode());
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        self::assertSame([], $res->getHeader('Set-Cookie'));
        $this->visit($app, '/_s0/a?t=e&e=4200&v=' . $m[1], ['Sec-Fetch-Site' => 'same-origin']);
        // Cross-site calls are ignored.
        $this->visit($app, '/_s0/a?t=e&e=99999&v=' . $m[1], ['Sec-Fetch-Site' => 'cross-site']);
        $this->flush();

        $hits = $this->hits();
        self::assertCount(1, $hits, 'the beacon does not count the view twice');
        self::assertSame(1, (int) $hits[0]['human']);
        self::assertSame(4200, (int) $hits[0]['engaged']);
    }

    public function testBeaconModeCountsFromTheScriptOnly(): void
    {
        $app  = $this->boot(['collect' => 'beacon'], null, fn ($site) => $site->write('site/templates/page.twig', self::LAYOUT));
        $html = (string) $this->visit($app, '/about')->getBody();
        self::assertStringContainsString('"v":""', $html, 'a random id per load, made by the script');
        $this->flush();
        self::assertSame([], $this->hits());

        $app = $this->reboot();
        $q = '/_s0/a?t=p&v=00000000000000aa&p=/about&l=&w=500&r=' . rawurlencode('https://duckduckgo.com/') . '&q=' . rawurlencode('?utm_source=Mail');
        $this->visit($app, $q, ['Referer' => 'http://example.org/about']);
        $this->visit($app, $q, ['Referer' => 'http://example.org/about']);   // same id: once
        $this->visit($app, '/_s0/a?t=p&v=00000000000000bb&p=/nowhere', ['Sec-Fetch-Site' => 'same-origin']);
        $this->visit($app, '/_s0/a?t=p&v=00000000000000cc&p=/about', ['Sec-Fetch-Site' => 'same-origin', 'User-Agent' => 'python-requests/2.31']);
        $this->visit($app, '/_s0/a?t=p&v=00000000000000dd&p=/about', ['Sec-Fetch-Site' => 'same-origin', 'Sec-GPC' => '1']);
        $this->visit($app, '/_s0/a?t=p&v=not-hex&p=/about', ['Sec-Fetch-Site' => 'same-origin']);
        $this->flush();

        $hits = $this->hits();
        self::assertCount(1, $hits);
        self::assertSame(['/about', 'duckduckgo.com', 'search', 'mail', 'mobile', 'b', 1],
            [$hits[0]['path'], $hits[0]['source'], $hits[0]['channel'], $hits[0]['utm_source'], $hits[0]['device'], $hits[0]['via'], (int) $hits[0]['human']]);
    }
}
