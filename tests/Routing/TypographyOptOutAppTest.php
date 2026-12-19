<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Typography off for one field, the text blocks of a template or one
 * `|markdown` call (0.55): `typography: false`. Other text stays typeset.
 */
final class TypographyOptOutAppTest extends TestCase
{
    use BootsApp;

    private const TYPED = "Jsme v\u{00A0}Praze…";
    private const PLAIN = 'Jsme v Praze...';

    private function site(?\Closure $more = null): \Slim\App
    {
        return $this->boot([], null, '<h1>{{ page.title }}</h1>'
            . '<div id="intro">{{ fields.intro }}</div><div id="raw">{{ fields.raw }}</div>'
            . '<div id="body">{{ content|raw }}</div>', function (TestSite $site) use ($more): void {
            $site->configure(['typography' => 'cs']);
            $site->write('site/templates/page.blocks.yaml', <<<'YAML'
                fields:
                  intro: { type: markdown, label: Intro }
                  raw:   { type: markdown, label: Raw, typography: false }
                YAML);
            $site->write('site/templates/blocks/note/schema.yaml', <<<'YAML'
                label: Note
                fields:
                  nice:  { type: markdown, label: Nice }
                  plain: { type: markdown, label: Plain, typography: false }
                  rows:
                    type: list
                    item:
                      cell: { type: markdown, typography: off }
                YAML);
            $site->write('site/templates/blocks/note/template.twig',
                '<p class="nice">{{ block.nice }}</p><p class="plain">{{ block.plain }}</p>'
                . '{% for r in block.rows %}<p class="cell">{{ r.cell }}</p>{% endfor %}'
                . '<p class="filter-off">{{ "Jsme v Praze..."|markdown(typography: false) }}</p>'
                . '<p class="filter-on">{{ "Jsme v Praze..."|markdown }}</p>'
                . '<p class="filter-pos">{{ "Jsme **v** Praze..."|markdown(page_path, "inline", null, false) }}</p>');
            $site->write('site/content/pages/about/page.txt', <<<'TXT'
                Title: About
                Status: published
                Intro: Jsme v Praze...
                Raw: Jsme v Praze...
                ---
                - type: text
                  body: Jsme v Praze...
                - type: note
                  nice: Jsme v Praze...
                  plain: Jsme v Praze...
                  rows:
                    - cell: Jsme v Praze...
                TXT);
            if ($more !== null) {
                $more($site);
            }
        });
    }

    private static function between(string $html, string $open, string $close): string
    {
        $start = strpos($html, $open);
        self::assertNotFalse($start, "missing $open");
        $start += strlen($open);
        return substr($html, $start, (int) strpos($html, $close, $start) - $start);
    }

    public function testFieldsBlocksAndFilterOptOut(): void
    {
        $html = (string) $this->get($this->site(), '/about')->getBody();

        // Page fields: only the switched-off one stays as typed.
        self::assertStringContainsString(self::TYPED, self::between($html, '<div id="intro">', '</div>'));
        self::assertStringContainsString(self::PLAIN, self::between($html, '<div id="raw">', '</div>'));
        // Block fields, a list sub-field, the filter.
        self::assertStringContainsString(self::TYPED, self::between($html, '<p class="nice">', '</p>'));
        self::assertStringContainsString(self::PLAIN, self::between($html, '<p class="plain">', '</p>'));
        self::assertStringContainsString(self::PLAIN, self::between($html, '<p class="cell">', '</p>'));
        self::assertStringContainsString(self::PLAIN, self::between($html, '<p class="filter-off">', '</p>'));
        self::assertStringContainsString(self::TYPED, self::between($html, '<p class="filter-on">', '</p>'));
        // Positional base / format still work beside the new argument.
        self::assertStringContainsString('Jsme <strong>v</strong> Praze...', $html);
        // The text block keeps the site's typography.
        self::assertStringContainsString('<p>' . self::TYPED . '</p>', self::between($html, '<div id="body">', '<p class="nice">'));
    }

    public function testTextBlocksOfATemplateOrTheSite(): void
    {
        $app = $this->site(function (TestSite $site): void {
            $site->write('site/templates/page.blocks.yaml', "textBlock: { typography: false }\n");
        });
        $body = self::between((string) $this->get($app, '/about')->getBody(), '<div id="body">', '<p class="nice">');
        self::assertStringContainsString('<p>' . self::PLAIN . '</p>', $body);

        // Site default in the config; a manifest `typography: true` wins.
        $app = $this->site(function (TestSite $site): void {
            $site->configure(['textBlock' => ['typography' => false]]);
        });
        $body = self::between((string) $this->get($app, '/about')->getBody(), '<div id="body">', '<p class="nice">');
        self::assertStringContainsString('<p>' . self::PLAIN . '</p>', $body);

        $app = $this->site(function (TestSite $site): void {
            $site->configure(['textBlock' => ['typography' => false]]);
            $site->write('site/templates/page.blocks.yaml', "textBlock: { typography: true }\n");
        });
        $body = self::between((string) $this->get($app, '/about')->getBody(), '<div id="body">', '<p class="nice">');
        self::assertStringContainsString('<p>' . self::TYPED . '</p>', $body);
    }

    /** A schema switch changes the cached render and Last-Modified without a cache:clear. */
    public function testSchemaSwitchIsANewCacheEntry(): void
    {
        $app   = $this->site();
        $first = $this->get($app, '/about');
        self::assertStringContainsString(self::TYPED, self::between((string) $first->getBody(), '<p class="nice">', '</p>'));
        // Served from the render cache now.
        $again = $this->get($this->reboot(null), '/about');
        self::assertSame((string) $first->getBody(), (string) $again->getBody());

        $schema = $this->site->dir . '/site/templates/blocks/note/schema.yaml';
        file_put_contents($schema, str_replace('nice:  { type: markdown, label: Nice }',
            'nice:  { type: markdown, label: Nice, typography: false }', (string) file_get_contents($schema)));
        touch($schema, time() + 10);
        clearstatcache();

        $after = $this->get($this->reboot(null), '/about');
        self::assertStringContainsString(self::PLAIN, self::between((string) $after->getBody(), '<p class="nice">', '</p>'));
        self::assertNotSame($first->getHeaderLine('Last-Modified'), $after->getHeaderLine('Last-Modified'));

        // The text block's switch in the manifest, the same way.
        $manifest = $this->site->dir . '/site/templates/page.blocks.yaml';
        file_put_contents($manifest, "\ntextBlock: { typography: false }\n", FILE_APPEND);
        touch($manifest, time() + 20);
        clearstatcache();
        $body = self::between((string) $this->get($this->reboot(null), '/about')->getBody(), '<div id="body">', '<p class="nice">');
        self::assertStringContainsString('<p>' . self::PLAIN . '</p>', $body);
    }
}
