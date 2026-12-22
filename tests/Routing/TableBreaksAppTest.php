<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** `<br>` in a table cell is a line break on the page; all other raw HTML stays escaped. */
final class TableBreaksAppTest extends TestCase
{
    use BootsApp;

    private const TABLE = "| a<BR />b | n |\n| --- | --- |\n| c<br>**d<br/>e** | <b>x</b> <br class=\"y\"> `<br>` |\n\nout<br>side\n";

    /** @return array<string, array{array<string, mixed>}> */
    public static function configs(): array
    {
        return ['plain' => [[]], 'typography' => [['typography' => 'cs']]];
    }

    /** @param array<string, mixed> $config */
    #[\PHPUnit\Framework\Attributes\DataProvider('configs')]
    public function testBreaksInCellsOnly(array $config): void
    {
        $app = $this->boot([], null, '{{ content|raw }}<aside>{{ page.extra.note|markdown(format: "inline") }}</aside>', function (TestSite $site) use ($config): void {
            $site->configure($config);
            $site->write('site/content/pages/about/page.txt', "Title: T\nNote: |\n  | p<br>q |\n  | --- |\n---\n" . self::TABLE);
        });
        $html = (string) $this->get($app, '/about')->getBody();

        self::assertMatchesRegularExpression('~<th>a<br />\s*b</th>~', $html);
        self::assertMatchesRegularExpression('~<td>c<br />\s*<strong>d<br />\s*e</strong></td>~', $html);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;br class=', $html, 'a <br> with attributes is not ours');
        self::assertStringContainsString('<code>&lt;br&gt;</code>', $html);
        self::assertStringContainsString('out&lt;br&gt;side', $html, 'outside a table as before');
        self::assertMatchesRegularExpression('~<aside><p>p<br />\s*q</p>~', $html, 'a table the format does not allow');
    }
}
