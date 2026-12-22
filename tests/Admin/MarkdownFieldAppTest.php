<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * `type: markdown` fields end to end: the rich-text editor in the page /
 * block / collection forms, storage as Markdown, rendering to HTML in
 * templates (images resolved, `|markdown` idempotent, `.markdown` = source),
 * list sub-fields, the publish check and search text.
 */
final class MarkdownFieldAppTest extends TestCase
{
    use BootsApp;

    private const TEMPLATE = '<h1>{{ page.title }}</h1>'
        . '<div id="intro">{{ fields.intro }}</div>'
        . '<div id="filtered">{{ fields.intro|markdown }}</div>'
        . '<pre id="source">{{ fields.intro.markdown }}</pre>'
        . '<p id="empty">{% if fields.note %}set{% else %}empty{% endif %}</p>'
        . '{% for s in fields.steps %}<li>{{ s.text }}</li>{% endfor %}'
        . '{{ content|raw }}'
        . '{% for p in child_pages("/blog") %}<i>{{ page_fields(p).intro }}</i>{% endfor %}'
        . '{% if query.q is defined %}{% for r in search(query.q).results %}<r>{{ r.snippet|raw }}</r>{% endfor %}{% endif %}';

    private function app(?\Closure $more = null): App
    {
        return $this->boot([], \Delight\Auth\Role::ADMIN, self::TEMPLATE, function (TestSite $site) use ($more): void {
            $site->write('site/templates/page.blocks.yaml', <<<'YAML'
                fields:
                  intro: { type: markdown, label: Intro, required: true }
                  note:  { type: markdown, label: Note }
                  steps:
                    type: list
                    label: Steps
                    item:
                      text: { type: markdown, label: Text }
                YAML);
            $site->write('site/templates/blocks/callout/schema.yaml', "label: Callout\nfields:\n  body: { type: markdown, label: Body }\n");
            $site->write('site/templates/blocks/callout/template.twig', '<aside>{{ block.body }}</aside>');
            $site->write('site/content/pages/about/page.txt', <<<'TXT'
                Title: About
                Status: published
                Intro: |
                  **Bold** start ![team](team.jpg)

                  Second <b>para</b>
                Steps:
                  - text: "*first*"
                ---
                - type: callout
                  body: "## Inside ![x](x.png)"
                TXT);
            $site->write('site/content/pages/blog/post/page.txt', "Title: Post\nStatus: published\nIntro: Child _text_\n---\nPost\n");
            $site->write('site/content/collections/products/_collection.yaml', <<<'YAML'
                label: Products
                fields:
                  story: { type: markdown, label: Story }
                YAML);
            $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\nStory: Old **story**\n---\n");
            if ($more) {
                $more($site);
            }
        });
    }

    private function file(string $path): string
    {
        return (string) file_get_contents($this->site->dir . '/site/content/' . $path);
    }

    private static function between(string $html, string $id, string $tag = 'div'): string
    {
        self::assertSame(1, preg_match('#<' . $tag . ' id="' . $id . '">(.*?)</' . $tag . '>#s', $html, $m), $id);
        return $m[1];
    }

    public function testPageFieldsRenderAsHtml(): void
    {
        $html = (string) $this->get($this->app(), '/about')->getBody();

        $intro = self::between($html, 'intro');
        self::assertStringContainsString('<p><strong>Bold</strong> start <img src="/media/about/team.jpg" alt="team" /></p>', $intro);
        self::assertStringContainsString('&lt;b&gt;para&lt;/b&gt;', $intro, 'raw HTML escaped, like text blocks');
        self::assertSame($intro, self::between($html, 'filtered'), '|markdown leaves the rendered value alone');
        self::assertStringContainsString('**Bold** start ![team](team.jpg)', self::between($html, 'source', 'pre'));
        self::assertStringContainsString('<p id="empty">empty</p>', $html, 'an empty field is falsy');
        self::assertStringContainsString('<li><p><em>first</em></p>' . "\n" . '</li>', $html, 'list sub-field');
        self::assertStringContainsString('<aside><h2>Inside <img src="/media/about/x.png" alt="x" /></h2>', $html, 'block field');
    }

    public function testPageFieldsOfOtherPages(): void
    {
        $html = (string) $this->get($this->app(), '/blog')->getBody();
        self::assertStringContainsString('<i><p>Child <em>text</em></p>', $html);
    }

