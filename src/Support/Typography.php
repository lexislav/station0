<?php

declare(strict_types=1);

namespace Station0\Support;

use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;

/**
 * Language-aware typography of rendered text (config `typography`, off by
 * default): typographic quotes, non-breaking spaces (one-letter words,
 * number + unit, ordinals and dates, `§ 5`), spaced dashes, ellipsis,
 * optional digit grouping and French spacing before `; : ! ?`.
 *
 * Applied at render time — stored content keeps what the editor typed.
 * `document()` walks the CommonMark AST between parsing and rendering and
 * touches only `Text` nodes, so code, URLs, raw HTML and autolinks stay as
 * they are; `text()` is the same for a plain string (Twig `|typo`).
 *
 * Rules are deliberately conservative: apart from French punctuation
 * spacing they only turn existing spaces into non-breaking ones and never
 * insert a space where the editor wrote none.
 */
final class Typography
{
    public const NBSP  = "\u{00A0}";
    public const NNBSP = "\u{202F}";

    /** Option keys a language entry may set (see docs/typography.md). */
    public const OPTIONS = ['quotes', 'nbsp', 'words', 'dashes', 'ellipsis', 'numbers', 'punctuation'];

    /**
     * Built-in rules per base language code. `quotes` = 4 characters:
     * double open, double close, single open, single close. `words` =
     * one-letter words bound to the next word. `dash` = the dash a spaced
     * hyphen becomes. `group` = digit group separator; `numbers` = grouping
     * on by default (cs, sk), elsewhere off unless configured; `ids` = words
     * whose number is never grouped (postcodes, company IDs, phones).
     */
    public const LANGUAGES = [
        'cs' => ['quotes' => '„“‚‘', 'words' => 'aiksouvz', 'ordinals' => true, 'abbr' => 'č|čl|odst|písm|obr|tab|kap|str|s|r|tel', 'dash' => '–', 'group' => self::NBSP, 'numbers' => true, 'ids' => 'PSČ|IČO?|DIČ|IČ DPH|tel|mob|č\. ?ú'],
        'sk' => ['quotes' => '„“‚‘', 'words' => 'aiksouvz', 'ordinals' => true, 'abbr' => 'č|čl|ods|písm|obr|tab|kap|str|s|r|tel', 'dash' => '–', 'group' => self::NBSP, 'numbers' => true, 'ids' => 'PSČ|IČO?|DIČ|IČ DPH|tel|mob|č\. ?ú'],
        'pl' => ['quotes' => '„”«»', 'words' => 'aiouwz', 'abbr' => 'nr|s|str|ust|pkt|tel|ul|rys|tab', 'dash' => '–', 'group' => self::NBSP],
        'de' => ['quotes' => '„“‚‘', 'ordinals' => true, 'abbr' => 'Nr|S|Abs|Tel|Abb|Tab|Kap', 'dash' => '–', 'group' => self::NNBSP],
        'fr' => ['quotes' => '«»“”', 'abbr' => 'n°|p|art|tél|fig|chap', 'dash' => '–', 'group' => self::NNBSP, 'punctuation' => true],
        'en' => ['quotes' => '“”‘’', 'abbr' => 'No|p|pp|fig|ch|Tel', 'dash' => '–', 'group' => ','],
        'es' => ['quotes' => '«»“”', 'abbr' => 'n\.?º|pág|tel|fig|cap', 'dash' => '–', 'group' => self::NBSP],
        'it' => ['quotes' => '«»“”', 'abbr' => 'n|pag|tel|fig|cap', 'dash' => '–', 'group' => self::NNBSP],
        'pt' => ['quotes' => '“”‘’', 'abbr' => 'n\.?º|pág|tel|fig|cap', 'dash' => '–', 'group' => self::NBSP],
        'nl' => ['quotes' => '“”‘’', 'abbr' => 'nr|blz|tel|fig|hfst', 'dash' => '–', 'group' => '.'],
        'hu' => ['quotes' => '„”»«', 'words' => 'as', 'dash' => '–', 'group' => self::NBSP],
        'ru' => ['quotes' => '«»„“', 'words' => 'авикосуя', 'abbr' => 'с|стр|рис|табл|гл|тел|№', 'dash' => '—', 'group' => self::NBSP],
        'uk' => ['quotes' => '«»„“', 'words' => 'авзійоу', 'abbr' => 'с|стор|рис|табл|розд|тел|№', 'dash' => '—', 'group' => self::NBSP],
        'sv' => ['quotes' => '””’’', 'abbr' => 'nr|s|tel|fig|kap', 'dash' => '–', 'group' => self::NBSP],
        'da' => ['quotes' => '»«›‹', 'abbr' => 'nr|s|tlf|fig|kap', 'dash' => '–', 'group' => '.'],
        'fi' => ['quotes' => '””’’', 'abbr' => 'nro|s|puh|kuva|luku', 'dash' => '–', 'group' => self::NBSP],
    ];

