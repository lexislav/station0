<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Service\ContentHistory;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Opening a form and saving it untouched makes no version: the real forms in
 * headless Chrome, everything they post sent back to the app — for content
 * written by hand, which the first save rewrites most.
 */
final class HistoryUnchangedBrowserTest extends TestCase
{
    use BootsApp;
    use HeadlessChrome;

    private const FIELDS = <<<'YAML'
          subtitle: { type: text, label: Subtitle }
          intro: { type: textarea, label: Intro }
          story: { type: markdown, label: Story }
          price: { type: number, label: Price }
          hot: { type: boolean, label: Hot }
          size: { type: select, label: Size, options: [s, m], placeholder: Pick }
          tags: { type: select, label: Tags, multiple: true, options: [a, b, c] }
        YAML;

    private const META = "Story: |\n  Some *words*\\\n  after a break\n\n  * one\n  * two\nIntro: |\n  First\n\n  Second\nprice: 1.5\nTags:\n  - a\n  - c\nSynced: x-1\n";

    private function site(): void
    {
        $this->boot([], Role::ADMIN, null, function (TestSite $site): void {
            $site->configure(['languages' => ['cs' => ['label' => 'Čeština'], 'en' => ['label' => 'English']]]);
            $fields = "fields:\n" . self::FIELDS . "\n";
            $rows   = "  rows:\n    type: list\n    label: Rows\n    item:\n      name: { type: text, label: Name }\n      note: { type: markdown, label: Note }\n";
            $site->write('site/templates/page.blocks.yaml', $fields . $rows . "allowedBlocks: [text, quote, columns]\n");
            $site->write('site/templates/blocks/text/schema.yaml', "label: Text\nfields:\n  body: { type: textarea, label: Text }\n");
            $site->write('site/templates/blocks/quote/schema.yaml', "label: Quote\n" . $fields . $rows);
            $site->write('site/templates/blocks/quote/template.twig', '<q>{{ block.subtitle }}</q>');
            $site->write('site/content/pages/about/page.txt', "sort: 4\nTitle: About: us\nStatus: published\n" . self::META
                . "Rows:\n  - name: One\n  - name: Two\n    note: '*x*'\n---\n* a\n* b\n\nText with __bold__\\\nnext line\n\n| A | B |\n|---|---|\n| 1 | 2 |\n");
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: published\n---\n- body: Hello\n- type: quote\n  subtitle: Hi\n  rows: [{ name: One }]\n- type: columns\n  layout: 1-2\n  columns:\n    - blocks: [{ type: text, body: Left }]\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About\nSubtitle: Sub\n---\n");
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\n" . $fields);
            $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\n" . self::META . "---\n* a\n* b\n");
            $site->write('site/content/collections/products/chair/item.en.txt', "Title: Chair EN\nStatus: published\n---\nText\n");
        });
    }

    /** All fields the form at $url posts when it is submitted untouched. */
    private function posted(string $url, string $js): array
    {
        $html   = (string) $this->get($this->reboot(), $url)->getBody();
        $assets = 'file://' . dirname(__DIR__, 2) . '/admin/assets/';
        $html   = (string) preg_replace('#(src|href)="/admin/assets/([^"?]+)[^"]*"#', '$1="' . $assets . '$2"', $html);
        $run    = self::signedInStub() . '<script>window.addEventListener("submit", e => { e.preventDefault(); const p = document.createElement("pre"); p.id = "result";'
            . 'p.textContent = JSON.stringify([...new FormData(e.target)]); document.body.append(p); });'
            . 'window.addEventListener("load", () => setTimeout(() => { const form = document.querySelector("form.page-edit"); form.noValidate = true;'
            . $js . '; form.requestSubmit(); }, 300));</script>';
        $this->site->write('form.html', str_replace('</body>', $run . '</body>', $html));
        $dom = $this->dumpDom('file://' . $this->site->dir . '/form.html');
        self::assertSame(1, preg_match('~<pre id="result">(.*?)</pre>~s', $dom, $m), 'the form did not submit');
        $query = '';
        foreach (json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR) as [$name, $value]) {
            if (!str_starts_with($name, 'csrf_')) {
                $query .= '&' . rawurlencode($name) . '=' . rawurlencode((string) $value);
            }
        }
        parse_str($query, $data);
        return $data;
    }

    private function saveThroughTheForm(string $base, string $query, string $js = ''): void
    {
        $data = $this->posted($base . '/edit' . $query, $js);
        $res  = $this->post($this->reboot(), $base . '/update' . $query, $data);
        self::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
    }

    public function testUntouchedFormsMakeNoVersion(): void
    {
        $this->site();
        foreach ([
            ['/admin/pages/about', '', 'pages/about/page.txt', ''],
            ['/admin/pages/blog', '', 'pages/blog/page.txt', ''],
            ['/admin/pages/about', '?lang=en', 'pages/about/page.txt', 'en'],
            ['/admin/collections/products/chair', '', 'collections/products/chair/item.txt', ''],
            ['/admin/collections/products/chair', '?lang=en', 'collections/products/chair/item.txt', 'en'],
        ] as [$base, $query, $file, $lang]) {
            $path   = $this->site->dir . '/site/content/' . $file;
            $stored = $lang === '' ? $path : substr($path, 0, -4) . '.' . $lang . '.txt';
            $before = (string) file_get_contents($stored);
            $this->saveThroughTheForm($base, $query);
            $this->saveThroughTheForm($base, $query);
            $after = (string) file_get_contents($stored);
            self::assertNotSame($before, $after, 'the form rewrites the file');
            $history = $this->container->get(ContentHistory::class);
            self::assertSame([], $history->versions($path, $lang), "{$base}{$query}:\n{$before}\n→\n{$after}");
        }

        // One changed input is a version.
        $this->saveThroughTheForm('/admin/pages/about', '', 'document.querySelector(\'[data-field="subtitle"]\').value = "New"');
        self::assertCount(1, $this->container->get(ContentHistory::class)->versions($this->site->dir . '/site/content/pages/about/page.txt'));
    }
}
