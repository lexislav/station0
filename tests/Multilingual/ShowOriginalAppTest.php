<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * "Show original" on translation tabs (@admin/_original.twig): the default
 * language's value under each translatable input of pages and collection
 * items; blocks matched by index + type; shared fields get none.
 */
final class ShowOriginalAppTest extends TestCase
{
    use BootsApp;

    private function app(): App
    {
        return $this->boot([], Role::ADMIN, null, function (TestSite $site): void {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/templates/page.blocks.yaml', <<<YAML
                fields:
                  subtitle: { type: text, label: Subtitle }
                  price: { type: number, label: Price, translate: false }
                  intro: { type: markdown, label: Intro, format: inline }
                  size: { type: select, label: Size, options: { s: Malá, l: Velká } }
                  note: { type: textarea, label: Note }
                  hint: { type: info, label: Hint, text: Help }
                YAML);
            $site->write('site/templates/blocks/gallery/schema.yaml', <<<YAML
                label: Gallery
                fields:
                  title: { type: text, label: Title }
                  images:
                    type: list
                    label: Images
                    item:
                      src: { type: image, label: Image, translate: false }
                      alt: { type: text, label: Alt }
                YAML);
            $site->write('site/templates/blocks/gallery/template.twig', '{{ block.title }}');
            $site->write('site/templates/blocks/quote/schema.yaml', "label: Quote\nfields:\n  text: { type: text, label: Text }\n");
            $site->write('site/templates/blocks/quote/template.twig', '{{ block.text }}');

            $site->write('site/content/pages/about/page.txt', <<<TXT
                Title: O nás
                Metatitle: O nás | Firma
                Status: published
                Subtitle: Podtitulek
                Price: 120
                Intro: Jsme **malá** firma
                Size: l
                ---
                - type: text
                  body: "Úvodní **text**"
                - type: gallery
                  title: Galerie
                  images:
                    - { src: a.jpg, alt: Áčko }
                    - { src: b.jpg, alt: Béčko }
                TXT);
            $site->write('site/content/pages/about/page.en.txt', <<<TXT
                Title: About
                Subtitle: Subtitle
                ---
                - type: text
                  body: Intro text
                - type: gallery
                  title: Gallery
                  images:
                    - { alt: A }
                TXT);

            // No shared block fields ⇒ free structure: blocks out of step by type.
            $site->write('site/content/pages/story/page.txt', "Title: Příběh\nStatus: published\n---\n- type: quote\n  text: Citát\n- type: text\n  body: Konec\n- type: quote\n  text: Druhý\n");
            $site->write('site/content/pages/story/page.en.txt', "Title: Story\n---\n- type: text\n  body: End\n- type: quote\n  text: Quote\n- type: quote\n  text: Second\n");

            $site->write('site/content/collections/products/_collection.yaml', <<<YAML
                label: Products
                fields:
                  price: { type: number, label: Price, translate: false }
                  subtitle: { type: text, label: Subtitle, required: true }
                  story: { type: markdown, label: Story }
                YAML);
            $site->write('site/content/collections/products/chair/item.txt', "Title: Židle\nStatus: published\nPrice: 100\nSubtitle: Dřevěná\nStory: Z *dubu*\n---\nSedátko\n");
            $site->write('site/content/collections/products/chair/item.en.txt', "Title: Chair\nSubtitle: Wooden\n---\nA seat\n");
        });
    }

    /**
     * References in the form: [where ⇒ text], where = the field's data-field /
     * name in its cell, `block<i>:<field>` inside a block, `title` / `metatitle`.
     *
     * @return array<string, string>
     */
    private static function refs(string $html): array
    {
        $doc = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $out = [];
        foreach ($doc->querySelectorAll('[data-orig-ref]') as $ref) {
            $text = trim(preg_replace('/\s+/u', ' ', (string) $ref->querySelector('.orig-ref-value')?->textContent));
            $cell = $ref->closest('.fcell, .field, .list-item, .block-item, .edit-section, #title-field');
            $key  = '?';
            if ($ref->previousElementSibling?->matches('.edit-title') || $ref->closest('#title-field') !== null) {
                $key = 'title';
            } elseif ($ref->closest('.edit-section') !== null && $ref->closest('.block-fields') === null) {
                $key = 'metatitle';
            } elseif ($ref->closest('.collection-body') !== null) {
                $key = 'body';
            } else {
                $input = $cell?->querySelector('[data-subfield], [data-field], [name]');
                $name  = $input?->getAttribute('data-subfield') ?? $input?->getAttribute('data-field') ?? $input?->getAttribute('name') ?? '?';
                $block = $ref->closest('.block-item');
                $row   = $ref->closest('.list-item');
                if ($row !== null) {
                    $index = 0;
                    for ($r = $row->previousElementSibling; $r !== null; $r = $r->previousElementSibling) {
                        $index += $r->matches('.list-item') ? 1 : 0;
                    }
                    $name = $index . '.' . $name;
                }
                $key = ($block !== null ? 'block' . $block->getAttribute('data-block-id') . ':' : '') . $name;
            }
            self::assertArrayNotHasKey($key, $out, 'one reference per input: ' . $key);
            $out[$key] = $text;
        }
        return $out;
    }

    public function testPageTranslationShowsTheDefaultValues(): void
    {
        $res  = $this->get($this->app(), '/admin/pages/about/edit?lang=en');
        self::assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertStringContainsString('data-orig-toggle', $html);

        $refs = self::refs($html);
        self::assertSame('O nás', $refs['title']);
        self::assertSame('O nás | Firma', $refs['metatitle']);
        self::assertSame('Podtitulek', $refs['subtitle']);
        self::assertSame('Jsme malá firma', $refs['intro'], 'markdown rendered');
        self::assertStringContainsString('<strong>malá</strong>', $html);
        self::assertSame('Velká', $refs['size'], 'select: the option label');
        self::assertSame('(empty)', $refs['note']);
        self::assertArrayNotHasKey('price', $refs, '`translate: false` field: no reference');
        self::assertArrayNotHasKey('hint', $refs);

        // Blocks by index + type: text body rendered, gallery title + alts by row.
        self::assertSame('Úvodní text', $refs['block0:body']);
        self::assertSame('Galerie', $refs['block1:title']);
        self::assertSame('Áčko', $refs['block1:0.alt']);
        self::assertSame('Béčko', $refs['block1:1.alt'], 'shared list follows the default rows');
        self::assertArrayNotHasKey('block1:0.src', $refs, 'shared image: no reference');
    }

    public function testBlocksOfAnotherTypeAtTheIndexGetNoReference(): void
    {
        $refs = self::refs((string) $this->get($this->app(), '/admin/pages/story/edit?lang=en')->getBody());
        self::assertSame('Příběh', $refs['title']);
        self::assertArrayNotHasKey('block0:body', $refs, 'text vs quote at index 0');
        self::assertArrayNotHasKey('block1:text', $refs, 'quote vs text at index 1');
        self::assertSame('Druhý', $refs['block2:text'], 'same type at index 2');
    }

    public function testDefaultTabHasNoReferences(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/about/edit')->getBody();
        self::assertStringNotContainsString('data-orig-ref', $html);
        self::assertStringNotContainsString('data-orig-toggle', $html);
        $item = (string) $this->get($this->reboot(Role::ADMIN), '/admin/collections/products/chair/edit')->getBody();
        self::assertStringNotContainsString('data-orig-ref', $item);
    }

    public function testCollectionItemTranslationShowsTheDefaultValues(): void
    {
        $res = $this->get($this->app(), '/admin/collections/products/chair/edit?lang=en');
        self::assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertStringContainsString('data-orig-toggle', $html);

        $refs = self::refs($html);
        self::assertSame('Židle', $refs['title']);
        self::assertSame('Dřevěná', $refs['subtitle']);
        self::assertSame('Z dubu', $refs['story']);
        self::assertStringContainsString('<em>dubu</em>', $html);
        self::assertSame('Sedátko', $refs['body']);
        self::assertArrayNotHasKey('price', $refs, '`translate: false` field: no reference');
    }

    public function testRefusedTranslationSaveKeepsTheReferences(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/collections/products/chair/update?lang=en', [
            'title' => 'Chair', 'subtitle' => '', 'body' => 'A seat', 'visibility_status' => 'published',
        ], '/admin/collections/products/chair/edit?lang=en');
        self::assertSame(422, $res->getStatusCode());
        self::assertSame('Dřevěná', self::refs((string) $res->getBody())['subtitle']);
    }
}
