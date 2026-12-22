<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * What the page form renders for data it has no input for, and a stored `[]`
 * body (the browser half: BuilderRoundTripBrowserTest).
 */
final class BuilderKeptDataAppTest extends TestCase
{
    use BootsApp;

    private function form(string $body): string
    {
        $app = $this->boot([], prepare: function (TestSite $site) use ($body): void {
            foreach (['quote', 'gallery'] as $type) {
                $site->write("site/templates/blocks/{$type}/schema.yaml", "label: {$type}\nfields:\n  text: { type: text, label: Text }\n");
                $site->write("site/templates/blocks/{$type}/template.twig", '{{ block.text }}');
            }
            $site->write('site/templates/page.blocks.yaml', "allowedBlocks: [text, quote]\n");
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n{$body}\n");
        });
        $res = $this->get($app, '/admin/pages/about/edit');
        self::assertSame(200, $res->getStatusCode());
        return (string) $res->getBody();
    }

    public function testATypeWithoutASchemaIsALockedPlaceholder(): void
    {
        $html = $this->form("- type: ghost\n  text: Keep </script> me");
        self::assertStringContainsString('class="block-item is-unsupported" data-type="ghost"', $html);
        self::assertStringContainsString('class="block-raw">{"type":"ghost","text":"Keep \u003C\/script\u003E me"}</script>', $html);
        self::assertStringContainsString('Unknown block: ghost', $html);
        self::assertStringContainsString('The site no longer has this type of block', $html);
    }

    public function testATypeTheTemplateDoesNotOfferSaysSo(): void
    {
        $html = $this->form("- type: gallery\n  text: Photos");
        self::assertStringContainsString('class="block-item is-unsupported" data-type="gallery"', $html);
        self::assertStringContainsString('class="block-raw">{"type":"gallery","text":"Photos"}</script>', $html);
        self::assertStringContainsString('This template does not offer this block', $html);
    }

    public function testUndeclaredKeysTravelWithTheBlock(): void
    {
        $html = $this->form("- type: quote\n  text: A\n  id: q1\n- type: quote\n  text: B");
        self::assertStringContainsString('class="block-raw">{"type":"quote","text":"A","id":"q1"}</script>', $html);
        self::assertSame(1, substr_count($html, 'class="block-raw"'), 'only where there is something to keep');
        self::assertStringNotContainsString('is-unsupported" data-type', $html);
    }

    public function testAStoredEmptyListIsAnEmptyPage(): void
    {
        $html = $this->form('[]');
        self::assertStringContainsString('class="page-builder is-empty"', $html);
        self::assertSame('<h1>About</h1>', (string) $this->get($this->reboot(null), '/about')->getBody());
    }
}
