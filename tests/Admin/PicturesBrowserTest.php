<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Pictures stored next to a page in the shared text editor: shown from their
 * `/media/…` address, saved as the reference that was typed.
 * tests/js/browser/pictures.html = the real ToastUI bundle; the other tests
 * run the forms the app renders, in a headless Chrome (skipped without one).
 */
final class PicturesBrowserTest extends TestCase
{
    use BootsApp;
    use HeadlessChrome;

    public function testShownFromTheirAddressSavedAsTyped(): void
    {
        $rows = $this->rows($this->dumpDom('file://' . dirname(__DIR__) . '/js/browser/pictures.html'));

        $this->assertGreaterThan(900, count($rows));
        $this->assertSame([], array_values(array_filter($rows, static fn (array $r): bool => !$r['ok'])));
    }

    private function rows(string $dom): array
    {
        $this->assertSame(1, preg_match('~<pre id="result">(.*?)</pre>~s', $dom, $m), 'no result from Chrome');
        $rows = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        $this->assertIsArray($rows, $m[1]);
        return $rows;
    }

    private function site(): void
    {
        $this->boot([], Role::ADMIN, null, function (TestSite $site): void {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/templates/page.blocks.yaml', <<<'YAML'
                allowedBlocks: [text, steps, columns]
                fields:
                  intro: { type: markdown, label: Intro }
                YAML);
            $site->write('site/templates/blocks/text/schema.yaml', "label: Text\nfields:\n  body: { type: textarea, label: Text }\n");
            $site->write('site/templates/blocks/steps/schema.yaml', <<<'YAML'
                label: Steps
                fields:
                  rows:
                    type: list
                    label: Rows
                    item:
                      text: { type: markdown, label: Text }
                YAML);
            $site->write('site/templates/blocks/steps/template.twig', '');
            $page = <<<'TXT'
                Title: Page
                Status: published
                Intro: Intro ![a](intro.jpg)
                ---
                - type: text
                  body: "Text ![b](<my text.jpg>)"
                - type: steps
                  rows:
                    - text: "Row ![c](row.jpg)"
                - type: columns
                  layout: 1-1
                  columns:
                    - blocks: [{ type: text, body: "Column ![d](column.jpg)" }]
                    - blocks: []
                TXT;
            $site->write('site/content/pages/page.txt', $page);
            $site->write('site/content/pages/blog/trip/page.txt', $page);
            $site->write('site/content/pages/blog/trip/page.en.txt', $page);
            $site->write('site/content/collections/people/_collection.yaml', "label: People\nfields:\n  bio: { type: markdown, label: Bio }\n");
            $site->write('site/content/collections/people/ann/item.txt', "Title: Ann\nStatus: published\nBio: Bio ![a](ann.jpg)\n---\n");
        });
    }

    /** Opens the form at $url, every lazy editor too: the pictures shown, and whether that made it look changed. */
    private function open(string $url): array
    {
        $html = (string) $this->get($this->reboot(), $url)->getBody();
        $assets = 'file://' . dirname(__DIR__, 2) . '/admin/assets/';
        $html = (string) preg_replace('#(src|href)="/admin/assets/([^"?]+)[^"]*"#', '$1="' . $assets . '$2"', $html);
        $this->site->write('form.html', str_replace('</body>', self::signedInStub() . <<<'HTML'
            <script>
            window.addEventListener('load', () => setTimeout(() => {
                document.querySelectorAll('.md-preview, .block-lazy').forEach(el => el.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true })));
                setTimeout(() => {
                    const p = document.createElement('pre');
                    p.id = 'result';
                    p.textContent = JSON.stringify({
                        shown: [...document.querySelectorAll('.ProseMirror img[alt]:not([alt=""])')].map(i => i.getAttribute('src')),
                        clean: document.getElementById('save-btn').disabled,
                    });
                    document.body.append(p);
                }, 300);
            }, 100));
            </script></body>
            HTML, $html));
        return $this->rows($this->dumpDom('file://' . $this->site->dir . '/form.html'));
    }

    public function testEveryEditorOfTheFormsShowsThem(): void
    {
        $this->site();
        $all = static fn (string $base): array => ["$base/intro.jpg", "$base/my%20text.jpg", "$base/row.jpg", "$base/column.jpg"];

        foreach ([
            '/admin/pages/~/edit'                   => $all('/media/~'),
            '/admin/pages/blog/trip/edit'           => $all('/media/blog/trip'),
            '/admin/pages/blog/trip/edit?lang=en'   => $all('/media/blog/trip'),
            '/admin/collections/people/ann/edit'    => ['/media/_collections/people/ann/ann.jpg'],
        ] as $url => $want) {
            $got = $this->open($url);
            $this->assertEqualsCanonicalizing($want, $got['shown'], $url);
            $this->assertTrue($got['clean'], $url . ' looks changed');
        }
        // Not saved yet: nowhere to take a picture from.
        $this->assertSame([], $this->open('/admin/pages/new')['shown']);
        $this->assertStringContainsString("mediaBase: \"\"", (string) $this->get($this->reboot(), '/admin/collections/people/new')->getBody());
    }
}
