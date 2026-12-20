# Typography

Station0 can fix the typography of rendered text per language: typographic
quotes, non-breaking spaces where a line must not break, dashes, ellipsis.
It is **off by default** and changes only the output: the stored content
keeps what the editor typed, so editing, search, diffs and translations are
not affected.

## Turning it on

In `site/config.php`:

```php
'typography' => true,                 // every site language with built-in rules
                                      // (single-language site: the `locale` language)
'typography' => 'cs',                 // single-language site: Czech rules
'typography' => ['cs', 'en'],         // only these languages
'typography' => [
    'cs' => ['numbers' => false],     // options per language (below)
    'en' => false,                    // off for English
],
```

After changing the setting run `php vendor/bin/console cache:clear` once —
rendered pages are cached (the cache key also follows the rules, so later
saves render with them anyway).

## Where it applies

- **Markdown** — `text` blocks (also inside Layout columns), `type:
  markdown` fields (page and block fields, list sub-fields), Markdown page
  bodies, collection item bodies (`render_collection_item()`) and the
  `|markdown` filter. The rules run on
  the parsed text only: inline code, code blocks, raw HTML, link URLs and
  autolinks (`<https://…>`, bare URLs) are never changed. Link texts and
  image alt texts are.
- **`|typo`** — a Twig filter for plain strings that don't go through
  Markdown: `{{ page.title|typo }}`, `{{ fields.subtitle|typo }}`,
  `{{ block.caption|typo }}`. Output is still escaped as usual. With
  typography off it returns the text unchanged, so templates may use it
  unconditionally.

Language = the request's language (multilingual sites), else the configured one.
Rendered HTML is cached; typography costs nothing on a cached page.

## Turning it off for some text *(≥ 0.55)*

Some text must stay exactly as typed — a table of figures, part numbers,
code-like text outside backticks, button labels. Typography can be switched
off for one field, the text blocks of a template, or one filter call; the
rest of the page is still typeset.

- **A field** — `typography: false` on a `markdown` field in a block
  `schema.yaml`, in a template manifest (`<template>.blocks.yaml`
  `fields:`) or on a list sub-field:

  ```yaml
  # site/templates/blocks/specs/schema.yaml
  fields:
    note:    { type: markdown, label: Note }                       # typeset
    figures: { type: markdown, label: Figures, typography: false }  # as typed
  ```

  `{{ block.figures }}` / `{{ fields.figures }}` then print the HTML without
  typography. `false`, `off`, `no` and `0` all switch it off.
- **Text blocks** — `textBlock: { typography: false }` in a template
  manifest renders the `text` blocks of that template's pages without it;
  `"textBlock" => ["typography" => false]` in `site/config.php` is the
  site default (the manifest wins). There is no switch per single text
  block: the admin stores a text block as its Markdown only. For a single
  untypeset piece, use a block type with a `markdown` field marked
  `typography: false`.
- **One filter call** — `{{ block.code|markdown(typography: false) }}`
  (named argument; the positional `base`, `format`, `tools` keep working:
  `|markdown(item, 'inline', null, false)`). Text a template passes through
  `|markdown` is not described by a schema, so a block's `textarea` printed
  with `|markdown` needs this argument, and so do collection item fields
  (`{{ item.extra.figures|markdown(item, typography: false) }}`):
  `_collection.yaml` fields are not rendered by Station0, so
  `typography: false` there has no effect.

`|typo` needs no switch: leave it out where text must stay as typed.
Stored content is never rewritten, so a switch can be turned on or off at
any time. Editing a block schema or a manifest is picked up without
`cache:clear`: the render cache key follows the block schemas' file times
and the text block settings.

## Rules

| Option | Default | What it does |
|---|---|---|
| `quotes` | on | `"…"` and `'…'` → the language's quotes; an apostrophe between letters → `’`. A 4-character string sets your own: `'quotes' => '»«›‹'` (double open, close, single open, close) |
| `nbsp` | on | Non-breaking space after one-letter words (`words`), between a number and a unit / currency (`5 kg`, `100 Kč`, `25 %`), after `§` and number abbreviations (`č. 12`, `Nr. 3`, `p. 7`), after ordinals and in dates (`5. května`, `1. 1. 2026` — the year may wrap; cs, sk, de) |
| `words` | per language | One-letter words bound to the next word. `false` = none, a string = your own letters (`'words' => 'ksvzou'`) |
| `dashes` | on | `--` → `–`, `---` → `—`; a spaced hyphen between words → the language's dash with a non-breaking space before it (`a – b`), so a line never starts with a dash |
| `ellipsis` | on | `...` → `…` |
| `numbers` | on for `cs`, `sk`; else off | Digit groups. A number with 5+ digits is split (`1250000` → `1 250 000`), and spaces the editor typed between groups of three (`1 500`, `12 345,50`, `777 123 456`) become the separator, so the number never wraps. Not touched: 4-digit numbers and years, dates, versions, times, decimals with a dot, numbers glued to letters or `#`, and a number after an identifier word (cs / sk: `PSČ`, `IČO`, `IČ`, `DIČ`, `tel.`, `mob.`, `č. ú.`). Other IDs typed without spaces (order numbers, account numbers on their own) are grouped too — turn it off with `'cs' => ['numbers' => false]`. `true` = the language's separator, a string = your own (`'numbers' => ' '`); typed spaces are only rebound when the separator is a space |
| `punctuation` | fr only | French spacing: narrow no-break space inside `« »` and before `; ! ?`, no-break space before `:` (not in times like `10:30`). The only rule that adds a space |

Except for French punctuation and digit grouping (`numbers`), the rules never insert a space: `5%` stays
`5%`, `1.1.2026` stays as typed. Only spaces the editor typed become
non-breaking.

### Built-in languages

| Code | Quotes | One-letter words | Dash |
|---|---|---|---|
| `cs`, `sk` | „…“ ‚…‘ | a i k o s u v z | – |
| `pl` | „…” «…» | a i o u w z | – |
| `de` | „…“ ‚…‘ | — | – |
| `fr` | « … » “…” | — | – |
| `en` | “…” ‘…’ | — | – |
| `es`, `it` | «…» “…” | — | – |
| `pt`, `nl` | “…” ‘…’ | — | – |
| `hu` | „…” »…« | a s | – |
| `ru` | «…» „…“ | а в и к о с у я | — |
| `uk` | «…» „…“ | а в з і й о у | — |
| `sv`, `fi` | ”…” ’…’ | — | – |
| `da` | »…« ›…‹ | — | – |

A language code with a region (`en-gb`) uses its base language. A language
not in the table needs its own options (at least `quotes`) to be used.

## Limits

- Quotes are chosen by what stands before them (opening after a space or
  bracket, closing otherwise), not by pairing — the same approach as
  CommonMark's smart punctuation. Inch / foot marks (`5'10"`) become quotes.
- Number + unit only binds a unit written in the same text run: `5 **kg**`
  is left alone.
- German dates with a capitalised month (`3. Januar`) are not bound; numeric
  dates are.
- Text printed by block templates without `|markdown` or `|typo` is not
  touched.
- There is no page-wide switch (front matter); use the field, text block or
  filter switches above.
