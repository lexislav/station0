# Vendored admin libraries

Third-party JS / CSS used by the admin, shipped in the package so the admin
contacts no CDN. Served by `{adminPath}/assets/vendor/<file>?v={{ app.assetVersion }}`.
Do not edit these files: refresh them with `python3 scripts/vendor_admin_assets.py`
(the script and the upgrade steps are in the library repository; `--check`
compares with fresh downloads).

| Library | Version | Licence | Source | Files |
|---|---|---|---|---|
| [ToastUI Editor](https://github.com/nhn/tui.editor) | 3.2.3 | MIT | uicdn.toast.com/editor/3.2.3/ | `toastui-editor-all.min.js`, `toastui-editor.min.css`, `toastui-editor-dark.min.css`, `LICENSE-toastui-editor.txt` |
| [SortableJS](https://github.com/SortableJS/Sortable) | 1.15.2 | MIT | npm `sortablejs@1.15.2` | `sortable.min.js`, `LICENSE-sortablejs.txt` |
| [js-yaml](https://github.com/nodeca/js-yaml) | 4.1.0 | MIT | npm `js-yaml@4.1.0` | `js-yaml.min.js`, `LICENSE-js-yaml.txt` |

The ToastUI `-all` bundle contains the editor's own dependencies
(ProseMirror, etc.), each under its MIT-compatible licence as listed in the
upstream repository.

## Upgrade check list

- Page editor: Markdown / WYSIWYG switch, toolbar and its ⋯ overflow, image
  upload hook, dark theme (`toastui-editor-dark`, profile → Appearance).
- Clean paste (`paste.js`) from Word / Google Docs in a text block and the
  collection body.
- Drag & drop: page tree, stream records (custom order), blocks and list rows
  in the page editor (handles and ↑ ↓ keys).
- YAML block bodies (js-yaml) load and save.

## SHA-256

```
a07bc24468b9654ce76a547d47a2db282d07733b715db4c73a98bd63961f9550  LICENSE-js-yaml.txt
e94dfc31e800d169257569db270457c9f028440c9ccae41e7eb78b2db18f1298  LICENSE-sortablejs.txt
1c7c070da956f0c3122883c1b4eb706b1b819971082ccde001fe2d241d90e3c0  LICENSE-toastui-editor.txt
45dc3dd03dc07a06705a2c2989b8c7f709013f04bd5386e3279d4e447f07ebd7  js-yaml.min.js
ca68430703c4f5960e90735867c6e94d29b5a3de37107d8100e5a301007e9e6e  sortable.min.js
cc3638803b77b371cea29114691965748c8012305c3d43d21a7cf8245eb3aac4  toastui-editor-all.min.js
68d4eb725ef9040c9713a4b140a2bcbfd38a8aee91f1b476bb9c2425b02ccd15  toastui-editor-dark.min.css
9147d71078d5e6669f758e5a5b12497d77abe2f2a2d31452b4a1aaeee87b8fd6  toastui-editor.min.css
```
