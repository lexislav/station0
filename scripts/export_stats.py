#!/usr/bin/env python3
"""Turns the work log in sessions/*.md into data for the stats dashboard
(artifact "Station0 – development stats").

Reads every `sessions/<date>-<id>.md` (heading `# <date> · <topic>`, lines When / Scope /
Claude) and writes JSON `{rows, meta}` – one row per entry, numbered in order of start
time. `source` is `claude` (a transcript) or `git` (history before transcripts: no
Claude numbers, no active time). `meta` holds this script's text so the dashboard can
show how the numbers were made.

Usage:
    python3 scripts/export_stats.py [out.json]    # default .stats/sessions.json (gitignored)
    python3 scripts/export_stats.py --table       # Markdown overview table on stdout
"""
import json
import re
import subprocess
import sys
from pathlib import Path

PROJECT_DIR = Path(__file__).resolve().parent.parent
SESSIONS = PROJECT_DIR / "sessions"


def _repo_name():
    """Name of the main checkout's folder (station0 / get-station0), also from a worktree."""
    r = subprocess.run(["git", "-C", str(PROJECT_DIR), "rev-parse", "--path-format=absolute", "--git-common-dir"],
                       capture_output=True, text=True)
    common = r.stdout.strip()
    return Path(common).parent.name if r.returncode == 0 and common.endswith("/.git") else PROJECT_DIR.name


REPO = _repo_name()

HEADING = re.compile(r"^# (\d{4}-\d{2}-\d{2}) · (.+)$")
DUR = re.compile(r"(?:(\d+) h )?(\d+) min")
NUM = r"\d[\d,]*"


def num(s):
    return int(s.replace(",", ""))


def minutes(m):
    return int(m.group(1) or 0) * 60 + int(m.group(2))


def durations(text):
    """Text after **duration** → (active, wall) in minutes. Without pauses both are equal."""
    active = wall = None
    for m in DUR.finditer(text):
        before, after = text[:m.start()].rstrip(), text[m.end():].lstrip()
        if before.endswith("active") or after.startswith("active"):
            active = minutes(m)
        elif wall is None:
            wall = minutes(m)
    active = active if active is not None else wall
    return active, max(wall or 0, active or 0)


def parse_file(path):
    row = {"repo": REPO, "file": path.name, "date": "", "topic": "", "start": "", "source": "claude", "session_id": None,
           "active_min": 0, "wall_min": 0, "files": 0, "added": 0, "removed": 0, "commits": 0,
           "prompts": 0, "model_calls": 0, "tool_calls": 0,
           "output_tokens": 0, "input_tokens": 0, "cached_tokens": 0, "cost_usd": 0.0}
    for line in path.read_text(encoding="utf-8").splitlines():
        h = HEADING.match(line)
        if h:
            row["date"], row["topic"] = h.group(1), h.group(2).strip()
        elif line.startswith("- **Session:**"):
            m = re.search(r"`([0-9a-f-]{36})`", line)
            row["session_id"] = m.group(1) if m else None
            if "git only" in line:
                row["source"] = "git"
        elif line.startswith("- **When:**"):
            m = re.search(r"(\d{4}-\d{2}-\d{2} \d{2}:\d{2})", line)
            row["start"] = m.group(1) if m else row["date"]
            if "**duration**" in line:
                active, wall = durations(line.split("**duration**", 1)[1])
                row["wall_min"] = wall
                row["active_min"] = 0 if row["source"] == "git" else active
        elif line.startswith("- **Scope:**"):
            body = line.split("**Scope:**", 1)[1]
            f = re.search(r"(\d+) files", body)
            lines = re.search(rf"\+({NUM}) / −({NUM}) lines", body)
            row["files"] = int(f.group(1)) if f else 0
            if lines:
                row["added"], row["removed"] = num(lines.group(1)), num(lines.group(2))
            c = re.search(r"(\d+) commits:", body)
            row["commits"] = int(c.group(1)) if c else len(re.findall(r"`[0-9a-f]{7,}`", body))
        elif line.startswith("- **Claude:**"):
            m = re.search(rf"(\d+) prompts, (\d+) model calls, (\d+) tool calls · output ({NUM}) tokens"
                          rf" · input ({NUM}) \(cache read ({NUM})\) · ≈ \$([\d.]+)", line)
            if m:
                row.update(prompts=int(m.group(1)), model_calls=int(m.group(2)), tool_calls=int(m.group(3)),
                           output_tokens=num(m.group(4)), input_tokens=num(m.group(5)),
                           cached_tokens=num(m.group(6)), cost_usd=float(m.group(7)))
    return row


def parse():
    rows = [parse_file(p) for p in SESSIONS.glob("*.md") if p.name != "README.md"]
    rows.sort(key=lambda r: (r["start"], r["file"]))
    for i, r in enumerate(rows, 1):
        r["session"] = i
    return rows


def fmt_dur(m):
    h, m = divmod(m, 60)
    return f"{h} h {m} min" if h else f"{m} min"


def table(rows):
    print("| # | Date | Topic | Active | Lines | Output | Cost |")
    print("|---|---|---|---|---|---|---|")
    for r in rows:
        claude = r["source"] == "claude"
        active = fmt_dur(r["active_min"]) if claude else "–"
        output = f"{round(r['output_tokens'] / 1000)} k" if claude else "–"
        cost = f"≈ ${r['cost_usd']:.2f}" if claude else "–"
        print(f"| {r['session']} | {r['date']} | [{r['topic']}]({r['file']}) | {active} "
              f"| +{r['added']:,} / −{r['removed']:,} | {output} | {cost} |")
    c = [r for r in rows if r["source"] == "claude"]
    print(f"\n{len(rows)} entries ({len(c)} Claude sessions) · active {fmt_dur(sum(r['active_min'] for r in c))}"
          f" · +{sum(r['added'] for r in rows):,} / −{sum(r['removed'] for r in rows):,} lines"
          f" · ≈ ${sum(r['cost_usd'] for r in c):,.2f}")


def main():
    rows = parse()
    if "--table" in sys.argv:
        table(rows)
        return
    out = Path(sys.argv[1]) if len(sys.argv) > 1 else PROJECT_DIR / ".stats" / "sessions.json"
    meta = [
        {"label": "export_stats.py", "value": Path(__file__).read_text(encoding="utf-8"),
         "type": "code", "lang": "python"},
        {"label": "Input", "value": f"sessions/*.md ({REPO} repository)"},
    ]
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps({"rows": rows, "meta": meta}, ensure_ascii=False, indent=1), encoding="utf-8")
    print(f"{len(rows)} entries → {out}")


if __name__ == "__main__":
    main()
