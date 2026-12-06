<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Seo;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;

/** The `seo` plugin's admin settings: the AI crawler toggles (ai.training, ai.search). */
final class SeoSettingsAppTest extends TestCase
{
    use BootsApp;

    private const FORM = '/admin/seo/settings';

    private function app(array $options = []): App
    {
        return $this->boot(['seo' => $options + ['canonicalBase' => 'https://example.com']], Role::ADMIN);
    }

    public function testAiTogglesChangeRobotsTxt(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, self::FORM)->getBody();
        self::assertStringContainsString('<h1>Search &amp; AI</h1>', $html);
        self::assertMatchesRegularExpression('/name="settings\[ai\.training\]" value="1" checked>/', $html);
        self::assertStringContainsString('Off blocks the crawlers that collect pages for model training', $html);

        $res = $this->post($app, self::FORM, ['settings' => ['ai.training' => '0', 'ai.search' => '1']], self::FORM);
        self::assertSame(303, $res->getStatusCode());
        self::assertSame("ai.training: false\n", substr((string) file_get_contents($this->site->dir . '/site/content/_plugins/seo.yaml'), -19));

        $app = $this->reboot(null);
        $txt = (string) $this->get($app, '/robots.txt')->getBody();
        self::assertStringContainsString("User-agent: GPTBot\nDisallow: /", $txt);
        self::assertStringContainsString('ai-train=no', $txt);
        self::assertStringNotContainsString('OAI-SearchBot', $txt);
        self::assertSame(200, $this->get($app, '/.well-known/tdmrep.json')->getStatusCode());
    }

    public function testConfigLocksTheToggle(): void
    {
        $app  = $this->app(['ai' => ['search' => false]]);
        $html = (string) $this->get($app, self::FORM)->getBody();
        self::assertMatchesRegularExpression('/name="settings\[ai\.search\]" value="1" disabled>/', $html);   // off, read-only
        self::assertStringContainsString('Set in site/config.php', $html);

        $this->post($app, self::FORM, ['settings' => ['ai.training' => '0', 'ai.search' => '1']], self::FORM);
        $txt = (string) $this->get($this->reboot(null), '/robots.txt')->getBody();
        self::assertStringContainsString("User-agent: OAI-SearchBot\nDisallow: /", $txt);   // config still wins
        self::assertStringContainsString("User-agent: GPTBot\nDisallow: /", $txt);          // saved setting applied
    }
}
