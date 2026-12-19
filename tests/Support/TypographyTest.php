<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;
use PHPUnit\Framework\TestCase;
use Station0\Support\Typography;

/** Language rules of `typography` (Support\Typography). ⍽ = NBSP, · = narrow NBSP in expectations. */
final class TypographyTest extends TestCase
{
    private static function show(string $s): string
    {
        return str_replace([Typography::NBSP, Typography::NNBSP], ['⍽', '·'], $s);
    }

    private function md(Typography $t, string $markdown, string $lang): string
    {
        $env = new Environment(['html_input' => 'escape']);
        $env->addExtension(new CommonMarkCoreExtension());
        $env->addExtension(new GithubFlavoredMarkdownExtension());
        $doc = (new MarkdownParser($env))->parse($markdown);
        $t->document($doc, $lang);
        return self::show(trim((new HtmlRenderer($env))->renderDocument($doc)->getContent()));
    }

    private function typo(array|bool|string $setting, array $site = []): Typography
    {
        $t = Typography::fromConfig(['typography' => $setting], $site);
        self::assertNotNull($t);
        return $t;
    }

    public function testCzech(): void
    {
        $t = $this->typo('cs');
        self::assertSame('Řekl „ahoj“ a⍽v⍽Praze koupil 5⍽kg za 100⍽Kč (25⍽%).', self::show($t->text('Řekl "ahoj" a v Praze koupil 5 kg za 100 Kč (25 %).', '')));
        self::assertSame('Dne 1.⍽1. 2026 a⍽5.⍽května⍽– viz §⍽5 a⍽č.⍽12…', self::show($t->text('Dne 1. 1. 2026 a 5. května - viz § 5 a č. 12...', '')));
        self::assertSame('Rock’n’roll a⍽‚jednoduché‘', self::show($t->text("Rock'n'roll a 'jednoduché'", '')));
        // Never adds a space the editor did not type.
        self::assertSame('5% a⍽5kg', self::show($t->text('5% a 5kg', '')));
    }

    public function testCzechGroupsNumbersByDefault(): void
    {
        $t = $this->typo('cs');
        self::assertSame('Cena 1⍽250⍽000⍽Kč, 10⍽000 lidí', self::show($t->text('Cena 1250000 Kč, 10000 lidí', '')));
        // Spaces the editor typed between digit groups become non-breaking.
        self::assertSame('1⍽500⍽Kč, 12⍽345,50⍽Kč, volejte 777⍽123⍽456', self::show($t->text('1 500 Kč, 12 345,50 Kč, volejte 777 123 456', '')));
        // Four digits, years, dates, versions, codes and times stay as typed.
        self::assertSame('Rok 2026, 1.⍽5. 2026, verze 1.2.3, #12345, abc12345, 10:30, PSČ 110 00', self::show($t->text('Rok 2026, 1. 5. 2026, verze 1.2.3, #12345, abc12345, 10:30, PSČ 110 00', '')));
        // Numbers after identifier words are never grouped.
        self::assertSame('PSČ 11000, IČO: 12345678, DIČ CZ12345678, tel.⍽777123456, č. ú. 1234567890', self::show($t->text('PSČ 11000, IČO: 12345678, DIČ CZ12345678, tel. 777123456, č. ú. 1234567890', '')));
        // Opt-out, and other languages stay opt-in.
        self::assertSame('Cena 1250000⍽Kč', self::show($this->typo(['cs' => ['numbers' => false]])->text('Cena 1250000 Kč', '')));
        self::assertSame('1250000 and 1 500', self::show($this->typo('en')->text('1250000 and 1 500', '')));
        self::assertSame('1,250,000', self::show($this->typo(['en' => ['numbers' => true]])->text('1250000', '')));
    }

    public function testMarkdownLeavesCodeAndUrlsAlone(): void
    {
        $t = $this->typo('cs');
        self::assertSame(
            '<p>„<em>Zvýrazněno</em>“ a⍽v⍽<em>Praze</em> i⍽<code>kód &quot;x&quot; v Praze</code> a⍽<a href="https://x.cz/a...b">https://x.cz/a...b</a></p>',
            $this->md($t, '"*Zvýrazněno*" a v *Praze* i `kód "x" v Praze` a <https://x.cz/a...b>', ''),
        );
        self::assertSame("<pre><code>&quot;a&quot; v Praze...\n</code></pre>", $this->md($t, "```\n\"a\" v Praze...\n```", ''));
        // A node ending in a one-letter word's letter is not that word.
        self::assertSame('<p>Pole <code>s</code> in a⍽<em>v</em> nich</p>', $this->md($t, 'Pole `s` in a *v* nich', ''));
        self::assertSame('<p><a href="https://x.cz">Odkaz „sem“</a></p>', $this->md($t, '[Odkaz "sem"](https://x.cz)', ''));
    }

    public function testOtherLanguages(): void
    {
        $t = $this->typo(true, ['cs', 'en', 'fr', 'de', 'pl', 'ru']);
        self::assertSame('She said “don’t” and ‘yes’⍽– ok…', self::show($t->text("She said \"don't\" and 'yes' - ok...", 'en')));
        self::assertSame('Il a dit «·bonjour·»⍽: vraiment·? Oui·! À 10:30', self::show($t->text('Il a dit "bonjour" : vraiment? Oui! À 10:30', 'fr')));
        self::assertSame('Er sagte „Hallo“⍽– gut.', self::show($t->text('Er sagte "Hallo" - gut.', 'de')));
        self::assertSame('Powiedział „tak” i⍽w⍽domu', self::show($t->text('Powiedział "tak" i w domu', 'pl')));
        self::assertSame('Он сказал «да» и⍽в⍽доме⍽— всё', self::show($t->text('Он сказал "да" и в доме - всё', 'ru')));
    }

    public function testConfigForms(): void
    {
        self::assertNull(Typography::fromConfig([]));
        self::assertNull(Typography::fromConfig(['typography' => true]));            // monolingual without `locale`
        self::assertNotNull(Typography::fromConfig(['typography' => true, 'locale' => 'cs_CZ'])?->rules(''));
        $t = $this->typo(['cs' => true, 'en' => false], ['cs', 'en']);
        self::assertNotNull($t->rules('cs'));
        self::assertNull($t->rules('en'));
        self::assertSame('"x"', $t->text('"x"', 'en'));
        $t = $this->typo(['cs' => ['quotes' => '»«›‹', 'dashes' => false, 'words' => false]]);
        self::assertSame('»x« v - y', $t->text('"x" v - y', ''));
        self::assertNotSame($t->signature(''), $this->typo('cs')->signature(''));
        self::assertNull(Typography::fromConfig(['typography' => 'xx']));             // unknown language, no options
    }

    public function testFieldSwitch(): void
    {
        self::assertTrue(Typography::allows([]));
        self::assertTrue(Typography::allows(['typography' => true]));
        self::assertTrue(Typography::allows(['typography' => 'maybe']));   // not a switch
        foreach ([false, 'false', 'off', 'no', 0, '0'] as $off) {
            self::assertFalse(Typography::allows(['typography' => $off]), var_export($off, true));
        }
    }
}
