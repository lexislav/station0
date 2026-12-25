# Pasting into the editor

Editors copy text from Word, Google Docs, web pages and e-mail. That HTML
carries a lot the page doesn't want: Office markup (`mso-*` styles, `<o:p>`,
conditional comments, smart tags), Google Docs wrappers
(`<b id="docs-internal-guid-…" style="font-weight:normal">`, a styled span
per word), inline styles, classes, `&nbsp;` runs, tracking attributes and
tracking parameters in links. Since 0.22 the admin turns such a paste into
clean Markdown before it reaches the text.

Where: the ToastUI editor of `text` blocks (both its WYSIWYG and Markdown
mode), `type: markdown` fields (≥ 0.33: page, block and collection fields;
≥ 0.44.2 also `list` sub-fields, once their editor is opened) and the body of a collection item. Plain `textarea` fields of blocks
and templates are left alone — the browser pastes only plain text there.

## What is kept

| From the clipboard | In the Markdown |
|---|---|
| `h1`–`h6` (Word's *Title* style → `#`) | `#` … `######`, bold inside a heading dropped |
| bold — `<b>`, `<strong>`, a span with `font-weight: 600+` | `**bold**` (adjacent runs merged) |
| italic — `<i>`, `<em>`, `font-style: italic` | `*italic*` |
| strikethrough — `<s>`, `<del>`, `text-decoration: line-through` | `~~gone~~` |
| links | `[text](url)` — Google redirect links (`google.com/url?q=…`) unwrapped, `utm_*`, `fbclid`, `gclid` … removed; `javascript:` / `data:` links keep only their text |
| lists, nested — HTML lists, Google Docs' list-in-list nesting, Word's `mso-list` paragraphs (bullets and numbering, start number) | `-` / `1.` lists, indented |
| tables with two or more columns | GFM table, first row = header (its bold dropped), `\|` escaped, cell content on one line |
| one-column (layout) tables | their content as paragraphs |
| quotes | `>` |
| `pre`, and monospace `white-space: pre` blocks (VS Code, IDEs) | fenced code block (`language-*` class kept) |
| monospace spans, `code`, `kbd` | `` `code` `` |
| `<br>` | hard line break (`\` at the line end); two in a row start a new paragraph |
| `hr` | `---` (not at the start or end) |

Everything else — `span`, `font`, `div`, `u`, classes, styles, ids,
`data-*`, `on*` handlers — has no Markdown form and disappears. `script`,
`style`, `iframe`, `object`, `svg`, forms, media, hidden elements
(`display:none`, `mso-hide:all`) are dropped with their content.

Text stays text: Markdown characters in it are escaped (`*`, `` ` ``, `[`,
`]`, `\`, `_` outside words, `~~`, `<` before a tag-like letter, `&` before
an entity), and so is what would start a heading, list, quote or rule at the
start of a line (`# 1`, `1. `, `- `, `>`). Whitespace collapses; a `&nbsp;`
between two words is kept (Czech typography: *v Praze*), runs of them and
nbsp next to a space become one space; soft hyphens and zero-width spaces
go.

## Images

| Source of the `<img>` | What happens |
|---|---|
| `data:` or `blob:` (screenshots in a web page, Outlook, some apps) | only where the editor takes images (a markdown field with `images: true`, a text block with `textBlock: {images: true}`; elsewhere left out with a notice, see *Fields with a limited format*): uploaded through the page's upload endpoint (`/admin/upload`, collection items `/admin/upload-collection`) as `pasted-image.<ext>` and referenced by its bare filename, like any uploaded image. On a page that has not been saved yet they are left out with a notice. |
| `file:`, `cid:`, … (Word on Windows / Mac, mail clients) | left out with a notice — the browser can't read the file; upload it separately |
| `http(s)://` (web pages, Google Docs) | kept as a remote image `![alt](https://…)`, with a notice that it still points to another site and *(≥ 0.45)* an **Import N images** button (below). Google Docs image URLs expire after a while — import those. |
| 1×1 tracking pixels | dropped silently |

### The page's own pictures *(≥ 0.63)*

A picture that is already stored with the page (or collection item) can be
moved: cut or copied from one of its texts and pasted into the same or another
text of that page, it stays, with its reference, description and title exactly as
typed. That also holds where the text takes no new images (*Fields with a limited
format*). It works in both editor modes, in text blocks, `markdown` fields, list
rows and a collection item's body, and between the language tabs of a page.

- Only where the site shows stored pictures: a `basic` or `inline` format, or
  `tools:` without `image`, still drops them, with the notice.
- A picture that comes from anywhere else is foreign. Its bare file name never
  comes along, since it would name a file that is not there:

| Copied from | The target takes images | It doesn't |
|---|---|---|
| another page or item of this site | the other page's file, by its address (`/media/other/lake.jpg`; it goes when that page is deleted) | left out, with the notice |
| another site, or a copy without a known origin | a bare name is left out, with the notice; an `https://` address is kept as for any web page | left out, with the notice |

- A page that has not been saved yet has no folder, so no picture counts as its
  own.
- Markdown source copied in Markdown mode and pasted into WYSIWYG shows as text,
  as before; only the page's own pictures in it become pictures.
- A picture's `https://` address in the text is not a file of the page; moving it
  follows the rules for remote images.

How it is recognised: a copy made in the admin's editors carries
`application/x-station0-owner` on the clipboard = the site's origin + the
`/media/…` folder of its bare names. It is only believed when it equals the
target form's own folder. Programs that keep only text and HTML (some clipboard
managers) lose the mark; the picture then counts as foreign.

### Importing remote images *(≥ 0.45)*

After a paste with remote images the notice offers **Import N images**
(never automatic). The admin posts the URLs to
`POST {adminPath}/paste/import` with the page (`pagePath`) or collection
item (`collectionName`, `itemSlug`) and the server downloads each one with
a guarded client (`Service\RemoteImageFetcher`):

- `http` / `https` only, no user name or password in the URL;
- the host is resolved once and the connection is pinned to that address;
  a host with any non-public address — private (`10.*`, `192.168.*` …),
  loopback, link-local (`169.254.*`, cloud metadata), CGNAT, reserved,
  multicast, IPv4 inside IPv6 — is refused;
- redirects are followed by hand, at most 3, each target checked the
  same way (a public URL redirecting to an internal one is refused);
- 10 s timeout, no proxy from the environment;
- at most the image size cap (`media.maxImageSize`, or the field's
  `max_size`); a larger `Content-Length` is refused before reading, a
  longer body is cut off and refused;
- the bytes must be JPEG, PNG, GIF, WebP or SVG whatever the server
  claims; SVG goes through the SVG sanitizer like an upload.

Each image is then stored next to the page / item like an upload (same
checks, same file names: the URL's name when it ends in an image
extension, else `pasted-image.png`, `-2` … on a clash), and the editor's
Markdown gets the bare file name instead of the URL (both ToastUI modes,
the collection body). Images that fail keep their URL; the notice says how
many. A field that takes no images never offers the button.

Turn it off with `'admin' => ['pasteImport' => false]` in
`site/config.php` (the endpoint then answers 404, the button is gone).

A copied image file (right click → *Copy image*, a screenshot) is not
HTML: in an editor that takes images ToastUI's own image upload handles
it; elsewhere it is ignored *(≥ 0.43 / 0.43.1)*.

## Paste as blocks *(≥ 0.45)*

An article copied from Google Docs or a web page is text with photos in
between. Pasted into an **empty text block** of the page builder, the
notice offers **Split into blocks**: the paste becomes text blocks and,
for each run of images, a block of the site's image type — the photos in
its image fields, alt text and caption (a `figcaption`) filled in. It is
only offered, never done by itself; a paste into a block that already
has text stays one block.

Which block takes the images is up to the site — a block type declares it
in its `schema.yaml`:

```yaml
# site/templates/blocks/gallery/schema.yaml
label: Gallery
paste: images            # short form: mapped by field type
fields:
  images:
    type: list
    item:
      src: { type: image }
      caption: { type: text }
      alt: { type: text }
```

The short form `paste: images` takes the first `list` whose item has an
`image` field (one row per image; the block for a run of images), else
the first top-level `image` field (one block per image); `alt` and
`caption` are the text fields of that name next to the image. The long
form names the fields:

```yaml
paste:
  images: photos    # the list field (or an image field)
  src: file         # the image field in the list's item
  alt: description  # optional
  caption: credit   # optional
```

Only block types the page's template allows (`allowedBlocks`) count; the
first one with a `paste:` hint is used. Without one the images stay in
the text block, as before. Not offered when the template allows no
`text` block, or on a translation whose block structure follows the
default language. *(≥ 0.60)* In a text block inside a Layout block's
column the new blocks go into that column, and only types the template
allows in columns (`columns: {allowedBlocks}`) count as targets.

What counts as an image run (`PasteMarkdown::segments()`): a paragraph
holding only images (line breaks between them allowed — Google Docs puts
each photo in its own paragraph), or a `figure` with images; neighbouring
runs merge into one block. An image inside a sentence or a link stays in
the text. The images are stored when you split: embedded (`data:` /
`blob:`) ones uploaded, remote ones imported as above (when the import is
on — otherwise the field keeps the URL). A text block without images
(*Images in text blocks*) still splits: the photos go to the image block,
and the text blocks get only what they allow.

To put a block in the middle of text that is already there, use **Insert
block** in the text block's header *(≥ 0.59, README → Inserting a block
into a text block)*: the text splits at the cursor.

