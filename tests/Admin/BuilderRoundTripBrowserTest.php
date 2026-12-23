<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;
use Symfony\Component\Yaml\Yaml;

/**
 * Open the page form, (do something,) save: the form the app renders runs in
 * headless Chrome, what its submit handler puts into `body` is posted back to
 * the app. Data the form has no input for must survive, a page without blocks
 * must be empty.
 */
final class BuilderRoundTripBrowserTest extends TestCase
{
    use BootsApp;
    use HeadlessChrome;

    private const EDIT   = '/admin/pages/about/edit';
    private const PAGE   = '/site/content/pages/about/page.txt';
    private const PAGE_EN = '/site/content/pages/about/page.en.txt';

    private const BODY = <<<'YAML'
        - type: ghost
          text: Keep me
          rows: [{ a: 1 }, two]
        - type: quote
          id: q1
          text: Words
          author: Ann
          odd: typo field
          style: { tone: dark }
          points:
            - { label: One, icon: star }
            - { label: Two }
        - type: text
          anchor: intro
          body: Hello
        - type: columns
          layout: 1-2
          stack: reverse
          theme: sand
          columns:
            - class: narrow
              blocks:
                - { type: quote, text: Left, id: q2 }
                - { type: ghost, text: Nested }
            - blocks:
                - { type: text, body: Right, anchor: right }
        - type: gallery
          title: Off the palette
        YAML;

    private function site(array $languages = []): void
    {
        $this->boot([], Role::ADMIN, null, function (TestSite $site) use ($languages): void {
            if ($languages !== []) {
                $site->configure(['languages' => $languages]);
            }
            $site->write('site/templates/blocks/text/schema.yaml', "label: Text\nfields:\n  body: { type: textarea, label: Text }\n");
            $site->write('site/templates/blocks/quote/schema.yaml', <<<'YAML'
                label: Quote
                fields:
                  text: { type: text, label: Text }
                  author: { type: text, label: Author }
                  odd: { type: txet, label: Unknown field type }
                  points:
                    type: list
                    label: Points
                    item:
                      label: { type: text, label: Label }
                YAML);
            $site->write('site/templates/blocks/quote/template.twig', '<q>{{ block.text }}</q>');
            $site->write('site/templates/blocks/gallery/schema.yaml', "label: Gallery\nfields:\n  title: { type: text, label: Title }\n");
            $site->write('site/templates/blocks/gallery/template.twig', '<div>{{ block.title }}</div>');
            $site->write('site/templates/page.blocks.yaml', "allowedBlocks: [text, quote, columns]\n");
            $site->write('site/templates/other.twig', '{{ content|raw }}');
            $site->write('site/templates/other.blocks.yaml', "allowedBlocks: [text]\n");
        });
    }

    private function content(string $body, string $file = self::PAGE): void
    {
        $this->site->write(ltrim($file, '/'), "Title: About\nStatus: published\n---\n" . $body . "\n");
    }

