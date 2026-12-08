#!/usr/bin/env python3
"""Stop hook: Claude may not stop until the session's work is logged in sessions/.

The session's changes come from git, as in `scripts/session_stats.py`: uncommitted files
and files of commits made during the session – only those this session wrote itself
(Write/Edit or a writing shell command), so parallel sessions never block each other.

When the session has not written its own log entry `sessions/<date>-<id8>.md` after its
last such change, stopping is blocked with a reminder of the rule in CLAUDE.md. A second
attempt (stop_hook_active) is let through, so there is no loop.
"""
import json
import sys
from pathlib import Path

PROJECT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(PROJECT / "scripts"))

import session_stats as stats  # noqa: E402


def changed_files(s):
    """Repo-relative paths the session changed, its own log entry excluded."""
    scope = stats.git_scope(s)
    if scope is not None:
        files = {path for _, _, per_file in scope for path in per_file}
    else:
        files = {stats.relative(what) for _, what, is_path in s["touches"] if is_path and stats.relative(what)}
    return {f for f in files if not f.startswith("sessions/")}


def log_times(s, short_id):
    """When the session wrote its own entry sessions/*-<id8>.md."""
    times = []
    for when, what, is_path in s["touches"]:
        rel = stats.relative(what) if is_path else what
        if rel and "sessions/" in rel and short_id in rel:
            times.append(when)
    return times


def main():
    try:
        data = json.load(sys.stdin)
    except json.JSONDecodeError:
        return
    if data.get("stop_hook_active"):
        return
    transcript = data.get("transcript_path")
    if not transcript or not Path(transcript).exists():
        return

    s = stats.analyze(Path(transcript))
    files = changed_files(s)
    if not files:
        return

    short_id = s["id"][:8]
    last_log = max(log_times(s, short_id), default=0)
    pending = sorted(path for path in files if max(stats.touch_times(path, s), default=0) > last_log)
    if pending:
        shown = ", ".join(pending[:5]) + (" …" if len(pending) > 5 else "")
        print(json.dumps({
            "decision": "block",
            "reason": (
                f"This session changed project files ({shown}) but its work log entry "
                f"sessions/<date>-{short_id}.md was not written or updated since. Run "
                f"`python3 scripts/session_stats.py {short_id}` and write or update the entry "
                "as described in sessions/README.md (rule in CLAUDE.md)."
            ),
        }))


if __name__ == "__main__":
    main()
