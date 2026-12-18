# Pasting into the editor

Editors copy text from Word, Google Docs, web pages and e-mail. That HTML
carries a lot the page doesn't want: Office markup (`mso-*` styles, `<o:p>`,
conditional comments, smart tags), Google Docs wrappers
(`<b id="docs-internal-guid-…" style="font-weight:normal">`, a styled span
per word), inline styles, classes, `&nbsp;` runs, tracking attributes and
tracking parameters in links. Since 0.22 the admin turns such a paste into
clean Markdown before it reaches the text.

Where: the ToastUI editor of `text` blocks (both its WYSIWYG and Markdown
mode), `type: markdown` fields (≥ 0.33: page, block and collection fields)
and the body of a collection item. Plain `textarea` fields of blocks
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
| `data:` or `blob:` (screenshots in a web page, Outlook, some apps) | uploaded through the page's upload endpoint (`/admin/upload`, collection items `/admin/upload-collection`) as `pasted-image.<ext>` and referenced by its bare filename, like any uploaded image. On a page that has not been saved yet they are left out with a notice. |
| `file:`, `cid:`, … (Word on Windows / Mac, mail clients) | left out with a notice — the browser can't read the file; upload it separately |
| `http(s)://` (web pages, Google Docs) | kept as a remote image `![alt](https://…)`, with a notice that it still points to another site. Google Docs image URLs expire after a while — download and upload those. |
| 1×1 tracking pixels | dropped silently |

The server never fetches a remote URL (no SSRF surface); importing remote
images into the page is a separate decision
(`TODO/admin-paste-remote-images.md`).

A copied image file (right click → *Copy image*, a screenshot) is not
HTML: ToastUI's own image upload handles it, as before.

## Fields with a limited format

*(≥ 0.43)* A `type: markdown` field without `images: true` — the
default, and every `format: basic` or `format: inline` field (README →
*Rich-text fields*) — and *(≥ 0.43.1)* a `text` block without
`textBlock: {images: true}` (README → *Images in text blocks*) send its format and `images=0` along. The server
converts the HTML as usual, renders that Markdown with the format
(`Support\MarkdownFormat` — images go; below `full` a heading becomes a
paragraph, lists and quotes go in `inline`, a code block becomes text
(inline code stays), rules and tables go) and
converts the result back to Markdown, so only what the field allows
arrives. Images are not uploaded at all; the notice says how many were left
out (`skippedImages`). A copy from another ToastUI editor (a text block
with headings) is cleaned the same way instead of being left alone.

## What is left alone

- A paste without HTML (plain text, **Cmd/Ctrl + Shift + V** "paste as
  plain text").
- A copy within the editors (ToastUI marks its HTML with `data-pm-slice`),
  so Markdown pasted from one block to another stays as it is — except
  into a field with a limited format (above).
- If the conversion request fails, the plain-text version of the clipboard
  is inserted and a notice says so.

## How it works

`admin/assets/paste.js` (`Station0Paste.editor()` / `.textarea()`, loaded
by `pages/edit.twig` and `collections/form.twig`) catches the paste in the
capture phase, uploads `data:` / `blob:` images, then posts the HTML to
`POST {adminPath}/paste` (`Controller\Admin\PasteController`, any admin
role, CSRF as every admin POST, max 4 MB). `Support\PasteMarkdown::convert()`
parses it with PHP's HTML5 parser (`Dom\HTMLDocument`), normalizes it and
writes Markdown; the response is `{markdown, html, remoteImages,
droppedImages, skippedImages}` where `html` is that Markdown rendered by the site's
CommonMark converter (`html_input: escape`, no unsafe links). Nothing is
stored by the endpoint.

- Markdown mode / collection body: the Markdown is inserted at the caret;
  block content gets blank lines around it, so it doesn't join the
  paragraph or table at the caret.
- WYSIWYG mode: the rendered `html` is handed to ToastUI as a paste of its
  own (a closed ProseMirror slice — a pasted heading stays a heading), so
  ToastUI's Markdown is what gets stored.
- A notice under the editor lists stored, left-out and remote images.

Tests: `tests/Support/PasteMarkdownTest.php` (clipboard samples from Word,
Google Docs, a web page and VS Code in `tests/Support/fixtures/paste/`),
`tests/Admin/PasteAppTest.php`, `tests/js/paste.test.mjs` (run by
`tests/Admin/PasteJsTest.php` when `node` is installed).
