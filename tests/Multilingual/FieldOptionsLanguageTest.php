<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use PHPUnit\Framework\TestCase;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentRepository;
use Station0\Service\FieldOptions;
use Station0\Service\Languages;

/** `options_from` labels in the admin's language; values and the offered set stay language-independent. */
final class FieldOptionsLanguageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-fol-' . bin2hex(random_bytes(6));
        $files = [
            'collections/products/chair/item.txt'     => "Title: Židle\nStatus: published\nSort: 1\n---\n",
            'collections/products/chair/item.en.txt'  => "Title: Chair\nStatus: draft\n---\n",
            'collections/products/table/item.txt'     => "Title: Stůl\nStatus: published\nSort: 2\n---\n",
            'pages/page.txt'                          => "Title: Domů\nStatus: published\n---\n",
            'pages/blog/page.txt'                     => "Title: Články\nStatus: published\n---\n",
            'pages/blog/page.en.txt'                  => "Title: Articles\n---\n",
            'pages/blog/post/page.txt'                => "Title: Příspěvek\nStatus: published\n---\n",
        ];
        foreach ($files as $path => $content) {
            @mkdir(dirname($this->dir . '/' . $path), 0775, true);
            file_put_contents($this->dir . '/' . $path, $content);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function options(string $lang, string $from, array $extra = []): array
    {
        $languages = new Languages(['cs' => [], 'en' => []]);
        $fo = new FieldOptions(
            new CollectionRepository($this->dir . '/collections', $languages),
            new ContentRepository($this->dir . '/pages', null, null, $languages),
            $lang,
        );
        $field = $fo->resolveFields([['name' => 'x', 'type' => 'select', 'options_from' => $from] + $extra])[0];
        return array_column(array_filter($field['options'], fn ($o) => $o['value'] !== ''), 'label', 'value');
    }

    public function testCollectionLabelsInTheAdminLanguage(): void
    {
        self::assertSame(['chair' => 'Židle', 'table' => 'Stůl'], $this->options('', 'collection:products'));
        self::assertSame(['chair' => 'Chair', 'table' => 'Stůl'], $this->options('en', 'collection:products'),
            'a draft translation still labels a live item; untranslated items keep the default title');
    }

    public function testPageLabelsInTheAdminLanguage(): void
    {
        self::assertSame(['/blog/post' => 'Příspěvek (Articles)'],
            $this->options('en', 'pages:/blog', ['option_label' => '{title} ({parent_title})']));
        self::assertSame(['/blog/post' => 'Příspěvek (Články)'],
            $this->options('', 'pages:/blog', ['option_label' => '{title} ({parent_title})']));
    }
}
