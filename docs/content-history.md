# Content history

*(≥ 0.61)* Every save that changes the text of a page or a collection item
keeps the version it replaced. Editors list the versions, see what each one
would change and restore it — **History** at the end of the right column of
the edit form.

## Turning it on and off, depth

On by default, 20 versions per page / item and language. In `site/config.php`:

```php
'history' => ['keep' => 20],   // the default; 1–500
'history' => 50,               // short form
'history' => false,            // off
```

**Why 20:** the history has to hold more than one sitting. An editor who
presses Cmd / Ctrl + S as they write makes ten saves in an hour, and with ten
versions yesterday's text — the one you want back — would be gone. Saves are
not merged by time, because that could drop just the version you need. The
cost is small: only the text file is stored, not the images. Twenty versions
of a long page (10 kB) are 200 kB, a site of 1 000 such pages, each
edited twenty times, 200 MB; most pages are edited a few times.

A lower number applies to the list at once, the files over it go with the next
change of the page. **Off** hides the screens and records nothing; versions
already stored stay on the disk (they still move and get deleted with their
page) and are there again when you turn it back on. Delete
`writable/history/` to drop them.

## What makes a version

The version stored is the file **as it was before** the save, byte for byte.

| Change | Version? |
|---|---|
| Admin save, restore, published proposal, *Unknown blocks* removal | yes |
| Task, import, `collections:retitle` — anything that saves through `ContentRepository` / `CollectionRepository` | yes |
| Deleted translation | yes |
| A save that changes nothing | **no**, and it pushes no older version out |
| Only status, dates, listing, order, address, template, access, author | no |
| Drag & drop reordering, rename, move | no |
| File edited by hand, `git pull`, deploy | not at that moment; the text found is stored by the next save that changes it, marked *changed outside the admin* |
| `assets:relink` (deprecated) and scripts writing the files themselves | same as by hand |

### "Changes nothing"

An untouched save still rewrites the file, so the two texts are compared by
meaning, not by bytes. These do not count as a change:

- the `Updated:` date and the other keys in the table above;
- the order of keys, `3` against `"3"`, a missing key against an empty one
  or an unchecked box, line endings, blank ends of lines and texts;
- a Markdown body against the same text in one text block, an empty
  block list against no body;
- Markdown written another way that renders the same (`* a` and `- a`,
  `__b__` and `**b**`).

One case is left: content written by hand without a value that the form always
sends, such as a `select` without a placeholder. The first save fills in its first
option, and that is stored as a change, once.

## Restoring

The version is shown as a comparison with the current one, field by field and
block by block ([how to read it](#reading-a-comparison)). **Restore this version** brings back the title, meta title,
fields and body. It never touches status, dates, listing, address, template,
order, access, author, fields shared by all languages (on a translation) and
plugin fields your role can't edit.

- It is an ordinary save: the replaced text goes to the history, so a restore
  is undone by restoring the top version. Tasks and plugins get
  `page.saved` / `collection.item.saved` with `restored: true`.
- If someone saved since you opened the screen, nothing is restored and the
  screen shows the new comparison.
- A version that misses a [required field](required-fields.md) is not
  restored to a published entry. **Open in the form** fills the edit form
  with it, to complete and save.
- **Files have no history.** When the version uses an image that is no
  longer in the folder, the screen names it. The restore works; the image is
  missing until it is uploaded again under that name.

The notice *Someone else has changed this page* (an edit conflict) uses the
history too: it shows what the other person changed, or, when the version you
opened is not in the history, how your form differs from the saved text.

### Reading a comparison

*(blocks field by field: ≥ 0.66)* The history, the review of a
[proposed change](admin-access.md#pending-revisions--057) and the edit conflict show
the same comparison, in the words of the form:

- **Only what differs**, under the labels from the page's fields and the block's
  `schema.yaml`. Struck out = goes, highlighted = comes.
- **Values as the form shows them:** the label of a select's option, *yes* / *no*,
  the file name of an image. Text and Markdown are compared word by word.
- **Rows of a list** and **blocks** are paired by their content, not by their
  number: one that was *added*, *removed* or *moved* says so, and the ones after it
  stay out of the comparison. A moved one names its old place. A block that was
  both moved and rewritten beyond recognition shows as removed and added.
- **Layout blocks** say the column widths and what comes first on phones in words;
  the blocks in the columns are listed one by one.
- **Nothing is hidden.** A key the schema doesn't declare, a block of an unknown
  type or with an unreadable schema, and a value its field can't show appear as
  they are stored. Left out is only what means nothing: the order of keys, an empty
  value against a missing one, Markdown that renders the same.

## Languages, renames, deletes

- Every language has its own versions; the language tabs switch between them.
  Shared fields (`translate: false`) belong to the default language.
- A deleted translation can be restored from its tab → *History*; it comes
  back as a draft, without its old address.
- Renaming and moving take the history along, sub-pages included. (Folders
  renamed by hand leave it behind.)
- **Deleting a page or an item deletes its history**, with that of every
  sub-page. There is no trash. A new page at the same address starts empty.

## Who sees it

Whoever may edit the entry: the same check as the form's *Save*, `Roles:` and
menu-group roles included. A contributor sees the history of their own drafts
and entries in review; not of live ones, which they can only propose
changes to. A proposal itself is no version; publishing it stores the text it
replaced.

## Storage, backups, deploys

```
writable/history/pages/<path>/.v/_.<time>-<hash>.txt      default language
writable/history/pages/<path>/.v/en.<time>-<hash>.txt     a translation
writable/history/pages/<path>/.v/_.head                   who made the live version
writable/history/collections/<name>/<slug>/.v/…
```

The first line of a version is JSON (when, account id, how), the rest the
original file. It is outside `site/content/`, so it never gets into the content
index, search, relations, the sitemap or `/media`, nor into git with the
content.

- **Back up `writable/history/`** with `site/content/` if you want to keep
  it. Without it the site works and the lists are empty.
- **Deploys** must keep `writable/`, as for accounts and logs.
- `cache:clear` doesn't touch it.
- Personal data removed from a page stays in its versions until they are
  pushed out. To remove it at once, delete the page's `.v` folder.

The content is written first, the version after it. When the version can't be
stored (a full disk, permissions), the save stands, nothing older is deleted
and `writable/logs/app.log` gets a warning. That one version is lost.