    /** Units and currencies bound to the number before them (`5 kg`, `100 Kč`). */
    private const UNITS = 'Kč|CZK|EUR|USD|GBP|PLN|HUF|zł|Ft|€|\$|£|%|‰|°C|°F|°|'
        . 'km|m|cm|mm|µm|m²|m³|km²|ha|kg|g|mg|t|l|ml|dl|cl|hl|'
        . 'h|hod|min|s|ms|kB|MB|GB|TB|kb|Mb|Gb|B|W|kW|kWh|MW|MWh|V|kV|A|mA|mAh|Hz|kHz|MHz|GHz|'
        . 'px|pt|dpi|ks|mil|mld|tis|Mio|Mrd';

    /** Characters after which a straight quote opens. */
    private const OPENING_CONTEXT = '/^$|[\s\x{00A0}\x{202F}(\[{\/\-–—„‚«‹»›“‘]$/u';

    /** @var array<string, array<string, mixed>> resolved options per configured code */
    private array $rules = [];

    /**
     * @param array<string, array<string, mixed>|bool>|list<string> $languages code ⇒ true / options
     * @param string $single language used when the site has none (monolingual: '' ⇒ this)
     */
    public function __construct(array $languages = [], private readonly string $single = '')
    {
        foreach ($languages as $key => $options) {
            $code = is_int($key) ? (string) $options : (string) $key;
            if ($options === false || $options === null) {
                continue;
            }
            $resolved = self::resolve(strtolower(trim($code)), is_array($options) ? $options : []);
            if ($resolved !== null) {
                $this->rules[strtolower(trim($code))] = $resolved;
            }
        }
    }

    /**
     * Config `typography`: false / absent = off; `true` = every site language
     * with built-in rules (monolingual: the `locale` language); `'cs'` or
     * `['cs', 'en']` = those; `['cs' => [...options], 'en' => false]`.
     *
     * @param array<string, mixed> $config
     * @param list<string> $siteLanguages codes of a multilingual site ([] = monolingual)
     */
    public static function fromConfig(array $config, array $siteLanguages = []): ?self
    {
        $setting = $config['typography'] ?? false;
        $locale  = strtolower(substr((string) ($config['locale'] ?? ''), 0, 2));
        $languages = match (true) {
            $setting === true    => $siteLanguages !== [] ? $siteLanguages : ($locale !== '' ? [$locale] : []),
            is_string($setting)  => array_values(array_filter(array_map('trim', explode(',', $setting)))),
            is_array($setting)   => $setting,
            default              => [],
        };
        if ($languages === []) {
            return null;
        }
        $first = (string) (is_int(array_key_first($languages)) ? reset($languages) : array_key_first($languages));
        $typo  = new self($languages, $siteLanguages === [] ? strtolower(trim($first)) : '');
        return $typo->rules === [] ? null : $typo;
    }

    /** Built-in options of a language merged with the configured ones; null = nothing to do. */
    private static function resolve(string $code, array $options): ?array
    {
        $base     = self::LANGUAGES[$code] ?? self::LANGUAGES[substr($code, 0, 2)] ?? null;
        if ($base === null && $options === []) {
            return null;  // unknown language without own options
        }
        $base   ??= ['quotes' => '“”‘’', 'dash' => '–', 'group' => self::NBSP];
        $r = [
            'quotes'      => $base['quotes'],
            'nbsp'        => true,
            'words'       => $base['words'] ?? '',
            'ordinals'    => $base['ordinals'] ?? false,
            'abbr'        => $base['abbr'] ?? '',
            'dashes'      => true,
            'dash'        => $base['dash'],
            'ellipsis'    => true,
            'numbers'     => $base['numbers'] ?? false,
            'ids'         => $base['ids'] ?? '',
            'group'       => $base['group'],
            'punctuation' => $base['punctuation'] ?? false,
        ];
        foreach ($options as $key => $value) {
            match ($key) {
                'quotes'      => $r['quotes'] = is_string($value) && mb_strlen($value) === 4 ? $value : ($value ? $r['quotes'] : ''),
                'words'       => $r['words'] = is_string($value) ? $value : ($value ? $r['words'] : ''),
                'numbers'     => [$r['numbers'], $r['group']] = is_string($value) && $value !== ''
                    ? [true, $value] : [(bool) $value, $r['group']],
                'nbsp', 'dashes', 'ellipsis', 'punctuation' => $r[$key] = (bool) $value,
                default       => null,
            };
        }
        return $r;
    }

