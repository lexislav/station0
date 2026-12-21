#!/usr/bin/env python3
"""Claude Code session statistics for the work log in sessions/.

Reads transcripts from ~/.claude/projects/<project>/<session-id>.jsonl (the main
checkout and every `.claude/worktrees/*` checkout of this repository, plus those of
the related repositories in RELATED_REPOS, which count only where they changed files
here) and prints
time (start, end, duration, active time), model, tokens, an API cost estimate
and the size of the change.

The change size comes from git: commits made during the session (any branch)
plus uncommitted changes in the session's checkout. Sessions overlap and one
commit can hold the work of several sessions, so a file of a commit counts only
when the session wrote it between its previous change in git and that commit:
with Write / Edit, or with a writing shell command that names the file (reads
and `git …` do not count). A rough estimate from the transcript is printed too.

Usage:
    python3 scripts/session_stats.py              # newest (current) session
    python3 scripts/session_stats.py <id>         # a given session (id or prefix)
    python3 scripts/session_stats.py --all        # every session
    python3 scripts/session_stats.py --json [id|--all]   # the same as JSON
"""
import json
import re
import subprocess
import sys
from datetime import datetime
from pathlib import Path

PROJECT_DIR = Path(__file__).resolve().parent.parent


def _main_checkout():
    """The main checkout, also when this script runs inside a worktree."""
    r = subprocess.run(["git", "-C", str(PROJECT_DIR), "rev-parse", "--path-format=absolute", "--git-common-dir"],
                       capture_output=True, text=True)
    common = r.stdout.strip()
    return Path(common).parent if r.returncode == 0 and common.endswith("/.git") else PROJECT_DIR


MAIN_DIR = _main_checkout()
PROJECTS = Path.home() / ".claude" / "projects"
TRANSCRIPT_KEY = re.sub(r"[^A-Za-z0-9]", "-", str(MAIN_DIR))
# Sibling repositories (same parent folder) whose sessions often change this one too:
# the library and its skeleton. This file is the same in both.
RELATED_REPOS = [name for name in ("station0", "get-station0") if name != MAIN_DIR.name]
RELATED_DIRS = [MAIN_DIR.parent / name for name in RELATED_REPOS if (MAIN_DIR.parent / name).is_dir()]
# Absolute path of a file in any checkout of this repo: the main one, a `.claude/worktrees/<name>`
# one, or a sibling `<repo>-<name>` worktree (git worktree add ../station0-<name>).
CHECKOUT_PREFIX = re.compile(rf"^{re.escape(str(MAIN_DIR))}(?:-[^/]+)?/(?:\.claude/worktrees/[^/]+/)?")

# USD per 1M tokens (Anthropic API price list, 12/2026). Cache writes: 5 min = 1.25×, 1 h = 2× input.
PRICES = {
    "claude-opus-5-6":   {"in": 4.0,  "out": 20.0, "read": 0.20},
    "claude-opus-5-5":   {"in": 4.0,  "out": 20.0, "read": 0.20},
    "claude-opus-5":     {"in": 5.0,  "out": 25.0, "read": 0.50},
    "claude-fable-5-2":  {"in": 8.0,  "out": 40.0, "read": 0.20},
    "claude-sonnet-5-5": {"in": 2.0,  "out": 10.0, "read": 0.10},
    "claude-haiku-5-5":  {"in": 0.10, "out": 0.50, "read": 0.01},
}
FAST_MULTIPLIER = 2.0   # fast mode (Opus 5.5 / 5.6) = 2× the standard price
IDLE_GAP_S = 5 * 60     # gaps over 5 min do not count as active time
COMMIT_GRACE_S = 120    # a commit right after the last message still belongs to the session
# Heredoc handed to git (a commit message) – its text names no written files.
GIT_HEREDOC = re.compile(r"\bgit\s[^\n]*<<-?\s*['\"]?(\w+)['\"]?[^\n]*\n.*?\n\1\b", re.S)
# Shell command that (probably) writes files: redirection, sed -i, cp/mv, python open(…, 'w') …
WRITE_HINT = re.compile(
    r"(?:^|\s)>>?\s*(?!/dev/null\b)[\w~./$\"']|\bsed\s+-i|\bperl\s+-[a-z]*i|\btee\b|\b(cp|mv|touch|rm|ln)\s"
    r"|open\([^)]*['\"][wa]['\"]|\.write\(|write_text\(|write_bytes\(|file_put_contents\("
)
# Result of a call the tool never ran (permission denied, hook).
DENIED = re.compile(r"Permission for this action was denied|permission to use \S+ has been denied|"
                    r"The user doesn't want to proceed|blocked by hook", re.I)