    public function testSearchIndexesTheTextNotTheMarkup(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('no pdo_sqlite');
        }
        $html = (string) $this->get($this->app(), '/blog?q=bold')->getBody();
        if (!str_contains($html, '<r>')) {
            self::markTestSkipped('no FTS5');
        }
        self::assertStringNotContainsString('**', $html);
        self::assertMatchesRegularExpression('#<r>[^<]*<mark>Bold</mark> start#', $html);
    }

    public function testPageFormShowsTheEditor(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/about/edit')->getBody();
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="full">\s*<textarea data-field="intro" hidden data-required>\*\*Bold\*\* start#', $html);
        self::assertMatchesRegularExpression('#<textarea data-field="body" hidden>\#\# Inside#', $html, 'block field');
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="full" data-lazy data-empty="[^"]+" data-edit="[^"]+">\s*<textarea data-subfield="text" hidden>\*first\*</textarea>\s*<div class="md-editor"></div>#', $html, 'list rows: lazy editor');
        self::assertStringContainsString('/assets/markdown-field.js?v=', $html);
        self::assertStringContainsString('Station0Markdown.init(document, markdownOpts)', $html);
        self::assertStringContainsString('Station0Markdown.init(blockEl, markdownOpts)', $html, 'new blocks');
    }

    public function testListSubFieldsGetALazyEditorAndKeepTheirValues(): void
    {
        $app = $this->app(function (TestSite $site): void {
            $site->write('site/templates/faq.twig', '{% for q in fields.items %}<dt>{{ q.question }}</dt><dd>{{ q.answer }}</dd><em>{{ q.note }}</em>{% endfor %}');
            $site->write('site/templates/faq.blocks.yaml', <<<'YAML'
                fields:
                  items:
                    type: list
                    label: Questions
                    item:
                      question: { type: text, label: Question }
                      answer:   { type: markdown, label: Answer, format: basic, required: true }
                      note:     { type: markdown, label: Note, images: true }
                YAML);
            $site->write('site/content/pages/faq/faq.txt', <<<'TXT'
                Title: FAQ
                Status: published
                Items:
                  - question: One
                    answer: "**First** answer"
                    note: ""
                  - question: Two
                    answer: "- a\n- b"
                ---
                TXT);
        });
        $form = '/admin/pages/faq/edit';
        $html = (string) $this->get($app, $form)->getBody();

        // Server-rendered rows: the format / images of the sub-field, lazy, required kept.
        self::assertSame(2, preg_match_all('#<div class="md-field" data-format="basic" data-lazy [^>]*>\s*<textarea data-subfield="answer" hidden data-required>#', $html));
        self::assertSame(2, preg_match_all('#<div class="md-field" data-format="full" data-images data-lazy [^>]*>\s*<textarea data-subfield="note" hidden>#', $html));
        self::assertStringContainsString('data-empty="Empty — click to write"', $html);
        self::assertDoesNotMatchRegularExpression('#data-subfield="(answer|note)" rows=#', $html, 'no plain textarea');
        // JS-built rows: the same markup from the item fields (format, images), init + destroy.
        self::assertStringContainsString('&quot;format&quot;&#x3A;&quot;basic&quot;', $html);
        self::assertStringContainsString('&quot;images&quot;&#x3A;true', $html);
        self::assertStringContainsString("} else if (sf.type === 'markdown') {", $html);
        self::assertStringContainsString('${mdAttrs(sf)} data-lazy', $html);
        self::assertStringContainsString('Station0Markdown.init(div, markdownOpts)', $html, 'new rows');
        self::assertStringContainsString('Station0Markdown.destroy(row);', $html, 'removed rows');

        // Reordered rows post in their new order (collectFields() reads the textareas).
        $res = $this->post($app, '/admin/pages/faq/update', [
            'title' => 'FAQ', 'slug' => 'faq', 'template' => 'faq', 'visibility_status' => 'published',
            'fields' => json_encode(['items' => [
                ['question' => 'Two', 'answer' => "- a\n- b", 'note' => '*n*'],
                ['question' => 'One', 'answer' => '**First** answer', 'note' => ''],
            ]]),
        ], $form);
        self::assertSame(302, $res->getStatusCode());
        $page = (string) $this->get($this->reboot(), '/faq')->getBody();
        self::assertMatchesRegularExpression('#<dt>Two</dt><dd><ul>\s*<li>a</li>\s*<li>b</li>\s*</ul>\s*</dd><em><p><em>n</em></p>\s*</em><dt>One</dt><dd><p><strong>First</strong> answer</p>#', $page);

        // Publishing with an empty required markdown sub-field is refused.
        $res = $this->post($this->reboot(), '/admin/pages/faq/update', [
            'title' => 'FAQ', 'slug' => 'faq', 'template' => 'faq', 'visibility_status' => 'published',
            'fields' => json_encode(['items' => [['question' => 'Q', 'answer' => " \n"]]]),
        ], $form);
        self::assertSame(422, $res->getStatusCode());
    }

    public function testTextBlocksAndFieldsShareOneEditor(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/about/edit')->getBody();
        // One implementation: text blocks are made by the same module as markdown fields.
        self::assertStringNotContainsString('new toastui.Editor', $html);
        self::assertStringContainsString('Station0Markdown.create(editorDiv, {', $html);
        self::assertStringContainsString('format: textFormat,', $html);
        self::assertStringContainsString('tools: textTools,', $html);
        self::assertStringContainsString('const textFormat = "full";', $html);
        self::assertStringContainsString('const textTools = null;', $html);
        self::assertStringContainsString('images: textImages,', $html);
        // Heading picker labels in the admin language.
        self::assertStringContainsString('const editorI18n = {"style":"Text style","paragraph":"Paragraph","heading":"Heading %d","breaksNote":"This text has line breaks', $html);
        self::assertStringContainsString('i18n: editorI18n', $html);

        $collection = (string) $this->get($this->app(), '/admin/collections/products/chair/edit')->getBody();
        self::assertStringNotContainsString('new toastui.Editor', $collection);
        self::assertStringContainsString('i18n: {"style":"Text style","paragraph":"Paragraph","heading":"Heading %d","breaksNote":', $collection);
        self::assertStringContainsString('Station0Markdown.syncTheme(dark())', $collection);

        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/assets/markdown-field.js');
        self::assertSame(1, substr_count($js, 'new toastui.Editor('), 'the one place an editor is made');
        self::assertStringNotContainsString('innerHTML', $js, 'the picker builds its DOM without HTML strings');
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+=/', $js, 'no inline handlers (admin CSP)');
    }

    public function testFormatRestrictsTheEditorAndTheRenderedHtml(): void
    {
        $app = $this->app(function (TestSite $site): void {
            $site->write('site/templates/news.twig', '<div id="perex">{{ fields.perex }}</div><pre id="src">{{ fields.perex.markdown }}</pre>'
                . '<div id="short">{{ fields.short }}</div>{{ content|raw }}'
                . '<div id="story">{{ collection_item("products", "chair").extra.story|markdown(format: "inline") }}</div>');
            $site->write('site/templates/news.blocks.yaml', <<<'YAML'
                fields:
                  perex: { type: markdown, label: Perex, format: inline }
                  short: { type: markdown, label: Short, format: Basic }
                  odd:   { type: markdown, label: Odd, format: [inline] }
                  pics:  { type: markdown, label: Pics, images: true }
                  nopic: { type: markdown, label: No pics, format: inline, images: true }
                  off:   { type: markdown, label: Off, images: "false" }
                YAML);
            $site->write('site/templates/blocks/note/schema.yaml', "label: Note\nfields:\n  body: { type: markdown, label: Body, format: inline }\n");
            $site->write('site/templates/blocks/note/template.twig', '<aside id="note">{{ block.body }}</aside>');
            $site->write('site/content/pages/news/news.txt', <<<'TXT'
                Title: News
                Status: published
                Perex: |
                  ## Hand-written **heading**

                  Text ![team](team.jpg) and [link](https://example.com).

                  - one
                Short: |
                  # Head

                  - one
                ---
                - type: note
                  body: "## Inside ![x](x.png)"
                TXT);
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\nfields:\n  story: { type: markdown, label: Story, format: inline }\n");
            $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\nStory: |\n  # Old **story**\n---\n");
        });

        $html = (string) $this->get($app, '/news')->getBody();
        self::assertSame("<p>Hand-written <strong>heading</strong></p>\n<p>Text  and <a href=\"https://example.com\">link</a>.</p>\n<p>one</p>\n",
            self::between($html, 'perex'));
        self::assertStringContainsString('## Hand-written **heading**', self::between($html, 'src', 'pre'), 'source unchanged');
        self::assertSame("<p>Head</p>\n<ul>\n<li>one</li>\n</ul>\n", self::between($html, 'short'), 'basic keeps lists');
        self::assertStringContainsString('<aside id="note"><p>Inside </p>', $html, 'block field');
        self::assertSame("<p>Old <strong>story</strong></p>\n", self::between($html, 'story'), '|markdown(format: …)');

        $form = (string) $this->get($this->reboot(), '/admin/pages/news/edit')->getBody();
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="inline">\s*<textarea data-field="perex"#', $form);
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="basic">\s*<textarea data-field="short"#', $form);
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="full">\s*<textarea data-field="odd"#', $form, 'invalid ⇒ full, no images');
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="full" data-images>\s*<textarea data-field="pics"#', $form);
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="inline">\s*<textarea data-field="nopic"#', $form, 'images only with full');
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="full">\s*<textarea data-field="off"#', $form);
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="inline">\s*<textarea data-field="body" hidden>\#\# Inside#', $form, 'block field');
        self::assertStringContainsString('"skipped":"', $form, 'paste message for left-out images');

        $item = (string) $this->get($this->reboot(), '/admin/collections/products/chair/edit')->getBody();
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="inline">\s*<textarea id="f-story"#', $item);
    }

    public function testSaveStoresMarkdownAndChecksRequiredWhenPublishing(): void
    {
        $app  = $this->app();
        $form = '/admin/pages/about/edit';
        $base = ['title' => 'About', 'slug' => 'about', 'template' => 'page', 'body' => 'About'];

        $res = $this->post($app, '/admin/pages/about/update',
            $base + ['visibility_status' => 'published', 'fields' => json_encode(['intro' => "  \n"])], $form);
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('<strong>Intro</strong>', (string) $res->getBody());

        $res = $this->post($this->reboot(), '/admin/pages/about/update',
            $base + ['visibility_status' => 'published', 'fields' => json_encode(['intro' => "# Head\r\n\r\n- one\n- two\n\n"])], $form);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString("Intro: |-\n  # Head\n\n  - one\n  - two\n", $this->file('pages/about/page.txt'));
    }

    public function testCollectionFormLoadsTheEditorOnlyForMarkdownFields(): void
    {
        $app  = $this->app();
        $form = '/admin/collections/products/chair/edit';
        $html = (string) $this->get($app, $form)->getBody();
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="full">\s*<textarea id="f-story" name="story" hidden>Old \*\*story\*\*</textarea>#', $html);
        self::assertStringContainsString('/assets/vendor/toastui-editor-all.min.js', $html);
        self::assertStringContainsString('/assets/markdown-field.js?v=', $html);

        $res = $this->post($app, '/admin/collections/products/chair/update',
            ['title' => 'Chair', 'slug' => 'chair', 'visibility_status' => 'published', 'story' => "New\n\n**story**"], $form);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString("Story: |-\n  New\n\n  **story**\n", $this->file('collections/products/chair/item.txt'));

        $plain = $this->app(function (TestSite $site): void {
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\nfields:\n  story: { type: textarea, label: Story }\n");
        });
        $html = (string) $this->get($plain, $form)->getBody();
        self::assertStringNotContainsString('toastui-editor-all.min.js', $html);
        self::assertStringNotContainsString('md-field', $html);
    }

    public function testTextBlockHasNoImageButtonUnlessTurnedOn(): void
    {
        $pics = function (TestSite $site): void {
            $site->write('site/content/pages/pics/page.txt', "Title: Pics\nStatus: published\n---\nText ![a photo](photo.jpg)\n");
        };
        $app = $this->app($pics);
        self::assertStringContainsString('const textImages = false;', (string) $this->get($app, '/admin/pages/pics/edit')->getBody());
        self::assertStringContainsString('alt="a photo"', (string) $this->get($app, '/pics')->getBody(), 'stored images still render');

        $site = $this->app(function (TestSite $site) use ($pics): void {
            $pics($site);
            $site->configure(['textBlock' => ['images' => true]]);
        });
        self::assertStringContainsString('const textImages = true;', (string) $this->get($site, '/admin/pages/pics/edit')->getBody(), 'site config');

        $manifest = $this->app(function (TestSite $site) use ($pics): void {
            $pics($site);
            $site->write('site/templates/page.blocks.yaml', "textBlock: { images: true }\n");
        });
        self::assertStringContainsString('const textImages = true;', (string) $this->get($manifest, '/admin/pages/pics/edit')->getBody(), 'template manifest');
    }

    public function testToolsNarrowAFieldsToolbarAndRender(): void
    {
        $app = $this->app(function (TestSite $site): void {
            $site->write('site/templates/news.twig', '<div id="perex">{{ fields.perex }}</div>'
                . '<div id="story">{{ collection_item("products", "chair").extra.story|markdown(format: "inline", tools: ["bold"]) }}</div>{{ content|raw }}');
            $site->write('site/templates/news.blocks.yaml', <<<'YAML'
                fields:
                  perex: { type: markdown, label: Perex, format: inline, tools: [bold, italic, link] }
                  wide:  { type: markdown, label: Wide, format: inline, tools: [heading, bold, table] }
                  junk:  { type: markdown, label: Junk, tools: [nope] }
                  pics:  { type: markdown, label: Pics, images: true, tools: [bold, image] }
                  nopic: { type: markdown, label: No pics, images: true, tools: [bold] }
                YAML);
            $site->write('site/templates/blocks/note/schema.yaml', "label: Note\nfields:\n  body: { type: markdown, label: Body, format: inline, tools: [italic] }\n");
            $site->write('site/templates/blocks/note/template.twig', '<aside id="note">{{ block.body }}</aside>');
            $site->write('site/content/pages/news/news.txt', <<<'TXT'
                Title: News
                Status: published
                Perex: |
                  **Bold**, _it_, ~~gone~~, `code` and [link](https://example.com).
                ---
                - type: note
                  body: "**b** _i_"
                TXT);
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\nfields:\n  story: { type: markdown, label: Story, tools: [bold, link] }\n");
            $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\nStory: **b** _i_\n---\n");
        });

        $html = (string) $this->get($app, '/news')->getBody();
        self::assertSame("<p><strong>Bold</strong>, <em>it</em>, gone, code and <a href=\"https://example.com\">link</a>.</p>\n",
            self::between($html, 'perex'));
        self::assertStringContainsString('<aside id="note"><p>b <em>i</em></p>', $html, 'block field');
        self::assertSame("<p><strong>b</strong> i</p>\n", self::between($html, 'story'), '|markdown(…, tools: […])');

        $form = (string) $this->get($this->reboot(), '/admin/pages/news/edit')->getBody();
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="inline" data-tools="bold italic link">\s*<textarea data-field="perex"#', $form);
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="inline" data-tools="heading bold table">\s*<textarea data-field="wide"#', $form,
            'the editor narrows to the format itself');
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="full">\s*<textarea data-field="junk"#', $form, 'nothing valid = no option');
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="full" data-tools="bold image" data-images>\s*<textarea data-field="pics"#', $form);
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="full" data-tools="bold">\s*<textarea data-field="nopic"#', $form, 'image not listed');
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="inline" data-tools="italic">\s*<textarea data-field="body"#', $form, 'block field');
        self::assertStringContainsString('const tools = Station0Markdown.toolsOf(sf.tools);', $form, 'JS-built list rows');

        $item = (string) $this->get($this->reboot(), '/admin/collections/products/chair/edit')->getBody();
        self::assertMatchesRegularExpression('#<div class="md-field" data-format="full" data-tools="bold link">\s*<textarea id="f-story"#', $item);
    }

    public function testTextBlockToolsFromConfigAndManifest(): void
    {
        $text = function (TestSite $site): void {
            $site->write('site/content/pages/mag/page.txt', "Title: Mag\nStatus: published\n---\n# Head\n\n**b** ~~s~~ `c`\n\n| A | B |\n|---|---|\n| 1 | 2 |\n");
        };

        $site = $this->app(function (TestSite $site) use ($text): void {
            $text($site);
            $site->configure(['textBlock' => ['tools' => ['heading', 'bold', 'italic', 'link', 'quote', 'ul', 'ol']]]);
        });
        $form = (string) $this->get($site, '/admin/pages/mag/edit')->getBody();
        self::assertStringContainsString('const textTools = ["heading","bold","italic","quote","ul","ol","link"];', $form, 'site config, in toolbar order');
        self::assertStringContainsString('const textFormat = "full";', $form);
        $html = (string) $this->get($this->reboot(), '/mag')->getBody();
        self::assertStringContainsString("<h1>Head</h1>\n<p><strong>b</strong> s c</p>\n<p>A B</p>", $html, 'render follows the tools');

        $manifest = $this->app(function (TestSite $site) use ($text): void {
            $text($site);
            $site->configure(['textBlock' => ['tools' => ['heading', 'bold']]]);
            $site->write('site/templates/page.blocks.yaml', "textBlock: { format: basic, tools: [bold, strike, table] }\n");
        });
        $form = (string) $this->get($manifest, '/admin/pages/mag/edit')->getBody();
        self::assertStringContainsString('const textTools = ["bold","strike","table"];', $form, 'the manifest wins');
        self::assertStringContainsString('const textFormat = "basic";', $form);
        $html = (string) $this->get($this->reboot(), '/mag')->getBody();
        self::assertStringContainsString("<p>Head</p>\n<p><strong>b</strong> <del>s</del> c</p>\n<p>A B</p>", $html, 'basic has no table, tools never widen');
    }
}