    /** What the form at $url posts as `body` after $js ran in it. */
    private function posted(string $html, string $js = ''): string
    {
        $assets = 'file://' . dirname(__DIR__, 2) . '/admin/assets/';
        $html = (string) preg_replace('#(src|href)="/admin/assets/([^"?]+)[^"]*"#', '$1="' . $assets . '$2"', $html);
        $run = self::signedInStub() . '<script>window.confirm = () => true;'
            . 'window.addEventListener("submit", e => { e.preventDefault(); const p = document.createElement("pre"); p.id = "result";'
            . 'p.textContent = JSON.stringify(document.getElementById("body-field").value); document.body.append(p); });'
            . 'window.addEventListener("load", () => { const form = document.getElementById("body-field").form; form.noValidate = true;'
            . $js . '; form.requestSubmit(); });</script>';
        $this->site->write('form.html', str_replace('</body>', $run . '</body>', $html));
        $dom = $this->dumpDom('file://' . $this->site->dir . '/form.html');
        self::assertSame(1, preg_match('~<pre id="result">(.*?)</pre>~s', $dom, $m), 'the form did not submit');
        return json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Open, run $js, save; the stored body. */
    private function openAndSave(string $js = '', string $query = '', string $file = self::PAGE): string
    {
        $html = (string) $this->get($this->reboot(), self::EDIT . $query)->getBody();
        $body = $this->posted($html, $js);
        $res  = $this->post($this->reboot(), '/admin/pages/about/update' . $query, [
            'title' => 'About', 'slug' => 'about', 'visibility_status' => 'published', 'body' => $body,
        ] + ($query === '' ? ['template' => 'page'] : []), self::EDIT . $query);
        self::assertSame(302, $res->getStatusCode());
        return trim(explode("---\n", (string) file_get_contents($this->site->dir . $file), 2)[1] ?? '');
    }

    private const REMOVE_ALL = 'document.querySelectorAll("#block-list > .block-item > .block-header .block-remove").forEach(b => b.click())';

    public function testUntouchedDataSurvivesASave(): void
    {
        $this->site();
        $this->content(self::BODY);
        $saved = Yaml::parse($this->openAndSave());

        $expected = Yaml::parse(self::BODY);
        $expected[3]['columns'][0]['blocks'][0] += ['author' => '', 'points' => []]; // inputs left empty
        self::assertEquals($expected, $saved);
        self::assertSame(array_keys($expected[1]), array_keys($saved[1]), 'keys stay in their order');
    }

    public function testInputsWinOverTheKeptData(): void
    {
        $this->site();
        $this->content(self::BODY);
        $saved = Yaml::parse($this->openAndSave(<<<'JS'
            const q = document.querySelector('#block-list > [data-type="quote"]');
            q.querySelector('[data-field="author"]').value = '';
            q.querySelectorAll('.list-item-remove')[1].click();
            q.querySelector('[data-subfield="label"]').value = '';
            document.querySelector('.layout-stack-opt[data-stack=""]').click();
            document.querySelector('.col [data-field="text"]').value = '';
            JS));

        self::assertSame('', $saved[1]['author']);
        self::assertSame([['label' => '', 'icon' => 'star']], $saved[1]['points']);
        self::assertSame('q1', $saved[1]['id']);
        self::assertArrayNotHasKey('stack', $saved[3], 'the stack order switched back');
        self::assertSame('sand', $saved[3]['theme']);
        self::assertSame('', $saved[3]['columns'][0]['blocks'][0]['text']);
        self::assertSame('q2', $saved[3]['columns'][0]['blocks'][0]['id']);
    }

    public function testATemplateSwitchKeepsTheData(): void
    {
        $this->site();
        $this->content(self::BODY);
        $there = $this->posted((string) $this->get($this->reboot(), self::EDIT)->getBody());
        $form  = fn (string $template, string $body): string => (string) $this->post($this->reboot(), '/admin/pages/about/update', [
            'title' => 'About', 'slug' => 'about', 'visibility_status' => 'published',
            'template' => $template, 'retemplate' => '1', 'body' => $body,
        ], self::EDIT)->getBody();

        $html = $form('other', $there);
        self::assertTrue(str_contains($html, 'class="block-item is-unsupported" data-type="quote"'), 'not offered by the new template');
        $back = $this->posted($form('page', $this->posted($html)));
        self::assertEquals(Yaml::parse($there), Yaml::parse($back));
    }

    public function testSharedFieldsStayOutOfTheTranslation(): void
    {
        $this->site(['cs' => [], 'en' => []]);
        $this->site->write('site/templates/blocks/quote/schema.yaml', <<<'YAML'
            label: Quote
            fields:
              text: { type: text, label: Text }
              author: { type: text, label: Author, translate: false }
              points:
                type: list
                label: Points
                item:
                  src: { type: text, label: Source, translate: false }
                  label: { type: text, label: Label }
            YAML);
        $this->content(<<<'YAML'
            - type: quote
              text: Slova
              author: Ann
              id: cs
              points:
                - { src: a, label: Jedna, icon: star }
                - { src: b, label: Dva, icon: moon }
            YAML);
        $this->content(<<<'YAML'
            - type: quote
              text: Words
              id: en
              points:
                - { label: One, note: mine }
                - { label: Two, icon: sun }
            YAML, self::PAGE_EN);

        $saved = Yaml::parse($this->openAndSave('document.querySelector(\'[data-field="text"]\').value = ""', '?lang=en', self::PAGE_EN));
        self::assertEquals([[
            'type' => 'quote', 'text' => '', 'id' => 'en',
            'points' => [['label' => 'One', 'note' => 'mine'], ['label' => 'Two', 'icon' => 'sun']],
        ]], $saved, 'shared values and the default rows\' own keys are not copied');
    }

    public function testRemovingEveryBlockEmptiesThePage(): void
    {
        $this->site();
        $this->content(self::BODY);
        self::assertSame('', str_replace("\n", '', $this->openAndSave('document.querySelector(".is-layout")?.remove();' . self::REMOVE_ALL)));

        $html = (string) $this->get($this->reboot(), self::EDIT)->getBody();
        self::assertStringContainsString('class="page-builder is-empty"', $html);
        self::assertSame('<h1>About</h1>', (string) $this->get($this->reboot(null), '/about')->getBody());
    }

    public function testRemovingEveryBlockOfATranslationEmptiesThatLanguageOnly(): void
    {
        $this->site(['cs' => [], 'en' => []]);
        $this->content("- type: text\n  body: Ahoj");
        $this->content("- type: text\n  body: Hello", self::PAGE_EN);
        self::assertSame('[]', $this->openAndSave(self::REMOVE_ALL, '?lang=en', self::PAGE_EN));

        self::assertSame('<h1>About</h1>', (string) $this->get($this->reboot(null), '/en/about')->getBody());
        self::assertStringContainsString('Ahoj', (string) $this->get($this->reboot(null), '/about')->getBody());
        // Still empty after another save.
        self::assertSame('[]', $this->openAndSave('', '?lang=en', self::PAGE_EN));

        // Nothing to say "empty" against: the translation goes on following the default.
        $this->content('');
        self::assertSame('', $this->openAndSave('', '?lang=en', self::PAGE_EN));
    }
}