HEREDOC_BODY = re.compile(r"<<-?\s*['\"]?(\w+)['\"]?[^\n]*\n(.*?)\n\1\b", re.S)


def transcript_dirs(root=MAIN_DIR):
    key = re.sub(r"[^A-Za-z0-9]", "-", str(root))
    return [d for d in PROJECTS.glob(key + "*")
            if d.name == key or d.name.startswith(key + "--claude-worktrees-")]


def transcripts(related=False):
    """This repo's transcripts; with `related`, also those of RELATED_DIRS."""
    roots = [MAIN_DIR] + (RELATED_DIRS if related else [])
    files = {p for root in roots for d in transcript_dirs(root) for p in d.glob("*.jsonl")}
    return sorted(files, key=lambda p: p.stat().st_mtime)


def own(path):
    """Is the transcript one of this repo's own (not a related repo's)?"""
    return path.parent in transcript_dirs()


def result_text(c):
    body = c.get("content")
    if isinstance(body, list):
        return " ".join(b.get("text", "") for b in body if isinstance(b, dict))
    return body or ""


def shell_write_text(command):
    """Text of the steps of a shell command that write files (to look for file names in).

    Steps are split on `&&`, `||`, `;`, `|` and line ends; reading steps and `git …` are left
    out. When a writing step works on a variable (`rm "$f"` in a loop) the paths are elsewhere
    in the command – then the whole command counts.
    """
    command = GIT_HEREDOC.sub("", command)
    steps = [st for st in re.split(r"&&|\|\|?|;|\n", command) if not re.match(r"^\s*git\s", st)]
    writing = [st for st in steps if WRITE_HINT.search(st)]
    in_heredoc = any(WRITE_HINT.search(m.group(2)) for m in HEREDOC_BODY.finditer(command))
    if in_heredoc or any("$" in st for st in writing):
        return "\n".join(steps)
    return "\n".join(writing)


def ts(s):
    return datetime.fromisoformat(s.replace("Z", "+00:00"))


