# Work log

One file per Claude Code session that changed something in this repository:
what was done, when, how long it took and what it cost. Development only — the
folder is `export-ignore`d, so it never ships in the Composer package.

- **File:** `sessions/<start date>-<first 8 chars of the session id>.md`. One file per
  session keeps parallel sessions (worktrees, PRs) from conflicting; numbers are
  assigned by start time when exported, not stored.
- **Numbers:** `python3 scripts/session_stats.py` (no argument = the newest session,
  or `<id prefix>`; `--json` for machine output). It reads the session transcript
  from `~/.claude/projects/` (main checkout and `.claude/worktrees/*`) and takes the
  change size from git.
- **Scope** = git lines (commits on any branch + uncommitted), only for files the
  session wrote itself — sessions overlap and can share a commit. Work done in the
  skeleton (`get-station0`) is not counted here.
- **Duration** = first to last message; *active* = without gaps over 5 min.
- **Tokens:** output = what Claude wrote (thinking included); input = what it read,
  mostly again and again from the cache.
- **Cost** = estimate from the Anthropic API price list (Opus 5.5 / 5.6: $4 input / $20
  output / $0.20 cache read per 1M tokens). With a Claude subscription it is not paid
  separately — it is there for comparison.
- **Git-only entries** (`<date>-git-<hhmm>.md`) cover the history before Claude Code
  transcripts exist (before 2026-09-21): commits grouped into bursts with no gap over
  4 h. Their duration is first to last commit, a lower bound, and has no Claude numbers.
- Entries up to 2026-12-08 were backfilled from transcripts and git (question-only
  sessions included); most of their
  "What" lines are the commit subjects.
- **Library and skeleton:** `../get-station0` keeps the same log (same scripts).
  A session started in one repo that changes the other gets an entry in both; each
  entry's Scope counts only its own repo, and the dashboard counts the session's
  time, prompts and cost once.
- Overview: `python3 scripts/export_stats.py --table`, or the dashboard (artifact
  "Station0 – development stats",
  https://claude.ai/artifact/YS8fdWgs6t4pyssbRVUKWT), which shows both repos
  (dataset `sessions` = this repo, `skeleton` = get-station0).

## Entry format

```markdown
# 2026-12-08 · Short topic

- **Session:** `<full session id>` · worktree `<name>` (when not in the main checkout)
- **When:** 2026-12-08 22:34 – 22:55 · **duration** 19 min active
  (or: 1 h 38 min (active 33 min))
- **Model:** Claude Opus 5.5
- **What:** 1–3 sentences for a human, not a file list.
- **Scope:** 21 files, +926 / −43 lines – `0014b31` (21 files, +926 / −43)
- **Claude:** 2 prompts, 91 model calls, 99 tool calls · output 59,345 tokens · input 19,844,769 (cache read 19,623,472) · ≈ $6.88
```

`scripts/export_stats.py` parses these lines — keep the wording and separators.

## Enforcement

`.claude/settings.json` runs `scripts/hooks/require_session_log.py` as a Stop hook:
a session that changed project files cannot finish until it has written its own
entry after its last change (a second attempt is let through). It also runs the
related repo's copy of the hook, so a session that changed the skeleton must log
there too.
