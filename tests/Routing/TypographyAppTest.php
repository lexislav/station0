<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Config `typography`: page bodies, the `|markdown` and `|typo` filters, per language. */
final class TypographyAppTest extends TestCase
{
    use BootsApp;

    public function testPageBodyAndFiltersFollowTheLanguage(): void
    {
        $app = $this->boot([], null, '<h1>{{ page.title|typo }}</h1>{{ content|raw }}', function (TestSite $site): void {
            $site->configure(['languages' => ['cs' => [], 'en' => []], 'typography' => true]);
            $site->write('site/content/pages/about/page.txt', "Title: O \"nás\"\n---\nJsme v Praze...\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About \"us\"\n---\nWe're in Prague...\n");
        });
        $cs = (string) $this->get($app, '/about')->getBody();
        self::assertStringContainsString("<h1>O\u{00A0}„nás“</h1>", $cs);
        self::assertStringContainsString("Jsme v\u{00A0}Praze…", $cs);
        $en = (string) $this->get($this->reboot(null), '/en/about')->getBody();
        self::assertStringContainsString('<h1>About “us”</h1>', $en);
        self::assertStringContainsString('We’re in Prague…', $en);
    }

    public function testOffByDefault(): void
    {
        $app = $this->boot([], null, '<h1>{{ page.title|typo }}</h1>{{ content|raw }}', function (TestSite $site): void {
            $site->write('site/content/pages/about/page.txt', "Title: O \"nás\"\n---\nJsme v Praze...\n");
        });
        $body = (string) $this->get($app, '/about')->getBody();
        self::assertStringContainsString('<h1>O &quot;nás&quot;</h1>', $body);
        self::assertStringContainsString('Jsme v Praze...', $body);
    }
}
