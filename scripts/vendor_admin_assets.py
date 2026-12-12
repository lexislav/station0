#!/usr/bin/env python3
"""Refresh the third-party admin libraries in admin/assets/vendor/.

The admin loads no JS / CSS from CDNs: these files ship in the package and
are served by `{adminPath}/assets/vendor/<file>`. To upgrade a library:

  1. change its version in LIBS below (and, for ToastUI, drop its old
     `sha256` values — the run prints the new ones to paste back);
  2. python3 scripts/vendor_admin_assets.py
  3. go through the check list in admin/assets/vendor/README.md;
  4. CHANGELOG entry.

`--check` downloads everything again and only compares with the files in
the repo (exit 1 on a difference) — nothing is written.

npm tarballs are checked against the registry's `dist.integrity` (sha512).
The ToastUI "all" bundle (editor + its dependencies in one file) exists only
on NHN's CDN, never in the npm package, so it is fetched from the versioned
CDN path and checked against the sha256 pinned here.
"""

from __future__ import annotations

import base64
import hashlib
import io
import json
import sys
import tarfile
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DEST = ROOT / "admin" / "assets" / "vendor"

TOASTUI = "3.2.3"
LIBS = [
    {
        "name": "ToastUI Editor",
        "version": TOASTUI,
        "license": "MIT",
        "home": "https://github.com/nhn/tui.editor",
        "files": [
            # (source URL, file name in admin/assets/vendor/, pinned sha256)
            (f"https://uicdn.toast.com/editor/{TOASTUI}/toastui-editor-all.min.js", "toastui-editor-all.min.js",
             "cc3638803b77b371cea29114691965748c8012305c3d43d21a7cf8245eb3aac4"),
            (f"https://uicdn.toast.com/editor/{TOASTUI}/toastui-editor.min.css", "toastui-editor.min.css",
             "9147d71078d5e6669f758e5a5b12497d77abe2f2a2d31452b4a1aaeee87b8fd6"),
            (f"https://uicdn.toast.com/editor/{TOASTUI}/theme/toastui-editor-dark.min.css", "toastui-editor-dark.min.css",
             "68d4eb725ef9040c9713a4b140a2bcbfd38a8aee91f1b476bb9c2425b02ccd15"),
            (f"https://raw.githubusercontent.com/nhn/tui.editor/editor@{TOASTUI}/LICENSE", "LICENSE-toastui-editor.txt",
             "1c7c070da956f0c3122883c1b4eb706b1b819971082ccde001fe2d241d90e3c0"),
        ],
    },
    {
        "name": "SortableJS",
        "version": "1.15.2",
        "license": "MIT",
        "home": "https://github.com/SortableJS/Sortable",
        "npm": "sortablejs",
        "members": [("package/Sortable.min.js", "sortable.min.js"), ("package/LICENSE", "LICENSE-sortablejs.txt")],
    },
    {
        "name": "js-yaml",
        "version": "4.1.0",
        "license": "MIT",
        "home": "https://github.com/nodeca/js-yaml",
        "npm": "js-yaml",
        "members": [("package/dist/js-yaml.min.js", "js-yaml.min.js"), ("package/LICENSE", "LICENSE-js-yaml.txt")],
    },
]


def fetch(url: str) -> bytes:
    req = urllib.request.Request(url, headers={"User-Agent": "station0-vendor-script"})
    with urllib.request.urlopen(req, timeout=60) as res:
        return res.read()


def collect() -> tuple[dict[str, bytes], list[str]]:
    """File name ⇒ bytes for every vendored file, and problems found."""
    out: dict[str, bytes] = {}
    problems: list[str] = []
    for lib in LIBS:
        if "npm" in lib:
            meta = json.loads(fetch(f"https://registry.npmjs.org/{lib['npm']}/{lib['version']}"))
            tgz = fetch(meta["dist"]["tarball"])
            algo, want = meta["dist"]["integrity"].split("-", 1)
            got = base64.b64encode(hashlib.new(algo, tgz).digest()).decode()
            if got != want:
                problems.append(f"{lib['npm']}@{lib['version']}: tarball integrity mismatch")
                continue
            with tarfile.open(fileobj=io.BytesIO(tgz)) as tar:
                for member, name in lib["members"]:
                    f = tar.extractfile(member)
                    if f is None:
                        problems.append(f"{lib['npm']}: {member} missing in the tarball")
                        continue
                    out[name] = f.read()
        else:
            for url, name, pinned in lib["files"]:
                data = fetch(url)
                digest = hashlib.sha256(data).hexdigest()
                if pinned is not None and digest != pinned:
                    problems.append(f"{name}: sha256 {digest} ≠ pinned {pinned}")
                    continue
                if pinned is None:
                    print(f"  {name}: sha256 {digest} (not pinned)")
                out[name] = data
    return out, problems


def readme(files: dict[str, bytes]) -> str:
    rows = []
    for lib in LIBS:
        names = [n for _, n in lib.get("members", [])] + [n for _, n, _ in lib.get("files", [])]
        src = f"npm `{lib['npm']}@{lib['version']}`" if "npm" in lib else f"uicdn.toast.com/editor/{lib['version']}/"
        rows.append(f"| [{lib['name']}]({lib['home']}) | {lib['version']} | {lib['license']} | {src} | "
                    + ", ".join(f"`{n}`" for n in names) + " |")
    sums = "\n".join(f"{hashlib.sha256(files[n]).hexdigest()}  {n}" for n in sorted(files))
    return f"""# Vendored admin libraries

Third-party JS / CSS used by the admin, shipped in the package so the admin
contacts no CDN. Served by `{{adminPath}}/assets/vendor/<file>?v={{{{ app.assetVersion }}}}`.
Do not edit these files: refresh them with `python3 scripts/vendor_admin_assets.py`
(the script and the upgrade steps are in the library repository; `--check`
compares with fresh downloads).

| Library | Version | Licence | Source | Files |
|---|---|---|---|---|
{chr(10).join(rows)}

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
{sums}
```
"""


def main() -> int:
    check = "--check" in sys.argv
    files, problems = collect()
    if problems:
        print("\n".join(problems), file=sys.stderr)
        return 1
    files_readme = readme(files)
    if check:
        diff = [n for n, data in files.items() if not (DEST / n).is_file() or (DEST / n).read_bytes() != data]
        if (DEST / "README.md").read_text() != files_readme:
            diff.append("README.md")
        for n in diff:
            print(f"differs: {n}", file=sys.stderr)
        print("ok" if not diff else f"{len(diff)} file(s) differ")
        return 1 if diff else 0
    DEST.mkdir(parents=True, exist_ok=True)
    for name, data in files.items():
        (DEST / name).write_bytes(data)
    (DEST / "README.md").write_text(files_readme)
    print(f"wrote {len(files)} files + README.md to {DEST.relative_to(ROOT)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