## Fields with a limited format

*(≥ 0.43)* A `type: markdown` field without `images: true` — the
default, and every `format: basic` or `format: inline` field (README →
*Rich-text fields*) — and *(≥ 0.43.1)* a `text` block without
`textBlock: {images: true}` (README → *Images in text blocks*) send its format and `images=0` along, and
*(≥ 0.48)* a field or text block with `tools:` sends `tools` (the buttons it
has; images then kept only when `image` is among them). The server
converts the HTML as usual, renders that Markdown with the format
(`Support\MarkdownFormat` — narrowed by `tools`; images go; below `full` a heading becomes a
paragraph, lists and quotes go in `inline`, a code block becomes text
(inline code stays), rules and tables go) and
converts the result back to Markdown, so only what the field allows
arrives. Images are not uploaded at all; the notice says how many were left
out (`skippedImages`). A copy from another ToastUI editor (a text block
with headings) is cleaned the same way instead of being left alone.

## What is left alone

- A paste without HTML (plain text, **Cmd/Ctrl + Shift + V** "paste as
  plain text").
- A copy from an editor (ToastUI marks its HTML with `data-pm-slice`) pasted into
  a WYSIWYG mode with the full format: ToastUI places it unchanged, only
  pictures that may not come along are taken out. Into a limited format, Markdown
  mode or a collection item's body it is converted like any other paste.

## When something goes wrong

A paste is never lost silently *(≥ 0.63.1)*. The plain-text version of the
clipboard goes in (or, when there is none, the text of its HTML), with a notice:

- the conversion request fails, or its result is empty;
- the WYSIWYG editor does not take the formatted content (checked in the text
  itself, not by what the browser reports). Pictures are left out then, too;
  **Split into blocks**, where offered, still brings everything.

When not even the plain text goes in, the notice says that the content is still
on the clipboard.

## How it works

`admin/assets/paste.js` (`Station0Paste.editor()` / `.textarea()`, loaded
by `pages/edit.twig` and `collections/form.twig`) catches the paste in the
capture phase, uploads `data:` / `blob:` images, then posts the HTML to
`POST {adminPath}/paste` (`Controller\Admin\PasteController`, any admin
role, CSRF as every admin POST, max 4 MB). `Support\PasteMarkdown::convert()`
parses it with PHP's HTML5 parser (`Dom\HTMLDocument`), normalizes it and
writes Markdown; the response is `{markdown, html, remoteImages,
droppedImages, skippedImages}` (+ `segments` when the request asks with
`segments=1`, a builder text block with a paste target) where `html` is that Markdown rendered by the site's
CommonMark converter (`html_input: escape`, no unsafe links). Nothing is
stored by the endpoint.

- Markdown mode / collection body: the Markdown is inserted at the caret;
  block content gets blank lines around it, so it doesn't join the
  paragraph or table at the caret.
- WYSIWYG mode: the rendered `html` is handed to ToastUI as a paste of its
  own (a closed ProseMirror slice — a pasted heading stays a heading), so
  ToastUI's Markdown is what gets stored. The event carries the content itself:
  a scripted `ClipboardEvent` arrives empty in Firefox *(fixed in 0.63.1, before
  that such a paste inserted nothing there)*.
- A notice under the editor lists stored, left-out and remote images,
  with the *Import* / *Split into blocks* buttons where they apply
  (`admin/assets/paste-blocks.js` builds the blocks through the page
  form's own `addBlock()`, so defaults, collapse state and the Save button
  behave as for a block added by hand).

Tests: `tests/Support/PasteMarkdownTest.php` (clipboard samples from Word,
Google Docs, a web page and VS Code in `tests/Support/fixtures/paste/`;
segments), `tests/Support/PasteTargetTest.php`,
`tests/Service/RemoteImageFetcherTest.php` (refused addresses, redirects,
sizes, types), `tests/Admin/PasteAppTest.php` (`pasteTargets`, import),
`tests/js/paste.test.mjs` (run by `tests/Admin/PasteJsTest.php` when
`node` is installed), `tests/js/browser/paste-pictures.html` (own and foreign
pictures between all editors, real ToastUI in headless Chrome with the server's
answers) via `tests/Admin/PastePicturesBrowserTest.php`,
`tests/Admin/PasteKeysFirefoxTest.php` (real copy, cut and paste key presses in
headless Firefox, `FIREFOX_BIN` or a usual install; skipped without one) and
`tests/Admin/PasteRefusedBrowserTest.php` (nothing lost silently), both on
`tests/js/browser/paste-keys.html`.
