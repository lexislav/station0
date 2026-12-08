#!/usr/bin/env python3
"""Stop hook: Claude may not stop until the session's work is logged in sessions/.

The session's changes come from git, as in `scripts/session_stats.py`: uncommitted files
and files of commits made during the session – only those this session wrote itself
(Write/Edit or a writing shell command), so parallel sessions never block each other.

When the session has not written its own log entry `sessions/<date>-<id8>.md` after its
last such change, stopping is blocked with a reminder of the rule in CLAUDE.md. A second
attempt (stop_hook_active) is let through, so there is no loop.

The related repositories of `session_stats.RELATED_DIRS` (library ↔ skeleton) are checked
the same way, with their own copy of this hook: a session started in one that changed
the other must write an entry in that one's sessions/ too.
"""
import json
import os
import subprocess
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


def pending_reason(s):
    """Why this repo's log is behind for session `s`, or None."""
    files = changed_files(s)
    if not files:
        return None
    short_id = s["id"][:8]
    last_log = max(log_times(s, short_id), default=0)
    pending = sorted(path for path in files if max(stats.touch_times(path, s), default=0) > last_log)
    if not pending:
        return None
    shown = ", ".join(pending[:5]) + (" …" if len(pending) > 5 else "")
    return (
        f"This session changed files of {stats.MAIN_DIR.name} ({shown}) but its work log entry "
        f"{stats.MAIN_DIR.name}/sessions/<date>-{short_id}.md was not written or updated since. Run "
        f"`python3 {stats.MAIN_DIR}/scripts/session_stats.py {short_id}` and write or update the "
        f"entry as described in {stats.MAIN_DIR.name}/sessions/README.md."
    )


def related_reasons(data):
    """Run the related repositories' own copies of this hook (one level only)."""
    reasons = []
    for root in stats.RELATED_DIRS:
        hook = root / "scripts" / "hooks" / "require_session_log.py"
        if not hook.exists():
            continue
        r = subprocess.run([sys.executable, str(hook)], input=json.dumps(data), capture_output=True,
                           text=True, timeout=60, env={**os.environ, "SESSION_LOG_RELATED": "1"})
        try:
            out = json.loads(r.stdout or "{}")
        except json.JSONDecodeError:
            continue
        if out.get("decision") == "block":
            reasons.append(out.get("reason", ""))
    return reasons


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

    reasons = [pending_reason(stats.analyze(Path(transcript)))]
    if not os.environ.get("SESSION_LOG_RELATED"):
        reasons += related_reasons(data)
    reasons = [r for r in reasons if r]
    if reasons:
        print(json.dumps({"decision": "block", "reason": " ".join(reasons)}))


if __name__ == "__main__":
    main()