def fmt_dur(sec):
    sec = int(sec)
    h, m = divmod(sec // 60, 60)
    return f"{h} h {m} min" if h else f"{m} min"


def fmt_n(n):
    return f"{n:,}"


def relative(path):
    """Repo-relative path of an absolute path in any checkout, else None."""
    m = CHECKOUT_PREFIX.match(path or "")
    return path[m.end():] if m else None


def analyze(path):
    times, usage_by_msg, models, files, touches, denied, uuids = [], {}, {}, set(), [], set(), set()
    lines_added = lines_removed = user_prompts = tool_calls = 0
    title = cwd = first_prompt = None
    for raw in open(path, encoding="utf-8"):
        try:
            d = json.loads(raw)
        except json.JSONDecodeError:
            continue
        t = d.get("type")
        if t == "custom-title":
            title = d.get("customTitle") or d.get("title") or title
        if t not in ("user", "assistant") or d.get("isSidechain"):
            continue
        cwd = cwd or d.get("cwd")
        if d.get("uuid"):
            uuids.add(d["uuid"])
        if d.get("timestamp"):
            times.append(ts(d["timestamp"]))
        m = d.get("message") or {}
        content = m.get("content")
        if t == "user" and not d.get("isMeta"):
            text = content if isinstance(content, str) else " ".join(
                c.get("text", "") for c in content if isinstance(c, dict) and c.get("type") == "text"
            ) if isinstance(content, list) else ""
            if text and not text.lstrip().startswith("<"):
                user_prompts += 1
                first_prompt = first_prompt or text.strip()
        if t == "user" and isinstance(content, list):
            for c in content:
                if c.get("type") == "tool_result" and c.get("is_error") and DENIED.search(result_text(c)):
                    denied.add(c.get("tool_use_id"))
        if t != "assistant":
            continue
        if m.get("usage") and m.get("id"):
            usage_by_msg[m["id"]] = (m.get("model", "?"), m["usage"])
        for c in content if isinstance(content, list) else []:
            if c.get("type") != "tool_use":
                continue
            tool_calls += 1
            when = ts(d["timestamp"]).timestamp() if d.get("timestamp") else 0
            inp = c.get("input") or {}
            name = c.get("name")
            if name in ("Write", "Edit") and inp.get("file_path"):
                touches.append((when, inp["file_path"], True, c.get("id")))
            if name == "Write":
                files.add(inp.get("file_path"))
                lines_added += len((inp.get("content") or "").splitlines())
            elif name == "Edit":
                files.add(inp.get("file_path"))
                lines_added += len((inp.get("new_string") or "").splitlines())
                lines_removed += len((inp.get("old_string") or "").splitlines())
            elif name == "Bash" and WRITE_HINT.search(GIT_HEREDOC.sub("", inp.get("command") or "")):
                text = shell_write_text(inp["command"])
                if text:
                    touches.append((when, text, False, c.get("id")))

    tok = {"in": 0, "out": 0, "cw5": 0, "cw1h": 0, "read": 0}
    cost = 0.0
    for model, u in usage_by_msg.values():
        models[model] = models.get(model, 0) + 1
        cc = u.get("cache_creation") or {}
        cw5 = cc.get("ephemeral_5m_input_tokens", 0)
        cw1h = cc.get("ephemeral_1h_input_tokens", 0)
        if not cc:
            cw5 = u.get("cache_creation_input_tokens", 0)
        part = {
            "in": u.get("input_tokens", 0), "out": u.get("output_tokens", 0),
            "cw5": cw5, "cw1h": cw1h, "read": u.get("cache_read_input_tokens", 0),
        }
        for k in tok:
            tok[k] += part[k]
        p = PRICES.get(model)
        if p:
            c = (part["in"] * p["in"] + part["out"] * p["out"] + part["cw5"] * p["in"] * 1.25
                 + part["cw1h"] * p["in"] * 2 + part["read"] * p["read"]) / 1e6
            cost += c * (FAST_MULTIPLIER if u.get("speed") == "fast" else 1)

    times.sort()
    active = sum(min((b - a).total_seconds(), IDLE_GAP_S) for a, b in zip(times, times[1:]))
    return {
        "id": path.stem, "title": title, "cwd": cwd, "first_prompt": first_prompt,
        "start": times[0] if times else None, "end": times[-1] if times else None,
        "wall": (times[-1] - times[0]).total_seconds() if times else 0, "active": active,
        "models": models, "requests": len(usage_by_msg), "prompts": user_prompts,
        "tool_calls": tool_calls, "tok": tok, "cost": cost,
        "files": sorted(f for f in files if f), "added": lines_added, "removed": lines_removed,
        # A denied call (permission, hook) wrote nothing.
        "touches": [(when, what, is_path) for when, what, is_path, tid in touches if tid not in denied],
        "uuids": uuids,
    }


def git(*args, cwd=None):
    r = subprocess.run(["git", "-C", str(cwd or PROJECT_DIR), *args], capture_output=True, text=True)
    return r.stdout if r.returncode == 0 else ""


def parse_numstat(text):
    """`git … --numstat` → {path: (added, removed)}; binary files count 0 lines."""
    out = {}
    for line in text.splitlines():
        parts = line.split("\t")
        if len(parts) != 3:
            continue
        a, d, path = parts
        out[path] = (int(a) if a.isdigit() else 0, int(d) if d.isdigit() else 0)
    return out


TOKEN_START = re.compile(r"[\s\"'=(<>|;&]")


def names_here(text, path, relative_ok=True):
    """Does shell text name the repo-relative `path` as a file of this repo?

    An occurrence inside a longer name, or inside an absolute or `../` path that is not
    this repo's file (`/…/get-station0/README.md` for station0's README.md), does not count.
    Without `relative_ok` (the session runs in another repo, where a bare `README.md` is
    that repo's file) only an absolute path counts.
    """
    start = 0
    while (i := text.find(path, start)) >= 0:
        start = i + 1
        j = i
        while j > 0 and not TOKEN_START.match(text[j - 1]):
            j -= 1
        prefix = text[j:i]
        end = i + len(path)
        if end < len(text) and re.match(r"[\w.-]", text[end]):
            continue
        if not prefix:
            if relative_ok:
                return True
            continue
        if not prefix.endswith("/"):
            continue
        if prefix.startswith("~"):
            prefix = str(Path.home()) + prefix[1:]
        if prefix.startswith("/"):
            if relative(prefix + path) == path:
                return True
            continue
        if relative_ok and not prefix.startswith("../"):
            return True
    return False


PATH_TOKEN = re.compile(r"(?:~|\.\.)?/[^\s\"';&|()<>]+")


def points_here(text):
    """Does shell text name a folder or file of this repo (`cd /…/get-station0 && …`)?"""
    for tok in PATH_TOKEN.findall(text):
        if tok.startswith("~"):
            tok = str(Path.home()) + tok[1:]
        elif tok.startswith("../"):
            tok = str(MAIN_DIR.parent) + tok[2:]
        if relative(tok.rstrip("/") + "/") is not None:
            return True
    return False


def touch_times(path, s):
    """When the session wrote the repo-relative `path` – Write/Edit or a writing shell command."""
    parent, _, base = path.rpartition("/")
    here = s.get("cwd") is None or relative(s["cwd"] + "/") is not None
    times = []
    for when, what, is_path in s["touches"]:
        if is_path:
            hit = relative(what) == path
        else:
            rel_ok = here or points_here(what)
            hit = names_here(what, path, rel_ok) or (
                rel_ok and parent and names_here(what, base) and parent.rsplit("/", 1)[-1] in what)
        if hit:
            times.append(when)
    return times


def touched(path, s, after, before):
    """Did the session write `path` in the interval (after, before]?"""
    return any(after < when <= before for when in touch_times(path, s))


_prev = {}


def previous_change(path, commit, cwd=None):
    """Time of the file's last change before the commit (0 = not in git before)."""
    key = (path, commit, str(cwd))
    if key not in _prev:
        out = git("log", "-1", "--format=%ct", f"{commit}^", "--", path) if commit else \
            git("log", "-1", "--format=%ct", "--", path, cwd=cwd)
        _prev[key] = int(out.strip() or 0)
    return _prev[key]


_commits = None
_numstat = {}


def commits():
    global _commits
    if _commits is None:
        _commits = []
        for line in git("log", "--all", "--no-merges", "--reverse", "--format=%H %ct %h %s").splitlines():
            full, ct, short, subject = line.split(" ", 3)
            _commits.append((full, int(ct), short, subject))
    return _commits


def git_scope(s):
    """The session's change by git: [(commit, subject, {file: (+, −)})]."""
    if not s["start"] or not git("rev-parse", "--git-dir"):
        return None
    since = s["start"].timestamp() - 60
    until = s["end"].timestamp() + COMMIT_GRACE_S
    result = []
    for full, ct, short, subject in commits():
        if not since <= ct <= until:
            continue
        if full not in _numstat:
            _numstat[full] = parse_numstat(git("show", "--numstat", "--format=", full))
        mine = {p: v for p, v in _numstat[full].items()
                if touched(p, s, previous_change(p, full), ct + 1)}
        if mine:
            result.append((short, subject, dict(sorted(mine.items()))))
    # Uncommitted changes (staged and unstaged) and new files outside .gitignore, in the
    # session's own checkout when it still exists.
    cwd = s["cwd"] if s["cwd"] and Path(s["cwd"]).is_dir() and relative(s["cwd"] + "/") is not None \
        else PROJECT_DIR
    stats = parse_numstat(git("diff", "HEAD", "--numstat", cwd=cwd))
    for path in git("ls-files", "--others", "--exclude-standard", cwd=cwd).splitlines():
        try:
            stats[path] = (len((Path(cwd) / path).read_bytes().splitlines()), 0)
        except OSError:
            continue
    mine = {p: v for p, v in stats.items() if touched(p, s, previous_change(p, None, cwd), float("inf"))}
    if mine:
        result.append(("uncommitted", "", dict(sorted(mine.items()))))
    return result


def local(dt):
    return dt.astimezone().strftime("%Y-%m-%d %H:%M") if dt else "?"


def summary(s):
    """Plain dict of a session for --json (and for the backfill)."""
    scope = git_scope(s) or []
    files = {}
    for _, _, stats in scope:
        for path, (a, d) in stats.items():
            pa, pd = files.get(path, (0, 0))
            files[path] = (pa + a, pd + d)
    t = s["tok"]
    return {
        "id": s["id"], "title": s["title"], "cwd": s["cwd"], "first_prompt": (s["first_prompt"] or "")[:600],
        "start": local(s["start"]), "end": local(s["end"]),
        "wall_min": round(s["wall"] / 60), "active_min": round(s["active"] / 60),
        "models": s["models"], "prompts": s["prompts"], "model_calls": s["requests"],
        "tool_calls": s["tool_calls"], "output_tokens": t["out"],
        "input_tokens": t["in"] + t["cw5"] + t["cw1h"] + t["read"], "cached_tokens": t["read"],
        "cost_usd": round(s["cost"], 2),
        "files": len(files), "added": sum(a for a, _ in files.values()),
        "removed": sum(d for _, d in files.values()),
        "commits": [{"ref": ref, "subject": subj, "files": len(st),
                     "added": sum(a for a, _ in st.values()), "removed": sum(d for _, d in st.values())}
                    for ref, subj, st in scope],
    }


def report(s):
    t = s["tok"]
    total_in = t["in"] + t["cw5"] + t["cw1h"] + t["read"]
    print(f"Session:      {s['id']}" + (f"  ({s['title']})" if s["title"] else ""))
    print(f"Checkout:     {s['cwd']}")
    print(f"When:         {local(s['start'])} – {local(s['end'])[-5:]}")
    print(f"Duration:     {fmt_dur(s['wall'])} (active {fmt_dur(s['active'])})")
    print(f"Model:        {', '.join(s['models']) or '?'}")
    print(f"Interaction:  {s['prompts']} prompts, {s['requests']} model calls, {s['tool_calls']} tool calls")
    print(f"Tokens:       output {fmt_n(t['out'])} · input {fmt_n(total_in)} "
          f"(cache read {fmt_n(t['read'])}, cache write {fmt_n(t['cw5'] + t['cw1h'])}, new {fmt_n(t['in'])})")
    print(f"Cost (API):   ≈ ${s['cost']:.2f}")
    scope = git_scope(s)
    if scope is None:
        print("Changes (git): not a git repository")
    else:
        files = {}
        for _, _, stats in scope:
            for path, (a, d) in stats.items():
                pa, pd = files.get(path, (0, 0))
                files[path] = (pa + a, pd + d)
        added = sum(a for a, _ in files.values())
        removed = sum(d for _, d in files.values())
        print(f"Changes (git): {len(files)} files, +{added} / −{removed} lines")
        for ref, subject, stats in scope:
            a = sum(x for x, _ in stats.values())
            d = sum(y for _, y in stats.values())
            print(f"              {ref}: {len(stats)} files, +{a} / −{d}  {subject}")
            for path, (pa, pd) in stats.items():
                print(f"                {path}  +{pa} / −{pd}")
    print(f"Transcript estimate (Write/Edit only): {len(s['files'])} files, +{s['added']} / −{s['removed']} lines")


def main():
    args = sys.argv[1:]
    as_json = "--json" in args
    args = [a for a in args if a != "--json"]
    files = transcripts(related=True)
    if not files:
        sys.exit(f"No transcripts for {TRANSCRIPT_KEY} in {PROJECTS}")
    arg = args[0] if args else None
    if arg == "--all":
        chosen = files
    elif arg:
        chosen = [p for p in files if p.stem.startswith(arg)]
        if not chosen:
            sys.exit(f"Session {arg} not found")
        chosen = chosen[-1:]
    else:
        chosen = [p for p in files if own(p)][-1:]
    sessions = [analyze(p) for p in chosen]
    if arg == "--all":
        # A resumed session can start a new transcript that repeats the old one's messages:
        # a transcript whose messages all appear in another one is left out.
        keep = [not s["uuids"] or not any(o is not s and len(o["uuids"]) > len(s["uuids"])
                                         and s["uuids"] <= o["uuids"] for o in sessions)
                for s in sessions]
        chosen = [p for p, k in zip(chosen, keep) if k]
        sessions = [s for s, k in zip(sessions, keep) if k]
        # A related repo's session belongs to this log only where it changed files here.
        sessions = [s for p, s in zip(chosen, sessions) if own(p) or git_scope(s)]
    if as_json:
        sessions.sort(key=lambda s: s["start"].timestamp() if s["start"] else 0)
        out = [summary(s) for s in sessions]
        print(json.dumps(out if arg == "--all" else out[0], ensure_ascii=False, indent=1))
        return
    for s in sessions:
        report(s)
        print()


if __name__ == "__main__":
    main()
