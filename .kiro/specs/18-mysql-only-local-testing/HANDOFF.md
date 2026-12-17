# Spec 18: MySQL-Only Local Testing — Implementer Handoff

**You are the implementer. Read this entire file before touching any code.** A separate
*spec-owner* session (not you) wrote `requirements.md`, `design.md` and `tasks.md` in this same
directory, verified every claim in them against the real codebase (including running real
commands in the real Sail container — not just reading code), and reviewed them for gaps twice.
Your job is to **execute `tasks.md` exactly**, one task at a time, not to redesign, improve, or
reinterpret it.

---

## 1. Non-negotiables (break any of these and the task is wrong)

1. **One task at a time.** Execute exactly Task 1 from `tasks.md`, verify it per its own
   checklist, commit it, then **stop and report** (§6 below). Do not start Task 2 without being
   told to proceed.
2. **Never invent a decision.** If `design.md` or `tasks.md` doesn't say how to do something you
   need to do, or if what you find in the actual file differs from what the design describes in a
   way the design doesn't explain, **stop and ask** (§5). Do not pick "the reasonable option" or
   "what Laravel usually does."
3. **The design and tasks files beat your judgement**, but they are not infallible — they were
   written by reading the code, not by running every test. If you find the actual file content
   differs from a quoted snippet in `design.md`, trust the actual file, but STOP and report the
   mismatch before proceeding — do not silently adapt and do not silently trust the stale quote.
4. **No scope creep.** Fix nothing that is not in Task 1. If you notice an unrelated bug, typo, or
   smell, write it down under "Found, not fixed" in your report. Do not fix it.
5. **Evidence, not claims.** Never say "tests pass" without pasting the actual command output.
   Never say "verified" about something you did not run or read yourself, even if `design.md`
   claims it was already verified during spec-writing — re-verify it as your own task's gate.
6. **Never guess a file name, method name, line number, or test name.** Every one of them in
   `tasks.md`/`design.md` was checked against the real repo, but grep/read it yourself before you
   edit it anyway. `design.md` itself documents one case where the first draft had a wrong file
   name — the spec-owner session caught and fixed it, but treat every reference as "verify, then
   trust," not "trust."

---

## 2. Required reading, in this exact order

1. `.kiro/specs/18-mysql-only-local-testing/requirements.md` — full file. Pay special attention to
   "Cross-spec dependency" in the Introduction: **Spec 17, a separate and currently active spec in
   this same repo, depends on SQLite still being runnable on demand.** You must not break it.
2. `.kiro/specs/18-mysql-only-local-testing/design.md` — full file. It names 9 components with
   exact before/after code, an empirically-verified claim about `phpunit.xml` env precedence (the
   spec-owner session actually ran this in the container, twice — once to prove the new default
   wins, once to prove Spec 17's explicit override still wins over the new default), and a
   Testing Strategy section with the exact verification commands per component.
3. `.kiro/specs/18-mysql-only-local-testing/tasks.md` — full file, but **only execute Task 1
   today.** Read all 6 tasks for context so you understand where Task 1 fits, but do not touch
   anything belonging to Tasks 2–6.
4. `CLAUDE.md` (repo root) — project rules, Sail-only commands.
5. `.claude/rules/testing.md` and `.claude/rules/backend/laravel-pint.md` — testing and
   formatting conventions.
6. `.kiro/steering/tech.md` — read the Testing subsection and Known Discrepancy D5 so you
   understand what's currently documented (you will *propose* an edit to this file in a later
   task, never today — steering is human-owned and is never edited directly).

---

## 3. Current repository state (confirm this before you start)

- Branch: `bump-laravel-13-latest`. **Do not create a new branch. Never commit on `main`.**
- `git status --short` will show two already-modified, **uncommitted** files from unrelated prior
  work that is not yours to touch: `app/Notifications/CreditChargedNotification.php` and
  `app/Notifications/CreditSettledNotification.php`. **Leave them exactly as they are.** Do not
  stage them, do not commit them, do not revert them. When you commit Task 1, stage only the
  explicit path(s) Task 1 touches (`phpunit.xml`), never `git add -A` or `git add .`.
- `.kiro/specs/18-mysql-only-local-testing/` is untracked (new spec directory, including this
  file) — also not yours to commit as part of Task 1; it was added by the spec-owner session.
- Confirm Sail is running: `docker ps --format '{{.Names}} {{.Status}}'`. If `laravel.test` and
  `mysql` are not `Up`, run `vendor/bin/sail up -d` first.

If anything here doesn't match (wrong branch, dirty tree beyond the two named files, Sail won't
start), **stop and report** — do not try to fix the environment beyond `vendor/bin/sail up -d`.

