<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use Station0\Service\BlockRegistry;
use Station0\Service\EntryDiff;
use Station0\Service\FieldOptions;
use Station0\Support\TextState;
use Station0\Support\FieldSchema;
use Symfony\Component\Yaml\Yaml;

/** The comparison of two versions in the words of the edit form. */
final class EntryDiffTest extends TestCase
{
    private const QUOTE = "label: Citát\nfields:\n  text: { type: textarea, label: Citát }\n  author: { type: text, label: Autor }\n  photo: { type: image, label: Fotka }\n"
        . "  big: { type: boolean, label: Velký }\n  size: { type: select, label: Velikost, options: { s: Malý, l: Velký formát } }\n"
        . "  tags: { type: select, multiple: true, label: Štítky, options: { a: Káva, b: Čaj, c: Kakao } }\n  story: { type: markdown, label: Příběh }\n";
    private const GALLERY = "label: Galerie\nfields:\n  columns: { type: number, label: Sloupců }\n  images:\n    type: list\n    label: Obrázky\n    item:\n"
        . "      src: { type: image, label: Obrázek }\n      caption: { type: text, label: Popisek }\n      alt: { type: text, label: Alt }\n";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-diff-' . bin2hex(random_bytes(6));
        foreach (['quote' => self::QUOTE, 'gallery' => self::GALLERY, 'broken' => "label: [x\n"] as $type => $schema) {
            mkdir($this->dir . '/' . $type, 0775, true);
            file_put_contents($this->dir . '/' . $type . '/schema.yaml', $schema);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function diff(string $locale = 'cs'): EntryDiff
    {
        $lang = require dirname(__DIR__, 2) . '/admin/lang/' . $locale . '.php';
        return new EntryDiff(new BlockRegistry($this->dir, Twig::create($this->dir)), new FieldOptions(), $lang);
    }

    /** Rows as indented lines: `label [kind] (was): -old- +new+`. */
    private static function lines(array $rows, string $indent = ''): string
    {
        $out = '';
        foreach ($rows as $r) {
            $html = strtr((string) $r['html'], ['<del>' => '-', '</del>' => '-', '<ins>' => '+', '</ins>' => '+']);
            $out .= $indent . $r['label'] . ($r['tag'] ? ' [' . $r['kind'] . ']' : '') . ($r['was'] !== '' ? ' (' . $r['was'] . ')' : '')
                . ($html !== '' ? ': ' . $html : '') . "\n" . self::lines($r['rows'] ?? [], $indent . '  ');
        }
        return $out;
    }

    private function body(array $before, array $after, string $locale = 'cs'): string
    {
        return self::lines($this->diff($locale)->body(Yaml::dump($before, 8), Yaml::dump($after, 8)));
    }

    private function fields(string $schema, array $before, array $after): string
    {
        return self::lines($this->diff()->entryFields(FieldSchema::normalize(Yaml::parse($schema)), $before, $after));
    }

    // ── Fields of a block ──

    public function testOnlyTheChangedFieldsOfABlockByTheirLabels(): void
    {
        $quote = ['type' => 'quote', 'text' => 'Dobrá káva nepotřebuje cukr. Potřebuje čas.', 'author' => 'Tomáš, náš pražič', 'photo' => 'a.jpg'];
        $text  = ['type' => 'text', 'body' => 'Úvod'];
        self::assertSame(
            "Blok 2 · Citát\n  Citát: Dobrá káva nepotřebuje cukr. Potřebuje -čas.-+čas a trpělivost.+\n",
            $this->body([$text, $quote], [$text, ['text' => 'Dobrá káva nepotřebuje cukr. Potřebuje čas a trpělivost.'] + $quote]),
        );
        // A second field appearing does not mark the first one.
        self::assertSame(
            "Blok 1 · Citát\n  Autor: +Jana: já+\n",
            $this->body([['type' => 'quote', 'text' => 'Pražíme']], [['type' => 'quote', 'text' => 'Pražíme', 'author' => 'Jana: já']]),
        );
    }

    public function testValuesReadLikeInTheForm(): void
    {
        self::assertSame(
            "Blok 1 · Citát\n"
            . "  Fotka: -a b.jpg- → +c.jpg+\n"
            . "  Velký: -ne- → +ano+\n"
            . "  Velikost: -Malý- → +Velký formát+\n"
            . "  Štítky: -Káva-, Čaj, +Kakao+\n",
            $this->body(
                [['type' => 'quote', 'photo' => 'a b.jpg', 'size' => 's', 'tags' => ['a', 'b'], 'story' => '- x']],
                [['type' => 'quote', 'photo' => 'c.jpg', 'big' => true, 'size' => 'l', 'tags' => ['b', 'c'], 'story' => '* x']],
            ),
        );
        self::assertStringContainsString("  Velký: -yes- → +no+\n", $this->body([['type' => 'quote', 'text' => 'x', 'big' => true]], [['type' => 'quote', 'text' => 'x']], 'en'));
        // A value that is no option any more, and one that is stored differently but reads the same.
        self::assertStringContainsString('-Malý- → +xl (nenalezeno)+', $this->body([['type' => 'quote', 'size' => 's']], [['type' => 'quote', 'size' => 'xl']]));
        self::assertStringContainsString('-/media/x/a.jpg-+a.jpg+', $this->body([['type' => 'quote', 'photo' => '/media/x/a.jpg']], [['type' => 'quote', 'photo' => 'a.jpg']]));
    }

    public function testWhatMeansNothingIsNoDifference(): void
    {
        self::assertSame('', $this->body(
            [['type' => 'gallery', 'images' => [['src' => 'a.jpg', 'alt' => 'A', 'caption' => 'x']], 'columns' => 3]],
            [['type' => 'gallery', 'columns' => '3', 'images' => [['src' => 'a.jpg', 'caption' => 'x', 'alt' => "A\n"]], 'extra' => '', 'off' => false]],
        ));
        self::assertSame([], $this->diff()->body('', "- type: text\n  body: ''\n"));
        self::assertSame([], $this->diff()->body("Hello\n", "- type: text\n  body: Hello\n"));
    }

    public function testTheTextOfATextBlockNeedsNoLabelOfItsOwn(): void
    {
        self::assertSame("Blok 1 · Text: -Old- +New+ words\n", str_replace('-+', '- +', self::lines($this->diff()->body('Old words', 'New words'))));
        self::assertSame("Blok 1 · Text\n  Text: -a-+b+\n  anchor: +top+\n", $this->body([['type' => 'text', 'body' => 'a']], [['type' => 'text', 'body' => 'b', 'anchor' => 'top']]));
    }

    // ── Lists ──

    public function testListRows(): void
    {
        $a = ['src' => 'a.jpg', 'caption' => 'Káva', 'alt' => 'Šálek'];
        $b = ['src' => 'b.jpg', 'caption' => 'Čaj', 'alt' => 'Hrnek'];
        $c = ['src' => 'c.jpg', 'caption' => 'Mlýnek', 'alt' => 'Mlýnek na kávu'];
        $g = static fn (array ...$rows): array => [['type' => 'gallery', 'images' => $rows]];
        self::assertSame(
            "Blok 1 · Galerie\n  Obrázky\n    položka 2 · b.jpg\n      Popisek: -Čaj-+Zelený čaj+\n",
            $this->body($g($a, $b, $c), $g($a, ['caption' => 'Zelený čaj'] + $b, $c)),
        );
        self::assertSame(
            "Blok 1 · Galerie\n  Obrázky\n    položka 1 [added]\n      Obrázek: +c.jpg+\n      Popisek: +Mlýnek+\n      Alt: +Mlýnek na kávu+\n    položka 2 [removed]\n      Obrázek: -b.jpg-\n      Popisek: -Čaj-\n      Alt: -Hrnek-\n",
            $this->body($g($a, $b), $g($c, $a)),
        );
        self::assertSame("Blok 1 · Galerie\n  Obrázky\n    položka 1 [moved] (položka 3): c.jpg\n", $this->body($g($a, $b, $c), $g($c, $a, $b)));
    }

    // ── Which block is which ──

    public function testAddedRemovedAndMovedBlocksLeaveTheOthersAlone(): void
    {
        $t = static fn (string $s): array => ['type' => 'text', 'body' => $s];
        $q = ['type' => 'quote', 'text' => 'Citát', 'author' => 'Eva'];
        [$x, $y, $z] = [$t('První odstavec o kávě'), $t('Druhý odstavec o čaji'), $t('Třetí odstavec o vodě')];

        self::assertSame("Blok 1 · Citát [added]\n  Citát: +Citát+\n  Autor: +Eva+\n", $this->body([$x, $y, $z], [$q, $x, $y, $z]));
        self::assertSame("Blok 2 · Text [removed]: -Druhý odstavec o čaji-\n", $this->body([$x, $y, $z], [$x, $z]));
        self::assertSame("Blok 1 · Text [moved] (Blok 3 · Text): Třetí odstavec o vodě\n", $this->body([$x, $y, $z], [$z, $x, $y]));
        // Added above + a change below: the changed one is still compared with itself.
        self::assertSame(
            "Blok 1 · Text [added]: +Nový úvod+\nBlok 3 · Text: Druhý odstavec o -čaji-+mátě+\n",
            $this->body([$x, $y, $z], [$t('Nový úvod'), $x, $t('Druhý odstavec o mátě'), $z]),
        );
        // Another type in its place.
        self::assertSame("Blok 1 · Text [removed]: -a-\nBlok 1 · Citát [added]\n  Citát: +a+\n", $this->body([$t('a')], [['type' => 'quote', 'text' => 'a']]));
        // An empty block is a change too.
        self::assertSame("Blok 2 · Citát [added]\n", $this->body([$x], [$x, ['type' => 'quote']]));
    }

    // ── Layout ──

    public function testLayoutBlocks(): void
    {
        $t = ['type' => 'text', 'body' => 'Vedle fotky'];
        $q = ['type' => 'quote', 'text' => 'Ahoj'];
        $l = static fn (array $one, array $two, array $more = []): array => $more + ['type' => 'columns', 'layout' => '1-1', 'columns' => [['blocks' => $one], ['blocks' => $two]]];
        self::assertSame(
            "Blok 1 · Rozvržení\n  Sloupce: -Dva stejné- → +Užší + širší+\n  Na mobilu nahoře: -Sloupec 1- → +Sloupec 2+\nBlok 1 · Rozvržení · sloupec 2 · Citát\n  Citát: -Ahoj-+Dobrý den+\n",
            $this->body([$l([$t], [$q])], [$l([$t], [['text' => 'Dobrý den'] + $q], ['layout' => '1-2', 'stack' => 'reverse'])]),
        );
        self::assertSame("Blok 1 · Rozvržení · sloupec 2 · Blok 2 · Text [moved] (Blok 1 · Rozvržení · sloupec 1 · Text): Vedle fotky\n",
            $this->body([$l([$t], [$q])], [$l([], [$q, $t])]));
        // Into a new layout: the block has moved, the layout is new.
        self::assertSame("Blok 1 · Rozvržení [added]\n  Sloupce: +Dva stejné+\nBlok 1 · Rozvržení · sloupec 1 · Text [moved] (Blok 1 · Text): Vedle fotky\n",
            $this->body([$t], [$l([$t], [])]));
        // A layout moved as a whole is one row.
        self::assertSame("Blok 1 · Rozvržení [moved] (Blok 3 · Rozvržení): Vedle fotky\n", $this->body([$q, $t, $l([$t], [])], [$l([$t], []), $q, $t]));
    }

    // ── Nothing is hidden ──

    public function testWhatNoSchemaDescribesIsShown(): void
    {
        self::assertSame("Blok 1 · Neznámý blok: old\n  note: -a-+b+\n  data: +– 1\nx: 'q'+\n",
            str_replace('&#039;', "'", $this->body([['type' => 'old', 'note' => 'a']], [['type' => 'old', 'note' => 'b', 'data' => ['x' => "'q'", 0 => 1]]])));
        self::assertSame("Blok 1 · broken\n  x: -1-+2+\n", $this->body([['type' => 'broken', 'x' => 1]], [['type' => 'broken', 'x' => 2]]));
        // A value that does not fit its field.
        self::assertStringContainsString('odd', $this->body([['type' => 'quote', 'text' => 'a']], [['type' => 'quote', 'text' => ['odd' => 1]]]));
        self::assertStringContainsString('Velký: +maybe+', $this->body([['type' => 'quote', 'text' => 'a']], [['type' => 'quote', 'text' => 'a', 'big' => 'maybe']]));
        // Elements that are no block, and what a layout holds besides its blocks.
        $t = ['type' => 'text', 'body' => 'a'];
        self::assertSame("Blok 2 · Část bez typu bloku [added]: +loose+\n", $this->body([$t], [$t, 'loose']));
        $l = ['type' => 'columns', 'layout' => '1-1', 'columns' => [['blocks' => [$t]], ['blocks' => []]]];
        $m = $l;
        $m['note']                    = 'n';
        $m['columns'][1]['blocks'][0] = ['body' => 'no type'];
        $m['columns'][0]['width']     = 5;
        $out = $this->body([$l], [$m]);
        foreach (['note: +n+', 'sloupec 1:', 'width: 5', 'sloupec 2:', 'body: no type'] as $part) {
            self::assertStringContainsString($part, $out);
        }
        // An unknown key inside a list row.
        self::assertStringContainsString('credit: +Eva+', $this->body(
            [['type' => 'gallery', 'images' => [['src' => 'a.jpg']]]],
            [['type' => 'gallery', 'images' => [['src' => 'a.jpg', 'credit' => 'Eva']]]],
        ));
    }

    /** Whatever the save counts as a change shows up here. */
    #[DataProvider('seeds')]
    public function testEveryChangeShows(int $seed): void
    {
        mt_srand($seed);
        $word  = static fn (): string => ['káva', 'čaj', 'a: b', "'q'", '– x', '3', 'true', 'x.jpg'][mt_rand(0, 7)];
        $block = static function () use ($word, &$block): mixed {
            return match (mt_rand(0, 7)) {
                0, 1    => ['type' => 'text', 'body' => $word() . ' ' . $word()],
                2       => ['type' => 'quote', 'text' => $word(), 'big' => mt_rand(0, 1) === 1, 'size' => ['s', 'l', 'zz'][mt_rand(0, 2)], 'tags' => ['a', $word()]],
                3, 4    => ['type' => 'gallery', 'images' => array_map(static fn (): array => ['src' => $word(), 'alt' => $word(), 'zz' => $word()], range(0, mt_rand(0, 3)))],
                5       => ['type' => 'gone', 'x' => ['y' => $word(), 'z' => [$word()]]],
                6       => $word(),
                default => ['type' => 'columns', 'layout' => ['1-1', '1-2', 'odd'][mt_rand(0, 2)], 'columns' => [['blocks' => [$block()]], ['blocks' => [$block(), $block()]]]],
            };
        };
        $diff = $this->diff();
        for ($i = 0; $i < 150; $i++) {
            $before = [['type' => 'text', 'body' => 'start'], ...array_map(static fn (): mixed => $block(), range(1, mt_rand(1, 4)))];
            $after  = $before;
            match (mt_rand(0, 3)) {
                0       => shuffle($after),
                1       => array_splice($after, mt_rand(0, count($after)), 0, [$block()]),
                2       => array_splice($after, mt_rand(0, count($after) - 1), 1),
                default => $after[mt_rand(0, count($after) - 1)] = $block(),
            };
            array_unshift($before, ['type' => 'quote', 'text' => 'head']);
            array_unshift($after, ['type' => 'quote', 'text' => 'head']);
            [$x, $y] = [Yaml::dump($before, 10), Yaml::dump($after, 10)];
            self::assertSame(TextState::same([], $x, [], $y), $diff->body($x, $y) === [], $x . "\n=>\n" . $y);
        }
    }

    /** @return iterable<array{int}> */
    public static function seeds(): iterable
    {
        yield [1];
        yield [2];
        yield [3];
    }

    // ── Pages and items ──

    public function testEntryFields(): void
    {
        $schema = "Price: { type: number, label: Cena }\nHot: { type: boolean, label: Akce }\nTags: { type: select, multiple: true, label: Štítky, options: { a: Káva, b: Čaj } }\n"
            . "Specs: { type: list, label: Vlastnosti, item: { name: { type: text, label: Název } } }\nhint: { type: info, text: x }\n";
        self::assertSame(
            "Cena: -1.5- → +2+\nAkce: -ano- → +ne+\nŠtítky: Káva, +Čaj+\nVlastnosti\n  položka 2 [added]\n    Název: +Dva+\nsynced: +x-2+\n",
            $this->fields($schema, ['price' => '1.5', 'hot' => 'true', 'tags' => 'a', 'specs' => [['name' => 'Jedna']]],
                ['price' => '2', 'hot' => false, 'tags' => ['a', 'b'], 'specs' => [['name' => 'Jedna'], ['name' => 'Dva']], 'synced' => 'x-2']),
        );
        self::assertSame('', $this->fields($schema, ['hot' => 'false'], ['tags' => []]));
        // Two options with one label are told apart by what is stored.
        self::assertSame("Rok: -Jaro (1)- → +Jaro (2)+\n", $this->fields('rok: { type: select, label: Rok, options: { 1: Jaro, 2: Jaro } }', ['rok' => '1'], ['rok' => '2']));
    }

    public function testItemBodies(): void
    {
        self::assertSame("Text: -Old-+New+\n", self::lines($this->diff()->itemBody('Old', 'New')));
        self::assertSame("Blok 1 · Citát\n  Autor: +Eva+\n", self::lines($this->diff()->itemBody("- type: quote\n  text: x\n", "- type: quote\n  text: x\n  author: Eva\n")));
    }

    public function testEscapesAndCopesWithLongPages(): void
    {
        self::assertStringContainsString('+&lt;b&gt;+', $this->body([['type' => 'quote', 'text' => 'a']], [['type' => 'quote', 'text' => '<b>']]));
        $many = array_map(static fn (int $i): array => ['type' => 'text', 'body' => 'Block number ' . $i], range(1, 260));
        $start = microtime(true);
        self::assertSame("Blok 131 · Text: Block number -131-+x+\n", $this->body($many, array_replace($many, [130 => ['type' => 'text', 'body' => 'Block number x']])));
        self::assertNotSame('', $this->body($many, array_reverse($many)));
        self::assertLessThan(5.0, microtime(true) - $start);
    }
}