    /** Resolved options for a language ('' = monolingual site), null = off. */
    public function rules(string $lang): ?array
    {
        $lang = strtolower($lang === '' ? $this->single : $lang);
        return $this->rules[$lang] ?? $this->rules[substr($lang, 0, 2)] ?? null;
    }

    /**
     * Whether a field definition lets typography touch its rendered text:
     * `typography: false` (also `off`, `no`, `0`) in a block schema, template
     * manifest or list sub-field opts the field out (0.55). Absent / anything
     * else = on.
     *
     * @param array<string, mixed> $field
     */
    public static function allows(array $field): bool
    {
        return self::flag($field['typography'] ?? null) !== false;
    }

    /** true / false from a config or YAML switch, null when not a switch. */
    public static function flag(mixed $raw): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        return is_scalar($raw) ? filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
    }

    /** Short hash of a language's rules, part of render cache keys ('' = off). */
    public function signature(string $lang): string
    {
        $r = $this->rules($lang);
        return $r === null ? '' : substr(sha1(serialize($r)), 0, 8);
    }

    /** A plain string (no Markdown, no HTML) in $lang. */
    public function text(string $text, string $lang): string
    {
        $r = $this->rules($lang);
        return $r === null || $text === '' ? $text : self::apply($text, '', $r);
    }

    /** Every `Text` node of a parsed CommonMark document, in place. */
    public function document(Node $document, string $lang): void
    {
        $r = $this->rules($lang);
        if ($r === null) {
            return;
        }
        $prev   = '';
        $walker = $document->walker();
        $skip   = null;   // autolink whose text is its URL
        while ($event = $walker->next()) {
            $node = $event->getNode();
            if ($skip !== null) {
                if ($node === $skip && !$event->isEntering()) {
                    $skip = null;
                    $prev = 'x';
                }
                continue;
            }
            if (!$event->isEntering()) {
                continue;
            }
            if ($node instanceof AbstractBlock) {
                $prev = '';
            } elseif ($node instanceof Link && self::isAutolink($node)) {
                $skip = $node;
            } elseif ($node instanceof Code) {
                $prev = mb_substr($node->getLiteral(), -1) ?: $prev;
            } elseif ($node instanceof Newline) {
                $prev = ' ';
            } elseif ($node instanceof Text) {
                $literal = $node->getLiteral();
                if ($literal === '') {
                    continue;
                }
                $node->setLiteral(self::apply($literal, $prev, $r));
                $prev = mb_substr($literal, -1);
            }
        }
    }

    private static function isAutolink(Link $link): bool
    {
        $child = $link->firstChild();
        if (!$child instanceof Text || $child->next() !== null) {
            return false;
        }
        $text = $child->getLiteral();
        $url  = $link->getUrl();
        return $text === $url || 'mailto:' . $text === $url || 'http://' . $text === $url || 'https://' . $text === $url;
    }

    /**
     * One run of text. $prev = the character before it (previous node), so
     * quotes and one-letter words see across emphasis boundaries.
     */
    private static function apply(string $s, string $prev, array $r): string
    {
        $nb = self::NBSP;

        if ($r['ellipsis']) {
            $s = (string) preg_replace('/(?<!\.)\.\.\.(?!\.)/', '…', $s);
        }
        if ($r['dashes']) {
            $s = str_replace(['---', '--'], ['—', '–'], $s);
            // A spaced hyphen (or dash) between words: never at the start of a line.
            $s = (string) preg_replace('/(?<=\S)[ \x{00A0}]+[-–—][ ]+(?=\S)/u', $nb . $r['dash'] . ' ', $s);
        }
        if ($r['quotes'] !== '') {
            $s = self::quotes($s, $prev, $r['quotes']);
        }
        if ($r['punctuation']) {
            // French: narrow no-break space inside « » and before ; ! ?, no-break space before :
            $s = (string) preg_replace('/«[ \x{00A0}]*/u', '«' . self::NNBSP, $s);
            $s = (string) preg_replace('/[ \x{00A0}]*»/u', self::NNBSP . '»', $s);
            $s = (string) preg_replace('/(?<=[\p{L}\p{N}»)\]’”…])[ \x{00A0}\x{202F}]*([;!?])/u', self::NNBSP . '$1', $s);
            $s = (string) preg_replace('/(?<=[\p{L}»)\]’”…])[ \x{00A0}\x{202F}]*:(?![\p{N}\/])/u', $nb . ':', $s);
        }
        if ($r['nbsp']) {
            $s = self::nbsp($s, $prev, $r);
        }
        if ($r['numbers']) {
            $group = $r['group'];
            if (in_array($group, [' ', self::NBSP, self::NNBSP], true)) {
                // groups the editor separated with spaces: 1 500, 777 123 456
                $s = (string) preg_replace_callback(
                    '/(?<![\p{L}\p{N}.,\/\-+#:_])\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?![\p{L}\p{N}_]|[.:]\p{N})/u',
                    fn (array $m): string => (string) preg_replace('/[ \x{00A0}\x{202F}]/u', $group, $m[0]),
                    $s,
                );
            }
            // a number after an identifier word (PSČ 11000, IČO 12345678) stays as typed
            $ids = $r['ids'] === '' ? '' : '(?<!\p{L})(?i:' . $r['ids'] . ')\.?:?[ \x{00A0}]*\d+|';
            $s = (string) preg_replace_callback(
                '/' . $ids . '(?<![\p{L}\p{N}.,\/\-+#:_])\d{5,}(?![\p{L}\p{N}_]|[.,:]\p{N})/u',
                fn (array $m): string => !ctype_digit($m[0]) ? $m[0]
                    : ltrim(strrev(implode(strrev($group), str_split(strrev($m[0]), 3))), $group),
                $s,
            );
        }
        return $s;
    }

    /** Straight quotes → the language's quotes; apostrophes → ’. */
    private static function quotes(string $s, string $prev, string $chars): string
    {
        if (!str_contains($s, '"') && !str_contains($s, "'")) {
            return $s;
        }
        [$dOpen, $dClose, $sOpen, $sClose] = mb_str_split($chars);
        $out   = '';
        $chars = mb_str_split($s);
        $count = count($chars);
        for ($i = 0; $i < $count; $i++) {
            $c = $chars[$i];
            if ($c !== '"' && $c !== "'") {
                $out .= $c;
                continue;
            }
            $before  = $out !== '' ? mb_substr($out, -1) : $prev;
            $after   = $chars[$i + 1] ?? '';
            // End of a text node ("*x*" → the quote stands before emphasis): decided by what precedes.
            $opening = preg_match(self::OPENING_CONTEXT, $before) === 1 && ($after === '' || !preg_match('/\s/u', $after));
            if ($c === "'") {
                $letterBefore = preg_match('/[\p{L}\p{N}]/u', $before) === 1;
                if ($letterBefore && preg_match('/\p{L}/u', $after) === 1) {
                    $out .= '’';  // apostrophe: don't, rock'n'roll
                } elseif ($opening) {
                    $out .= $sOpen;
                } elseif ($before === '' || preg_match('/\s/u', $before) === 1) {
                    $out .= '’';  // lone 'tis, '90s
                } else {
                    $out .= $sClose;
                }
                continue;
            }
            $out .= $opening ? $dOpen : $dClose;
        }
        return $out;
    }

    /** Spaces that must not break a line. */
    private static function nbsp(string $s, string $prev, array $r): string
    {
        $nb = self::NBSP;
        // The previous node's last character decides whether a leading one-letter word stands alone.
        // A letter there ends a longer word (`code`s, *emphasi*s): never a one-letter word itself.
        $ctx    = preg_match('/[\p{L}\p{N}]/u', $prev) === 1 ? 'x' . $prev : $prev;
        $offset = strlen($ctx);
        $s      = $ctx . $s;

        if ($r['words'] !== '') {
            $letters = preg_quote($r['words'], '/');
            $upper   = preg_quote(mb_strtoupper($r['words']), '/');
            // Two passes: "a v Praze" binds both one-letter words.
            for ($pass = 0; $pass < 2; $pass++) {
                $s = (string) preg_replace('/(?<![\p{L}\p{N}\-’\'_])([' . $letters . $upper . '])[ ]+/u', '$1' . $nb, $s);
            }
        }
        // Number + unit / currency: 5 kg, 100 Kč, 25 %.
        $s = (string) preg_replace('/(\d)[ ]+(?=(?:' . self::UNITS . ')(?![\p{L}\p{N}]))/u', '$1' . $nb, $s);
        // § 5, č. 12, Nr. 3, p. 7
        $s = (string) preg_replace('/(§|¶)[ ]+(?=\d)/u', '$1' . $nb, $s);
        if ($r['abbr'] !== '') {
            $s = (string) preg_replace('/(?<![\p{L}\p{N}])((?:' . $r['abbr'] . ')\.?)[ ]+(?=\d)/u', '$1' . $nb, $s);
        }
        if ($r['ordinals']) {
            // 1. ledna, 5. kapitola, 1. 1. 2026 (the year may wrap)
            $s = (string) preg_replace('/(?<![\p{L}\p{N}.])(\d{1,2}\.)[ ]+(?=\d{1,2}\.|\p{Ll})/u', '$1' . $nb, $s);
        }
        return $offset > 0 ? substr($s, $offset) : $s;
    }
}