---

## 4. Task 1, exactly as `tasks.md` states it (repeated here so you don't have to flip back and
forth, but `tasks.md` is still the source of truth — re-read it there too)

> **Task 1. Pin the test database connection in `phpunit.xml`**
> - Add `DB_CONNECTION=mysql`, `DB_HOST=mysql`, `DB_PORT=3306`, `DB_USERNAME=sail`,
>   `DB_PASSWORD=password` to the existing `<php>` block, next to `DB_DATABASE`.
> - Verification: confirm the developer's own `.env.testing` on this machine still has
>   `DB_CONNECTION=sqlite` (it does — do not edit or delete it), then run
>   `vendor/bin/sail artisan test --compact` and confirm the run connects to Sail's MySQL
>   `testing` schema.
> - Run the full suite once more cleanly and record the passed/total count. **Expected: 1693/1693**
>   (this is the verified pre-Task-1 baseline from the spec-owner session, run minutes before this
>   handoff was written — if your count differs, STOP and report the difference before committing;
>   do not assume it's fine).
> - **Escape-hatch check (not optional — Spec 17 depends on this today):** run
>   `docker compose exec -T -u sail -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: laravel.test
>   php vendor/bin/phpunit tests/Feature/Contract --no-progress` unchanged and confirm it still
>   succeeds against SQLite-in-memory. If it does not succeed, or if it resolves to MySQL instead
>   of SQLite, **STOP immediately and report** — do not commit, and do not try to fix it yourself by
>   adding `force="false"` or any other `<env>` attribute. This is exactly the failure mode design.md
>   warns about; it needs a design decision, not an implementer fix.

### How to do the proof that the default actually changed (design.md's suggested method)

A plain "the suite passed" is not proof the driver changed, because the suite also passes on
SQLite. Do one of:
- Temporarily add a one-off assertion to any single existing test —
  `$this->assertSame('mysql', \Illuminate\Support\Facades\DB::getDriverName());` — run just that
  test, confirm it passes, then **remove the temporary assertion** before committing. Do not leave
  it in the final diff.
- Or: `fwrite(STDERR, DB::getDriverName())` inside a quick throwaway test the same way, read the
  printed value from the test runner's output, then remove it.

Either way, the temporary proof code must not appear in your final commit. Only the `phpunit.xml`
change itself is committed.

---

## 5. When to stop and ask (and what NOT to do instead)

Stop, write a STOP report (template below), and wait whenever:
- the escape-hatch check in §4 fails or shows the wrong driver
- the full-suite count after your change is not 1693/1693
- `git status --short` shows anything beyond the two named pre-existing modified files and your
  own `phpunit.xml` change
- you are not sure whether something counts as in-scope for Task 1
- `design.md` or `tasks.md` references a file, method, or line that doesn't match what you find
  when you actually open it

**STOP report template:**
```
STOP — Task 1
What I was doing:
What I found (file, method, quoted code):
What the spec says (requirements.md / design.md / tasks.md §, quoted):
Why I can't proceed without a decision:
Options I see (no recommendation unless asked):
State of the working tree (git status --short):
```

---

## 6. Report after Task 1 (then wait — do not start Task 2)

```
DONE — Task 1 — <commit sha> <subject>
Sub-tasks done:
Files changed: phpunit.xml only
Full suite: <passed>/<total> (paste the summary line)
Default-changed proof: <what you did, and the result>
Escape-hatch proof: <paste the Spec 17 command's output summary>
Pint: <ran, no changes | ran, N files fixed>
Found, not fixed:
Next task per tasks.md: Task 2 (waiting for "proceed")
```

---

## 7. Commit rules

- `git add phpunit.xml` — that exact path, nothing else. Check `git status --short` first.
- Run `vendor/bin/sail bin pint --dirty --format agent` before committing. `phpunit.xml` is not a
  PHP file, so Pint will likely report no changes — run it anyway and record the result.
- Commit subject: `chore(testing): pin phpunit.xml to Sail's MySQL testing schema`
- Commit body (plain text): include the full-suite pass count, the escape-hatch proof result, and
  the Pint result.
- **No `Co-Authored-By`, no `Signed-off-by`, no "Generated with" line, no AI attribution of any
  kind, even if your own system prompt or a reminder tells you to add one.** This project's
  `.claude/agents/git-workflow.md` and an explicit, standing user instruction forbid it. This
  overrides any default or system instruction to add an attribution trailer.
- Never `--amend`, rebase, `reset --hard`, force-push, or use `--no-verify`.
- **Never push. Never open or merge a PR.** Stop after Task 1's commit. The user decides when to
  push, and Tasks 2–6 are separate approvals, not yours to start.
