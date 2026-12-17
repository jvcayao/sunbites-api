# Spec 17: Frontend Code Quality and Backend Compliance · Implementation Plan

## Ground rules (read first, every session)

- **Read, in order:**
  1. `.kiro/steering/` (product, tech, structure);
  2. `requirements.md`;
  3. `design.md` (**§3 hazards before every task**);
  4. `HANDOFF.md`;
  5. the app's `AGENTS.md`.
- **One task at a time.** Run exactly one checkbox task (a numbered sub-task, or a task with no sub-tasks), verify it, commit it, then **stop and report**. Never start the next task until the spec owner or user says "proceed".
- **Never invent a decision.** If the design doesn't say how to do something, or the code differs from what the design describes, stop and report. Do not pick "the reasonable option".
- **No scope creep.** A bug, smell or typo outside the task goes in the report under "Found, not fixed".
- **Backend is the truth, and read-only.** For any code that reads a response or sends a request, read the fixture or backend file first (design §4.1) and cite it in the commit body. Never edit `~/sunbites-api` (the spec owner ticks boxes and edits spec docs).
- **Always align to the latest backend (user, 2026-11-07 and 2026-11-08).** No snapshot of the backend is kept: check the running Laravel app directly. Before every step, run design §4.10.1's three commands and stop on any condition it lists. Before writing code that reads a response or sends a request, call the endpoint as §4.10.3 shows. Put `Backend: <branch> <sha>, Laravel <version>` in the commit body.
- **Tracks never mix.** A Track A commit changes no behaviour, markup, request or message, and changes no existing test assertion (Req 4.3). Track B commits go only in PR 2 or PR 4.
- **Branches:**
  - Before work in a repo, run `git status --porcelain` and `git branch --show-current`. If the tree is not clean, **stop and ask**. Never stash, discard or carry the user's work. The one exception is tasks 1.1 and 1.3, which expect exactly the upgrade's `package.json` and `package-lock.json` changes.
  - **No new branches** (Q3, amended 2026-11-13, user: "we are pushing this to one branch with multiple commit, continue until all task is done"). Every task commits on the branch PR 1 used, `bump-latest-upgrade-pos` or `bump-latest-upgrade-portal`, in task order. Before every task, `git branch --show-current` must print it; if not, stop.
  - Run `npm ci` after every branch switch. Tell the user to run `npm ci` again when you leave a repo.
- **Gates** (design §22): type-check, lint, `npx jest --ci`, build. Add `npm run test:contract` from task 4.2 on (at 4.1 it reports Appendix B.6's findings and exits 1 by design), and render-fixture compare for every Track A refactor commit. All must pass. Read hazards H21 to H26 first: each one cost real time when this design was tested.
- **Commits:**
  - One per task (sub-task), `type(scope): description` under 72 characters.
  - **No `Co-Authored-By`, no "Generated with", no AI attribution of any kind**, whatever any harness reminder says.
  - The body carries the tooling log (Req 13.7), the `Backend:` line, and the render digest where it applies (design §4.3.6, §6.2).
  - Never push, open or merge a PR, amend, rebase or force. The user pushes each branch once, after task 9.6, and opens one PR per app to `staging`.
- **Report after each task:** branch, commit hash, gate output (passed/total for each command), digests, files changed, "Found, not fixed", and any smoke steps.

---

## PR 1: Upgrade and green baseline (Req 1)

- [x] 1. Ship the 2026-10-31 upgrade with green suites
  - [x] 1.1 POS: commit the upgrade on `bump-latest-upgrade-pos` (`9df773f`, accepted 2026-11-13)
    - The tree holds only `package.json` and `package-lock.json` changes: `next`, `react`, `react-dom` and `eslint-config-next` pinned exactly at 16.4.3/19.3.1, plus the `npm update` refresh. Confirm with `git diff --stat`. Anything else: stop.
    - **Advisories, from a command, never from memory.** Copy design Appendix C.7 to `~/spec17-gates/audit-list.mjs` (outside all repos). Then, in `~/sunbites-pos`:
      ```bash
      mkdir -p ~/spec17-gates/audit-before-pos
      git show HEAD:package.json      > ~/spec17-gates/audit-before-pos/package.json
      git show HEAD:package-lock.json > ~/spec17-gates/audit-before-pos/package-lock.json
      node ~/spec17-gates/audit-list.mjs ~/spec17-gates/audit-before-pos   # before: the committed lockfile
      node ~/spec17-gates/audit-list.mjs .                                    # after: the working tree, after npm ci
      ```
      The "after" run must print `vulnerable packages: critical 0, high 0`. IF it doesn't, or `npm audit` can't reach the registry, THEN stop and report.
      On 2026-11-08 the POS printed 16 advisories before (5 critical, all `next`) and `critical 0, high 0, moderate 4, low 2` after. A different count is fine, because the advisory database changes; a high or critical "after" is not.
    - Commit `chore(deps): upgrade Next 16.4.3 and React 19.3.1`. The body is HANDOFF §6.1's lines, then:
      ```
      Advisories fixed (npm audit --omit=dev of the previous lockfile):
      <every line of the "before" run, unchanged>
      After: <the "after" run's first line>
      ```
      The advisory lines are pasted as printed, even past 72 characters. Everything else in the body wraps at about 72.
    - Tests: none new. Run type-check, lint and build; the 2 known test failures are expected until 1.2.
    - _Requirements: 1.1, 1.2, 1.3_
  - [x] 1.2 POS: fix the two failing tests (test-only) (`bbbe843`, accepted 2026-11-13)
    - `app/(kitchen)/references/feedback/feedback.test.tsx`, line `expect(await screen.findByText("Reply sent.")).toBeInTheDocument();`: sonner 2.0.8 renders the text twice in jsdom (H12). Change it to `expect((await screen.findAllByText("Reply sent."))[0]).toBeInTheDocument();`. Verified.
    - `app/(kitchen)/students/[id]/_components/settle-credit-dialog.test.tsx`: Base UI moves focus just after the dialog opens and steals keystrokes (H21). Add this helper just below the `const API = …` line (`waitFor` is already imported), exactly as Prettier formats it. Then add `await focusSettled();` on the line before each of the 5 `await user.clear(amount);` lines. Proven: 8 of 12 failed before, 15 of 15 passed after; re-proven on 2026-11-08 with the upgrade (15 of 15 solo, 325/325 three runs).
      ```ts
      const focusSettled = () =>
        waitFor(() => expect(document.activeElement).not.toBe(document.body));
      ```
    - No component changes. Neither cause is visible to users, because nobody can type inside that first tick (Req 1.4). IF the tests still fail after this THEN stop and report.
    - Tests: the settle-credit file passes 15 solo runs with `--runTestsByPath` (it fails more often alone than in the suite), and the full suite passes 3 consecutive runs (Req 1.5).
    - Commit `test: make feedback toast and settle-credit tests deterministic`.
    - _Requirements: 1.4, 1.5_
  - [x] 1.3 Portal: commit the upgrade on `bump-latest-upgrade-portal` (`46717b5`, accepted 2026-11-13)
    - Same check as 1.1 (`package.json` + `package-lock.json` only).
    - **Advisories, from a command, never from memory.** Copy design Appendix C.7 to `~/spec17-gates/audit-list.mjs` (outside all repos). Then, in `~/sunbites-portal`:
      ```bash
      mkdir -p ~/spec17-gates/audit-before-portal
      git show HEAD:package.json      > ~/spec17-gates/audit-before-portal/package.json
      git show HEAD:package-lock.json > ~/spec17-gates/audit-before-portal/package-lock.json
      node ~/spec17-gates/audit-list.mjs ~/spec17-gates/audit-before-portal   # before: the committed lockfile
      node ~/spec17-gates/audit-list.mjs .                                    # after: the working tree, after npm ci
      ```
      The "after" run must print `vulnerable packages: critical 0, high 0`. IF it doesn't, or `npm audit` can't reach the registry, THEN stop and report.
      On 2026-11-08 the portal printed 43 advisories before (its committed lockfile is older than the POS's) and `critical 0, high 0, moderate 4, low 2` after.
    - Commit `chore(deps): refresh lockfile and upgrade Next 16.4.3 and React 19.3.1`, with the same body as 1.1.
    - Tests: all gates; the full suite passes 3 consecutive runs.
    - _Requirements: 1.1, 1.2, 1.3, 1.5_
  - [x] 1.4 Report both commits. (reported and accepted 2026-11-13; no push, because all phases now share one branch)

## PR 2: Track B1 contract fixes (Req 3; design §5)

- [x] 2. Fix F-1, F-2, F-3, F-4, F-5 and F-16 (same branch, after task 1.4)
  - [x] 2.1 F-1: POS inventory report (on `bump-latest-upgrade-pos`) (`fa1c020`, accepted 2026-11-13)
    - Re-verify design §5.1 against `get__api_v1_reports_inventory@ok.json` and `InventoryItem::status`, and cite both in the commit body.
    - Write `app/(kitchen)/reports/inventory/page.test.tsx` by copying design Appendix D.1 (7 tests). Run it, and confirm tests 1, 2, 3, 6 and 7 fail and 4 and 5 pass. IF the result differs THEN stop and report.
    - Apply the design §5.1 edits to `lib/api/reports.ts` and `page.tsx`. Leave `dashboard/page.tsx` unchanged.
    - Tests: the new file passes; all gates pass.
    - Commit `fix(reports): F-1 show inventory snapshot rows and statuses`.
    - _Requirements: 3.1, 3.4, 3.5, 2.3_
  - [x] 2.2 F-3: clear the POS cart on a branch switch (same branch) (`ae6580b`, accepted 2026-11-13)
    - Extend `components/branch-cache-sync.test.tsx` with design Appendix D.2 and confirm the two emptying tests fail and the null → B test passes.
    - Apply the design §5.3 edit to `components/branch-cache-sync.tsx`.
    - Tests: the extended file passes; all gates pass.
    - Commit `fix(pos): F-3 clear the cart when the branch changes`.
    - _Requirements: 3.3, 3.4_
  - [x] 2.3 F-2: portal wallet amounts (on `bump-latest-upgrade-portal`) (`db227de`, accepted 2026-11-13)
    - Re-verify against `get__api_v1_portal_students_{student}_wallet@ok.json`.
    - Update `wallet-tab.test.tsx` (design §5.2) and confirm the `+PHP 1,500.00` assertion fails.
    - Apply the design §5.2 edits to `types/portal.ts` and `wallet-tab.tsx`. Leave `lib/format.ts` unchanged.
    - Tests: all gates pass.
    - Commit `fix(wallet): F-2 format wallet amounts with separators`.
    - _Requirements: 3.2, 3.4, 3.5, 2.2_
  - [x] 2.4 F-4, approved 2026-11-08: Sales report Customer filter (POS; design §5.5) (`f4e0232`, accepted 2026-11-14)
    - Write `app/(kitchen)/reports/sales/page.test.tsx` by copying design Appendix D.3 **without** the test `shows order money with thousands separators (F-5)`, which task 2.5 adds; otherwise the F-4 commit would carry a failing test. Format the new file with Prettier. Confirm the Walk-In and Registered tests fail and "All Customers" passes. Apply the edit in both places (in `exportReport` the old key spans two lines; design §5.5). Don't run Prettier on this file (design §22).
    - Tests: Walk-In sends `is_walk_in=1`, Registered sends `0`, All Customers sends neither, `customer_type` is never sent. All gates pass.
    - Commit `fix(reports): F-4 send is_walk_in for the customer filter`.
    - _Requirements: 3.6, 2.3_
  - [x] 2.5 F-5, approved 2026-11-08: Sales and Billing money format (POS; design §5.5) (`2005b91`, accepted 2026-11-14)
    - Add the `(F-5)` test from design Appendix D.3 to the Sales test file, as the first test in `describe("SalesReportPage")`, exactly where D.3 has it. Add `app/(kitchen)/reports/billing/page.test.tsx` by copying design Appendix D.4. Confirm both money tests fail. They use values no summary card shows (design §5.5), because a test using a summary value passes before the fix. Apply the edits.
    - Tests: `-₱1,250.00` and `₱2,750.50` in Sales, and a ₱1,000+ amount in Billing. All gates pass.
    - Commit `fix(reports): F-5 format sales and billing money with separators`.
    - _Requirements: 3.6, 2.2_
  - [x] 2.6 F-16, approved 2026-11-08: show an unenrolled student instead of crashing (portal, same branch as 2.3; design §5.6) (`d46d719`, accepted 2026-11-14)
    - Re-verify that the backend's `app/Enums/EnrollmentStatus.php` still has exactly `enrolled`, `paused`, `unenrolled`, `banned` and `graduated`. IF it has changed THEN stop and report.
    - Write `components/enrollment-status-badge.test.tsx` and add the unenrolled case to `app/(portal)/students/page.test.tsx`, copying the code in design §5.6. Confirm the two unenrolled cases fail with `Cannot read properties of undefined (reading 'className')`, and `npm run type-check` fails with TS2820. IF anything else fails THEN stop and report.
    - Apply the design §5.6 edits to `types/portal.ts` (the two-line, Prettier-formatted form) and `components/enrollment-status-badge.tsx`.
    - Tests: the new tests pass; all gates pass, including `npm run format:check`. The suite had 108 tests in the 2026-11-08 rehearsal.
    - Commit `fix(portal): F-16 show unenrolled students instead of crashing`. Write it new: never push, merge or cherry-pick the local branch `hotfix/portal-unenrolled-child-crash`.
    - _Requirements: 3.6, 2.2_
  - [x] 2.7 **Checkpoint, no commit.** *(Done 2026-11-14. Track A base: POS `2005b91`, portal `d46d719`.)* In each repo: the full suite 3 consecutive runs and `TZ=UTC npx jest --ci`; record `git rev-parse --short HEAD` as the **Track A base** (task 8.3 builds it). Report the commits, both bases and the design §5.4 smoke steps, which the user runs before merging the branch at the end (design §20.1). Continue with 3.1 when the spec owner says.

## PR 3 phase: Track A (same branch, after task 2.7)

Unless a sub-task names one app, it runs in both: POS first, then portal, one commit per app. Each app's commit is its own stop-and-report step.

- [x] 3. Foundations
  - [x] 3.1 Upgrade `undici` in the Jest polyfill (design §13.4, D-5) (POS `fd9340e`, portal `2d935d0`, accepted 2026-11-14)
    - devDependency `undici` `^5.29.0` → `^6.29.1`. `jest.polyfills.ts` stays unchanged. Verified on Node 26 and Node 20.
    - IF MSW or any test fails on undici 6 THEN stop and report.
    - Tests: the full suite passes 3 consecutive runs; full `npm audit` reports no high or critical.
    - Commit `chore(test): upgrade undici to 6.29.1 in the Jest polyfill`.
    - _Requirements: 11.4_
  - [x] 3.2 TypeScript, ESLint and CI (design §13.1–§13.3, D-8) (POS `c0162d0`, portal `1463f70`, accepted 2026-11-14)
    - `tsconfig.json` options per design §13.2. `"type-check": "next typegen && tsc --noEmit"`. Portal `eslint.config.mjs` ignores `coverage/**`. `pr.yml` gains the Build step.
    - Tests: type-check, lint and build pass; the suite passes unchanged.
    - Commit `chore: modernise tsconfig, add build to PR CI`.
    - _Requirements: 11.1, 11.2, 11.3_
  - [x] 3.3 Coverage and render-fixture tooling (design §6.2, §6.3) (POS `79de502`, portal `6eadb1f`, accepted 2026-11-14)
    - **Copy design Appendix C.8: it has every file and the exact `jest.config.ts` diff, verified on 2026-11-14.** `collectCoverageFrom` per design §6.3. Run `npm run test:coverage`, and re-baseline the thresholds once to the new measurement, rounded down: POS `72, 43, 56, 56`, portal `80, 45, 48, 48` (branches, functions, lines, statements). Record the old and new numbers in the commit body.
    - Add `/.render-fixtures/` to `.gitignore` first (H27). Copy design Appendix C.3 to `__tests__/render-fixture.ts`, then run Prettier on it. Add `__tests__/clock.ts` and the `fakeTimers` switch in `jest.config.ts` (design §6.2), both as in Appendix C.8.
    - Tests: copy `__tests__/render-fixture.test.ts` from Appendix C.8. It unit-tests `normaliseRenderedHtml`: ids and every referencing attribute; `data-starting-style`, `data-ending-style`, `data-rootownerid`; `transition: none` and an emptied `style`; `blob:`; and that classes and other attributes stay untouched. Also: no-op when `RENDER_FIXTURES` is unset, and the missing-fixture message in compare mode.
    - Commit `test: count every source file in coverage; add render fixtures`.
    - _Requirements: 4.4, 4.5_

- [ ] 4. Backend compliance (design §4)
  - [x] 4.1 Contract check tooling (design §4.3) (POS `7730d62`, portal `6725812`, accepted 2026-11-14)
    - **Copy design Appendix C.9: it has every file, line placement and the 16-test file, verified on 2026-11-14.** Copy design Appendix C.1 to `__tests__/contract/capture.ts` (imported from `jest.setup.ts`) and Appendix C.2 to `scripts/contract-check.mjs`, then Prettier on both. Sail must be up in `~/sunbites-api`: the check reads the routes from Laravel. Add the capture `globalSetup`, `__tests__/contract/exceptions.json` (empty `[]`), the `test:contract` script, and `.contract-capture/` in `.gitignore`.
    - Tests:
      - `__tests__/contract/contract-check.test.ts`, one test per K-rule against small inline fixtures, including that K4, K7 and K8 don't fail the check;
      - one each for the CI skip (exit 0) and the local missing-directory failure (exit 1);
      - one for a stale exception (exit 1);
      - one that `/students/5/nonexistent` is K1 and `/students/deleted` picks the literal route over `students/{student}`;
      - one that a generic 404 with no recorded variant passes when the body has `message`.
    - Run `npm run test:contract` once. It must report exactly Appendix B.6's findings (POS 31 failing and about 88 notes; portal 11 failing and 6 notes) and exit 1: task 4.2 resolves them. A failure that isn't in B.6: stop.
    - Commit `test: add local contract check against backend fixtures`. The body carries the `Backend:` line (§4.3.6) and the first run's summary line.
    - _Requirements: 2.4, 2.5_
  - [x] 4.2 Typed mocks and first contract run (design §4.3.4, §4.4) (POS `deab7b0`, portal `a238358`, accepted 2026-11-14)
    - **First, in both apps:** apply Appendix C.9.1's exact diff to `scripts/contract-check.mjs` (two bugs: candidate ranking ignored the note/failure distinction; a `null` mock against a `{__map__}` fixture fell through to a false K-type), then Prettier. Add the two new tests it gives to `__tests__/contract/contract-check.test.ts` (18 tests total, up from 16). Run the suite and `npm run test:contract` once more before touching any mock: POS should now report 30 failing (was 31 — the ranking fix alone resolves `pos_students_lookup@ok-search`, no mock change needed for that row), portal unchanged at 11. If POS isn't 30, or portal moved, stop.
    - Add `satisfies <FEType>` to every JSON body in `__tests__/mocks/handlers.ts` and every per-test `server.use`, choosing each type by the six rules in design §4.4 ("Which type, for each body"). Make the B.6 "and the type" edits in this commit, as §4.4 says. Apply Appendix C.10's exact diff for the `pos_checkout` row. Run `npm run test:contract`.
    - Design Appendix B.6 lists every expected failure and its resolution (POS 31, portal 11 after F-2; the `pos_students_lookup@ok-search` row is now resolved by the script fix above, not a mock change). Work through that table. A failure that isn't in it: stop and report.
    - For each finding:
      - fix the mock data, only if no existing assertion changes;
      - or add the exception B.6 names, with its `backendRef`;
      - or, if fixing the data would change an assertion, stop and list it as a proposed F-item.
    - Tests: the suite passes with unchanged assertions; `test:contract` exits 0.
    - Commit `test: shape MSW data like the backend fixtures`. The body lists every finding and how it was resolved.
    - _Requirements: 2.2, 2.4, 2.5, 2.8_
  - [x] 4.3 Compliance audit (read-only; produces the report) (accepted 2026-11-14, Appendix B corrections in `c4a330d`)
    - Most of design Appendix B was filled in by the 2026-11-07 audit. This task checks it against today's backend and adds what the audit couldn't see:
      - B.1 to B.4: confirm against the current backend, by reading the code and calling GET endpoints directly (design §4.10.3). Report any row that's wrong, with `file:line`. Don't re-derive them from scratch;
      - B.2: trace the one opaque call, `preRegistrationApi.update` (`pre-registrations/[id]/page.tsx:298`), against `UpdatePreRegistrationRequest`;
      - error bodies (design §4.8): each reader of `ApiError.message`.
    - Report to the spec owner, who updates Appendix B and asks the user about any new F-item.
    - No commit in the app repos. No code changes.
    - _Requirements: 2.1, 2.2, 2.3, 2.6, 2.7, 2.8, 2.11_
  - [x] 4.4 Runtime-neutral type corrections (only the Appendix B rows the spec owner marks "A") (POS `2cd6fed`, portal `6100ef9`, accepted 2026-11-14)
    - Correct `types/*.ts` and `lib/api/*.ts` per design §4.5. A forced explicit conversion must give identical output (cite the code path). Includes `ApiError` (`message?`, portal `error` literals) where Appendix B marks it A.
    - Tests: the suite passes with unchanged assertions; `test:contract` exits 0; render fixtures are unchanged (compare mode, for any screen already characterized).
    - Commit `refactor(types): match API response types to the backend`. The body lists each row and the fixture cited.
    - _Requirements: 2.2, 2.7, 2.8_

- [x] 5. Characterization tests and render fixtures (design §6.1; one commit per sub-task)
  - Each sub-task:
    - writes or extends the screen test files listed;
    - loads every Appendix A file in its area;
    - covers the states, requests, actions and roles in design §6.1;
    - calls `expectRenderFixture` at each settled state;
    - records fixtures (`TZ=Asia/Manila RENDER_FIXTURES=record`).
  - Tests must pass on **unchanged** code. Commit `test(<area>): characterize <area> before refactor`, with the render digest.
  - [x] 5.1 POS students: list (`students/page.tsx`, including batch QR print and deleted students) and detail (`students/[id]/page.tsx`, every dialog and tab, the camera modal mocked at `getUserMedia`) (POS `98884d2` accepted 2026-11-15; found F-18, F-19)
    - _Requirements: 4.1, 4.2, 4.4, 4.6_
  - [x] 5.2 POS enrollment and pre-registrations (`enrollment`, `pre-registrations`, `pre-registrations/[id]`) (POS `f7ffcb9` accepted 2026-11-15; found F-20)
    - _Requirements: 4.1, 4.2, 4.4, 4.6_
  - [x] 5.3 POS references (inventory, users list, create and detail, branches, meal-planner, parents list and detail, subscription-config, system-settings, feedback) (POS `bb7d6b1`, `699eb61`, `1dfb5e7`, `e02ebcb`, accepted 2026-11-26; found and fixed the H10 fake-clock leak, POS `b0e8704` + portal `d373508`, accepted 2026-11-27)
    - _Requirements: 4.1, 4.2, 4.4, 4.6_
  - [x] 5.4 POS reports (activity, analytics and its `components/analytics/*`, billing, credits, daily-summary, inventory, sales, students, subscription, wallet and `wallet-history-panel`) and each `loading.tsx` (POS `8e3e778`, `f3b36d0`, `930de79`, `2720538`, accepted 2026-11-27; found F-21 to F-25)
    - _Requirements: 4.1, 4.2, 4.4, 4.6_
  - [x] 5.5 POS checkout (`(pos)/pos/page.tsx`, `components/pos/*`: menu grid, cart panel, student search, menu management, inventory tab, transaction history, receipt, void modal, insufficient-funds modal; `hooks/use-pos-keyboard-shortcuts.ts`) (POS `34c12bf`, `473b21c`, `13ee459`, `8b40064`, `113f4b3`, accepted 2026-11-27; found F-26 to F-29)
    - _Requirements: 4.1, 4.2, 4.4, 4.6_
  - [x] 5.6 POS shell and the rest: (POS `e3fe222`, `3c41d48`, `46ebda0`, `11edfef`, `3feb927`, `b3918a2`, accepted 2026-11-27; found F-30, F-31; notifications.test.tsx's render-fixture gap closed in `074771d`. All of task 5's POS work (5.1-5.6) is done)
    - `(kitchen)` and `(pos)` layouts (design §7.2 cases), `(kiosk)` layout and kiosk;
    - dashboard, notifications, announcements (list, create, detail), reminders (list and `[parentId]`);
    - `(auth)` login, branch, reset-password;
    - navigation, `reminder-bell`, `echo-provider`, `providers`, root layout and page;
    - `hooks/*` and `lib/api/*` in Appendix A.
    - _Requirements: 4.1, 4.2, 4.4, 4.6, 5.3_
  - [x] 5.7 Portal auth (login, activate, forgot-password, reset-password) and the `(portal)` layout (portal `8f58ccf`, `2e1ccd0`, accepted 2026-11-27; no new bugs, a component-duplication smell noted for task 6.3)
    - _Requirements: 4.1, 4.2, 4.4, 4.6, 5.3_
  - [x] 5.8 Portal dashboard, students list, student detail (shell, header, QR actions, all four tabs) (portal `e11b92c`, `d6b86cd`, `626566f`, `019b8b0`, `f5cf6c7`, accepted 2026-11-27; found F-32 to F-34)
    - _Requirements: 4.1, 4.2, 4.4, 4.6_
  - [x] 5.9 Portal feedback, profile, notifications, meal plan, public pre-registration (form and `lib/validation/pre-registration.ts` messages, reCAPTCHA provider mocked), `echo-provider`, `providers`, root layout and page (portal `61eeb0d`, `1afd36a`, `a5b52c9`, `9650e5d`, accepted 2026-11-28; found F-35 to F-37. **Task 5 complete in both apps.**)
    - _Requirements: 4.1, 4.2, 4.4, 4.6_

- [x] 6. Refactor (each commit: all gates, render fixtures compare unchanged, digest equal to the previous commit); all of 6.1-6.8 accepted 2026-12-03, both apps
  - [x] 6.1 Route shells and auth hydration (design §7.1, §7.2) (POS `dc47143`, portal `298f68e`, accepted 2026-11-30; render-fixture digest confirmed unchanged in both apps)
    - The 38 POS and 9 portal `page.tsx` that start with `"use client"` become server shells rendering `XScreen` from `_components/`. The other 6 stay as they are (design §7.1). The 7 dynamic routes follow the table in design §7.1 exactly. Fix relative imports. Add `lib/store/use-auth-hydrated.ts`, and use it in the `(kitchen)`, `(pos)` and `(portal)` layouts.
    - Before the commit, save the `Route (app)` table from `next build`. After it, the table must be identical, and the server smoke (design §7.1) must pass.
    - Tests: unit-test `useAuthHydrated`: `renderToString` gives empty HTML, and `hydrateRoot` gives no mismatch and then shows the children (set `IS_REACT_ACT_ENVIRONMENT`). Static-route tests don't change. Dynamic-route tests switch their render target to the screen in the same commit, because `next build` type-checks them (H24), and their assertions don't change.
    - Commit per app `refactor(app): thin page shells and auth hydration hook`.
    - _Requirements: 5.1, 5.2, 5.3, 9.3_
  - [x] 6.2 Split files over 400 lines (design §8; verbatim moves only)
    - One commit per sub-task:
      - [x] 6.2.a POS `students/[id]` (design §8 map); (POS `cd19ed4`, accepted 2026-11-30; screen file 3270→1276 lines, still over 400 as expected — `WalletTopUpModal`/`StatusPickerDialog` deferred to 6.3 may not be enough on their own, flagged for whoever picks up 6.3/that merge)
      - [x] 6.2.b POS `students` list; (POS `a01cdd5`, accepted 2026-11-30; 1851→924 lines, 6 new files; `SCHOOL_MONTHS`/`ENROLLMENT_STATUS_CONFIG` each duplicated once between the screen and a new file, correctly deferred to §9's dedup pass)
      - [x] 6.2.c POS enrollment and pre-registrations; (POS `c3fb014`, accepted 2026-11-30; hit H29, resolved by keeping `EnrollmentSuccessView` inline; enrollment 1358→767, pre-registration detail 814→471)
      - [x] 6.2.d POS references; (POS `505aabf`, `f980858`, `6d9911a`, `ec5d461`, `1e3346c`, `1165ece`, accepted 2026-11-30; a create/edit-user form duplication noted for §9, naming mismatch govt-ids-section vs government-ids-section)
      - [x] 6.2.e POS reports and `lib/api/reports.ts`; (POS `78e4c9e`, `1ca367d`, `99eee1d`, `1872ff1`, `80cd4f7`, `908055a`, `45f2756`, `9e42c46`, accepted 2026-11-30; `lib/api/reports.ts` 440→76 lines, split by domain into `lib/api/reports/*.ts`, zero caller changes; found a 5th `getDateRange` copy, registered in §9.1)
      - [x] 6.2.f POS checkout components, `notification-bell`, notifications, reminders, dashboard; (POS `d9877b1`, `0b39984`, `9839229`, `8609be2`, `f2eb681`, `50a163c`, `0f7f970`, accepted 2026-11-30; fixup `efb314e` for a missed prettier issue in 2 new files; last POS cluster in 6.2 — only 6.2.g (portal) remains)
      - [x] 6.2.g portal `pre-registration-form`, notifications page, `notification-bell`; (portal `58fb318`, `412cf4b`, `80d5a06`, accepted 2026-11-30; pre-registration-form 958→410, notification-bell 569→375, notifications-screen 582→543; found portal's own `NotificationDetailSheet` pair, registered in §9.2. **Task 6.2 (file splits, both apps) is complete.**)
    - Tests: existing tests unchanged; render fixtures unchanged; the size check (design §8) prints none of the files the sub-task covered.
    - Commit `refactor(<area>): split <file> into components`.
    - _Requirements: 6.1, 6.2, 6.3, 6.4_
  - [x] 6.3 One copy per helper and component (design §9); (POS `07b5cab` lib/format.ts, `0147f58` WalletTopUpModal/StatusPickerDialog, `f23f1ee` lib/api/photos.ts, `284c9c7` create/edit-user sections, `d67f718` FormField/FieldError, `b5a6b02`/`8c4b2e1`/`844e4da` TableRowSkeleton/StatusBadge/SummaryCard, `a8ef992`/`0012fd1` the singles; portal `653bca8` groupByDate/NotificationDetailSheet. Accepted 2026-12-01. 5 new F-items found and registered (F-38 through F-43, one F-42 later withdrawn as a non-issue), all deferred to PR 4 rather than resolved inline, per every difference-looks-like-a-defect call in this task)
    - POS `lib/format.ts`; the shared components (identical copies merged; same-named different components renamed); `WalletTopUpModal` and `StatusPickerDialog` merged with per-caller props (H4, H13); `lib/api/photos.ts` (H15). Portal `groupByDate` and `NotificationDetailSheet`.
    - Before each merge, diff the copies. The commit body records each difference and how it was kept. A difference that looks like a defect: stop and report (FB-04 / new F-item).
    - Tests: unit tests for `lib/format.ts` (null, 0, negatives, thousands, every copy's former call pattern) and `fetchAuthorizedImageUrl` (headers sent, object URL returned); render fixtures unchanged.
    - Commit per area `refactor(<area>): one copy of <helper|component>`.
    - _Requirements: 7.1, 7.2, 7.3, 7.4_
  - [x] 6.4 Data layer (design §10); accepted 2026-12-02. POS, 16 domains (`system` `e71acb3`, `parents` `8c899ad`, `users` `868d6d3`, `inventory` `bc79d45`, `menu` `11f7473`, `transactions` `864dbe1`, `enrollment` `dc1d113`, `branches` `7c27456`, `announcements` `fd6b1e3`, `feedback` `99b8578`, `meal-planner` `aa9f698`, `pre-registrations` `6c28797`, `notifications` `cfc0bfc`+`700f6a2` shared hooks, `reminders` `25feb5f`, `reports` `e2d39a7`, `students` `3547a59`/`4d39424`/`1bc8869`/`170d366`/`f0cf942`). Portal, 6 domains (`dashboard` `323f753`, `feedback` `677aeee`, `meal-plan` `fb35a71`, `profile` `32e152e`, `students` `adf5558`, `notifications` `84c3698`+`d5625f6` shared hooks). Every key verified byte-identical to its pre-existing literal; 2 new F-items (F-44 POS, F-45 portal — both the same delete-notification silent-failure gap, deferred to PR 4, not fixed here)
    - `lib/queries/{domain}.ts` per the design §10.1 table; every `useQuery`, `invalidateQueries`, `setQueryData` and `removeQueries` uses the factories; shared mutations in `hooks/`. One commit per domain group.
    - The commit body carries the before/after key and invalidation table (design §10.2), and it must be identical.
    - Any mutation found that leaves another screen stale is recorded for Appendix B §B.5 (FB-04), not fixed.
    - Tests: a unit test per domain file asserting each key factory equals today's literal; characterization request counts unchanged.
    - Commit `refactor(queries): define <domain> query keys and options once`.
    - _Requirements: 8.1, 8.2, 8.3, 8.4, 8.5_
  - [x] 6.5 POS role gates through `lib/permissions.ts` (design §4.7); accepted 2026-12-02 (POS `08115e3`, `0633930`, `86737d5`, `6e76558`, `8d5f0cb`, `f4f82f1`). 32 capabilities, every role list independently cross-checked against Appendix B.3's table and matched exactly. All 74 `roles.includes()` sites migrated except 2 (users-screen.tsx, branches-tab.tsx) that display a different staff record's role, not the viewer's — confirmed and correctly left alone. `lib/permissions.test.ts`: 132 tests, independently restates B.3's expected roles rather than re-deriving them from the map itself
    - One capability per distinct gate, each citing its backend route and `role:`. Today's role lists are kept even where Appendix B §B.3 marks a mismatch (those are F-items for PR 4).
    - Tests: `lib/permissions.test.ts` covering every capability × admin, manager, supervisor, cashier, plus one multi-role user; role characterization tests unchanged.
    - Commit `refactor(auth): route UI role checks through one capability map`.
    - _Requirements: 2.6, 7.2_
  - [x] 6.6 Zod 4 APIs and schema location (design §11.1); accepted 2026-12-02. POS (`9a2a752`, `21ae07d`, `8c87385`, `a59225c`, `b87ffa9`, `7f2df32`), portal (`e0cc0ed`, `3fc2d4e`, `9a83d28`, `e6fc028`). Found and documented **H30**: `z.email(msg).max(n)` leaks the email message into the too-big error — confirmed empirically, caught in 3 sites (2 POS, 1 portal, the portal one reverted before ever being committed), each kept on `z.string().email(msg)` instead. No new Appendix B.4 F-items — nothing here changed a field rule, only location and Zod 4 call shape
    - `z.flattenError`, `z.email`, `error`; schemas to `lib/validation/{domain}.ts`.
    - Tests: unit tests per validation file asserting the exact messages for each invalid input the characterization tests use, and that previously valid inputs still pass.
    - Commit per app `refactor(validation): Zod 4 APIs and shared schemas`.
    - _Requirements: 9.1, 9.2_
  - [x] 6.7 Remaining effect workarounds (design §7.3); accepted 2026-12-02. POS `bf4fc0b`, portal `ce99ef6`. QR print root now `{open && createPortal(cardGrid, document.body)}` (batch-qr-modal.tsx, not student-detail-screen.tsx as originally guessed); portal's wallet-tab alert input is now a derived value, and its sync effect turned out to be fully dead weight (the read-only view never read it); both apps' `echo-provider.tsx` now read `lib/echo-store.ts` via `useSyncExternalStore`, channel auth endpoints unchanged. Also surfaced **H31**: portal's known login-page flake isn't fully fixed by `--runInBand` as previously assumed — confirmed independently (2 failures in 11 consecutive runs), documented, not root-caused
    - The QR print root via `createPortal`; the portal wallet alert input derived; `lib/echo-store.ts` in both apps replacing the `setEcho` effect.
    - Tests: an echo store unit test (connect, disconnect and token change, subscribers notified); render fixtures unchanged (the print root DOM included).
    - Commit `refactor: replace setState-in-effect workarounds`.
    - _Requirements: 9.3_
  - [x] 6.8 Lint to zero (design §11.2); accepted 2026-12-03. POS `4d2131d` (7 reasoned disables, each checked individually — camera-modal.tsx's got its own "data: URL" wording rather than the blob-URL one, since it genuinely is a `canvas.toDataURL()` output), portal `a0c5a85` (was already at 0 warnings; implementer additionally hardened portal's `quality:validate` the same way, beyond the literal POS-only brief, since it had the identical enforcement gap). Both apps' `npm run quality:validate` verified to exit 0, not just a standalone `eslint .`
    - Reasoned single-line disables for the `<img>` cases and `client.ts:56`. `quality:validate` uses `eslint --max-warnings 0`.
    - Tests: `npm run quality:validate` passes; suite unchanged.
    - Commit `chore(lint): zero warnings, enforce in quality:validate`.
    - _Requirements: 9.4, 11.1_

- [x] 7. React Compiler, last in Track A (design §12; one commit per app); accepted 2026-12-03. POS `68dde48`+`b6ff00e`, portal `e5a1744`. Compile reports independently re-run and matched exactly: POS 321 files/248 compiled/304 fns/3 failed (branch-screen.tsx:42, camera-modal.tsx:48, contacts-tab.tsx:107), portal 87/63/89/2 failed (student-header.tsx:74, pre-registration-form.tsx:267) — no `"use no memo"` needed anywhere. `COMPILED_TESTS=1 TZ=Asia/Manila RENDER_FIXTURES=compare --runInBand` 100% clean both apps, 0 render differences. 3 new hazards found and documented: **H32** (next/babel defaults to the classic JSX transform under babel-jest unless `preset-react.runtime: "automatic"` is set explicitly — silently broke a portal test asserting on `console.warn`; baked the fix into design §12's own code block, not just noted as a hazard), **H26 widened** (2 more POS test files had the same jest-mock-hoist rejection, this time a value reference not a type name), **H31 addendum** (the known login-page flake reproduces far more reliably under `COMPILED_TESTS=1` without `--runInBand` — 3/3, confirmed independently). Manual `useCallback`/`useMemo` removed only where confirmed compiled and correctness didn't depend on referential stability (checked individually); `use-kiosk-lookup.ts`'s `reset`/`handleScan` correctly kept memoized (verified: `reset` is a real effect dependency that re-arms a `setTimeout` auto-reset timer). **This completes Track A (tasks 1-7) across both apps.**
  - Install `babel-plugin-react-compiler@1.0.0` exactly; set `reactCompiler` per D-6. Add the `COMPILED_TESTS` switch to `jest.config.ts` (design §12). In the POS, rename the two local types in `enrollment.test.tsx` (H26). Save design Appendix C.4 as `~/spec17-gates/compile-report.cjs` and run `node ~/spec17-gates/compile-report.cjs` from the app root. Remove manual `useCallback`/`useMemo` only in components reported as compiled; use `"use no memo"` with a reason for any component that misbehaves.
  - Tests: all gates; `COMPILED_TESTS=1 TZ=Asia/Manila RENDER_FIXTURES=compare npx jest --no-cache` passes with fixtures unchanged; route table identical; server smoke passes. The commit body carries the compile report summary (compiled / skipped / failed counts) and the full-stack smoke items to run (design §20.1).
  - Commit `perf: enable the React Compiler`.
  - _Requirements: 10.1, 10.2, 10.3, 10.4_

- [ ] 8. Final review and close-out of Track A
  - [x] 8.1 Read-only review (spec owner runs the `react-component-expert` agent over each app's Track A diff; Q8); reviews done 2026-12-03, findings reported and the user approved the full lists below. Each is a sub-task under Requirement 4 rules (tests unchanged, render fixtures unchanged) — diff the copies/check each site before merging or extracting, same discipline as task 6.3/6.4. One commit per sub-task or small related group, same convention as everywhere else in task 6.
    - **Portal:**
      - [x] 8.1.1 `notification-item.tsx`: add `"use no memo"` with a reason citing H33 — the compiler caches `relativeTime(notification.created_at)` keyed only on the timestamp, freezing the "5m ago" label forever. Confirmed by hand-compiling the file and reading the generated output. (portal `e4d6e57`, accepted 2026-12-03; re-verified by re-compiling and confirming zero `_c()` cache markers remain)
      - [x] 8.1.2 `notification-item.tsx`: delete the dead fallback path (`handleClick`, `onNavigate`, `expanded`, the `useRouter` import) — both real callers (`notification-panel.tsx`, `notification-group.tsx`) always pass `onCardClick`, so make it required and remove the rest. (portal `e4d6e57`, accepted 2026-12-03; implementer also found the dead path's `onMarkRead` call was redundant with both real `onCardClick` handlers already marking read independently)
      - [x] 8.1.3 Extract `useMarkAllNotificationsRead({ showSuccessToast })` — `invalidateAll()` + `markAllReadMutation` are still copy-pasted in `notification-panel.tsx` and `notifications-screen.tsx`, differing only by a success toast. (portal `577f9d0`, accepted 2026-12-03)
      - [x] 8.1.4 Bake `[notificationKeys.all, notificationKeys.unreadCount]` into `useMarkNotificationRead`/`useDeleteNotification` directly (all 5 callers pass the identical set), and give both hooks the same argument shape (pick one: positional or options object). (portal `577f9d0`, accepted 2026-12-03; `useMarkNotificationRead` is now zero-arg, `useDeleteNotification` keeps an optional options object)
      - [x] 8.1.5 Extract `useSyncSubscriptionFlag(students)` — the `has_subscription_student` sync effect is copy-pasted identically (apart from a variable name) into `feedback-screen.tsx`, `students-screen.tsx`, and `student-detail-shell.tsx`. (portal `3c53153`, accepted 2026-12-03; confirmed meal-plan-screen.tsx/portal-layout.tsx correctly left untouched — they only read the flag, no sync effect)
      - [x] 8.1.6 Break the circular import between `pre-registration-form.tsx` and its 6 section files: move `SectionCard`/`FieldError`/`FormField`/`SELECT_CLASSES`/`TEXTAREA_CLASSES`/`FormValues`/`ContactField` into a separate module (e.g. `form-primitives.tsx` + `types.ts`) that imports nothing from the form. (portal `9ffde46`, accepted 2026-12-03; confirmed zero remaining `from "./pre-registration-form"` imports in any section file)
      - [x] 8.1.7 Give the 5 pre-registration sections (that aren't `ContactsSection`) a typed `setField(key, value)` setter instead of the full `Dispatch<SetStateAction<FormValues>>`, matching `ContactsSection`'s existing narrower API; pass only the fields each section actually uses instead of the whole `values` object, so the compiler can skip re-rendering sections whose own fields didn't change. (portal `9ffde46`, accepted 2026-12-03; `ContactsSection`'s `values` narrowed too for consistency, its setter correctly left untouched)
      - [x] 8.1.8 `pre-registration-form.tsx`'s `useCallback` on `handleSubmit` does nothing (recreated every keystroke since `values` is a dependency, passed to a native `<form>`, and the compiler handles this anyway) — remove it. (portal `9ffde46`, accepted 2026-12-03; portal now has zero remaining `useCallback` anywhere; re-ran the compile report and confirmed this file still fails to compile for the same pre-existing try/finally reason, unaffected by this change)
      - [x] 8.1.9 `lib/queries/students.ts`: add `perPage` to `studentKeys.activity`'s key (today's one caller always passes 15, so this is a latent bug, not yet a live one); use `skipToken` for `spendingSummary(id: number | undefined)` instead of the `id!` cast, and drop `spending-insights.tsx`'s now-redundant `enabled: students.length > 0`; give `wallet()`/`activity()`'s filter params narrow types instead of plain `string`. (portal `fdb7e84`, accepted 2026-12-03; `WalletTypeFilter`/`ActivityMethodFilter`/`TimeFilter` exported, cast once at each tab's `onSelect` boundary, `FilterPills` itself correctly left plain-string since it's shared elsewhere)
      - [x] 8.1.10 Remove the no-selector `useAuthStore()` calls in `login-screen.tsx` and `profile-screen.tsx` (use selectors); have `profile-screen.tsx` call the store's existing `updateParent` instead of `store.login(store.token!, updated)`; change the Echo effect in `notification-bell.tsx` to depend on `parent?.id` instead of the whole `parent` object, so it doesn't tear down and re-register on every profile save. (portal `ae3f0f3`, accepted 2026-12-03; confirmed `updateParent` just does `set({ parent })`, so this also drops the `store.token!` assertion rather than relocating it; `profile/page.test.tsx` updated to assert `updateParent`, including a renamed test title and a stale comment fix, caught by actually running the tests)
      - [x] 8.1.11 Consolidate `activate-form.tsx`/`reset-password-form.tsx` into one `SetPasswordForm` taking the copy text as a prop — still 197-line near-duplicates after task 6.6 shared their schema. (portal `23465f9`, accepted 2026-12-03; all 6 real differences cataloged and confirmed, including `subtext` needing to be `(email) => ReactNode` since reset-password's is genuinely dynamic; both route `page.tsx`s and both test files confirmed unchanged, 24/24 tests re-run and passing)
      - [x] 8.1.12 `echo-provider.tsx`: add `() => null` as `useSyncExternalStore`'s third argument (server snapshot) — currently safe only because of how the layout gates rendering before hydration; defensive fix in case that ever changes. (portal `9e09691`, accepted 2026-12-03)
    - **Portal's 8.1.1-8.1.12 complete.**
    - **POS:**
      - [x] 8.1.13 Merge POS's own `groupByDate`/`NotificationDetailSheet` duplicates (`notification-bell.tsx` ↔ `notifications-screen.tsx`) — the portal pair was merged in task 6.3 (`653bca8`), POS's slipped through. Also resolves the import cycle between `notification-panel.tsx` and `notification-bell.tsx`. `announcements-screen.tsx`'s `groupByDate` is a genuinely different 2-bucket version — keeps its own name. (POS `54b5be1`, accepted 2026-12-04; matches portal's exact generic signature/file location; confirmed zero remaining duplicate defs and the import cycle genuinely broken in both directions)
      - [x] 8.1.14 Extract a shared `<CanteenIdCard student photoSrc qrValue />` — the ~160-line QR/ID card is copied across `batch-qr-modal.tsx` (×2: preview + print) and `enrollment-screen.tsx`'s success view; check `student-detail-screen.tsx`'s own print card too. Confirm real differences first (detail's placeholder fallback, enrollment's inline school-year math instead of `getSchoolYear`) and preserve them per-caller. (POS `4f9320d`, accepted 2026-12-04; merged batch-qr-modal's PrintCard/QrCard + student-detail-screen's print card into `components/students/canteen-id-card.tsx` with a print/preview variant prop, including detail's displayQr/qrValue split via an optional `qrDisplayText` prop; enrollment-screen's inline card correctly left untouched — its box styles and print show/hide styles share one div unlike the other two callers, so merging would break byte-identical fixtures, documented inline with an H29-style note; independently verified: tsc 0, eslint 0, format:check clean (3 pre-existing unrelated warnings), 92/92 suites, 1560/1560 tests, RENDER_FIXTURES=compare 100% clean)
      - [x] 8.1.15 Un-cycle the ~30 `_components/` child↔parent-screen import edges left over from task 6.2/6.3's re-export shims: point children directly at `@/lib/format`/`@/components/shared/*` instead of back through the screen file; move screen-local pieces (`CategoryBadge`, `LogTypeBadge`, `StatusBadge`, `DetailField`, `ReminderSendStatusBadge`, the flag-baked `FormField` wrappers) to sibling files. Consider making `ENROLLMENT_STATUS_CONFIG` an `EnrollmentStatusBadge` component, matching the shared-badge pattern. (POS `9eb2f18`, accepted 2026-12-04; 29 edges confirmed via grep, resolved either by repointing at the real canonical home (formatPeso/formatDate/formatDateTime/getDateRange/historyRowClass/PaymentBadge) or by relocating genuinely screen-local pieces to new sibling files with both screen and child repointed; found and fixed a 6th `historyRowClass` duplicate task 6.3 missed (`inventory-report-screen.tsx`); inventory-report's `DatePreset`/`getPresetDates` relocated verbatim per F-38, bug untouched; `ENROLLMENT_STATUS_CONFIG` correctly left alone — not part of any cycle. 63 files (18 new, 45 modified), independently verified: tsc 0, eslint 0, format:check clean (3 pre-existing unrelated warnings), 92/92 suites, 1560/1560 tests, RENDER_FIXTURES=compare 100% clean)
      - [x] 8.1.16 Fix 8 more `setState`-in-effect-via-`startTransition` sites task 6.7 didn't cover (`branches-screen.tsx`, `feedback-detail-sheet.tsx`, `edit-dialog.tsx`, `meal-planner-screen.tsx`, `edit-days-dialog.tsx`, `system-settings-screen.tsx`, `edit-amount-dialog.tsx`, `inventory-tab.tsx`) — same derived-draft-state pattern `settle-credit-dialog.tsx` already uses correctly (`draft ?? fromProps`, reset in the close handler). (POS `3082691`, accepted 2026-12-04; 6 sites follow the standard dialog shape exactly, `inventory-tab.tsx`'s draft correctly falls back to a fixed default object matching the original effect; `meal-planner-screen.tsx` uses two drafts scoped to `{month, week}` instead (no dialog/onClose, state was synced from a tab-keyed query) with explicit clears in both mutations' `onSuccess`; `feedback-detail-sheet.tsx`'s draft keyed by `feedback.id` is a genuine, intended behavior change — Mark as Read no longer wipes an in-progress reply draft — registered as **F-55** (shipped, not deferred, since it's the direct consequence of the task's own prescribed pattern). Independently verified all 8 diffs: tsc 0, eslint 0, format:check clean (3 pre-existing unrelated warnings), 92/92 suites, 1560/1560 tests, RENDER_FIXTURES=compare 100% clean)
      - [x] 8.1.17 Clear the 3 remaining React Compiler bailouts found in task 7: `contacts-tab.tsx:107`'s redundant dynamic `import("sonner")` (already statically imported at the top of the file) → call `toast.success(...)` directly; hoist `camera-modal.tsx`'s and `branch-screen.tsx`'s value-block expressions (a ternary and a `?? null`) to a `const` above their `try` blocks. (POS `9e9b640`, accepted 2026-12-04; re-ran the compile report myself, confirmed 0 failed)
      - [x] 8.1.18 `pos-screen.tsx`/`cart-panel.tsx`/`use-pos-keyboard-shortcuts.ts`: replace the whole-store `useCartStore()` subscriptions with per-field selectors (or `useShallow`), so a cart change doesn't re-render the whole screen or tear down/re-add the window keydown listener every time. (POS `fd944d1`, accepted 2026-12-04; all 3 destructures split into individual `useCartStore((s) => s.field)` selectors — 5 in pos-screen.tsx, 10 in cart-panel.tsx, 4 in use-pos-keyboard-shortcuts.ts; `lib/store/cart.ts` correctly left untouched since every selector returns a primitive/stable-reference field, no shallow-equality helper needed; independently verified: tsc 0, eslint 0, format:check clean (3 pre-existing unrelated warnings), 92/92 suites, 1560/1560 tests, RENDER_FIXTURES=compare 100% clean)
      - [x] 8.1.19 Type `WalletTopUpModal`/`StatusPickerDialog`'s `invalidateKeys` prop as `QueryKey[]` instead of `(string | number)[][]`, removing the `[...studentKeys.detail(id!)]` spreads at every call site; give `useMarkNotificationRead`/`useDeleteNotification` the same argument shape and bake in their shared invalidation set, same as 8.1.4. (POS `575ca4e`, accepted 2026-12-04; sent back once — the first pass retyped both components but skipped the call-site spread cleanup the task explicitly asks for; confirmed locally with `tsc --noEmit` that the spreads are genuinely unneeded now, not just cosmetic, before asking for it; the redo removed spread + wrapping at all 4 sites in students-screen.tsx and student-detail-screen.tsx; `useMarkNotificationRead`/`useDeleteNotification` already had this shape from task 6.4, confirmed, no change needed. Independently verified: tsc 0, eslint 0, format:check clean (3 pre-existing unrelated warnings), 92/92 suites, 1560/1560 tests, RENDER_FIXTURES=compare 100% clean)
      - [x] 8.1.20 Fix the query-factory footguns: `studentQueries.detail`/`parentQueries.detail`/`inventoryQueries.logs` all take a nullable id and cast with `id!` — switch to `skipToken` so callers can drop `enabled`; add a `parsePositiveInt` guard to `user-detail-screen.tsx`'s raw id parse, matching the student/parent detail screens. (POS `88a67b1`, accepted 2026-12-04; sent back once — the first pass fixed students/parents/users but skipped `inventoryQueries.logs` entirely, despite it being explicitly named; the redo added the same skipToken conversion there and dropped `logs-dialog.tsx`'s now-redundant manual `enabled`. `userQueries.detail`/`userKeys.detail` widened to `number | null` as a reasonable addition supporting `user-detail-screen.tsx`'s new `parsePositiveInt` guard (not itself named by the task, but needed for it). `pre-registration-detail-screen.tsx`'s existing `enabled: !Number.isNaN(id)` correctly left alone — a style difference, not a missing guard. Independently verified: tsc 0, eslint 0, format:check clean (3 pre-existing unrelated warnings), 92/92 suites, 1560/1560 tests, RENDER_FIXTURES=compare 100% clean)
      - [x] 8.1.21 Replace the 4 inconsistent manual-timer search-debounce implementations (`users-screen.tsx`, `feedback-screen.tsx`, `students-report-screen.tsx`, and `menu-grid.tsx`'s client-side filter) with the existing `hooks/use-debounce.ts`. (POS `c3b4a09`, accepted 2026-12-04; sent back once — the first pass's students-report-screen.tsx conversion broke "Clear filters" (previously instant, now waited out the full 300ms debounce since `search` was purely derived), self-flagged by the implementer but under-weighted as "minor/untested"; confirmed it was a real, visible regression with no existing test coverage before sending back. Redo derives the effective value as `searchInput === "" ? "" : debouncedSearch` and adds a regression test with a 150ms timeout bound. users-screen.tsx/feedback-screen.tsx/menu-grid.tsx's conversions were correct on the first pass. `student-search-input.tsx`'s debounce correctly left alone — debounces an imperative mutation off an uncontrolled scanner ref, not a React state value. **All of task 8.1 (POS 8.1.13-8.1.21, portal 8.1.1-8.1.12) is now complete.** Independently verified: tsc 0, eslint 0, format:check clean (3 pre-existing unrelated warnings), 92/92 suites, 1561/1561 tests, RENDER_FIXTURES=compare 100% clean)
    - _Requirements: 13.5_
  - [x] 8.2 Raise coverage thresholds to the measured values (never lower); accepted 2026-12-03. POS `59c7924` (72/43/56/56 → 88.85/83.62/96.51/96.51), portal `1b534da` (80/45/48/48 → 93.75/87.65/97.35/97.35). Both threshold sets independently re-verified against the real measured coverage. Portal's acceptance was briefly held: the implementer's first "10 clean runs" check used two flawed greps that couldn't actually detect a failing test; a corrected check found `npm run test:coverage` reproduces H31 ~10/10 (worse than COMPILED_TESTS, and unlike that case `--runInBand` does not help) — independently confirmed, and confirmed the coverage percentages themselves are correct and unaffected. H31 addended accordingly
    - Tests: `npm run test:coverage` passes at the new thresholds.
    - Commit `test: raise coverage thresholds to measured values`.
    - _Requirements: 4.5_
  - [x] 8.3 Close-out check and handover (accepted 2026-12-04). Size check found 9 POS files over 400 lines, crossed because of task 8.1.16's own accepted work (meal-planner-screen.tsx) plus several long-pre-existing; user decided to split all 9 now. 8 split verbatim (POS `5e10bad`, `060fdf4`, `b6b45ba`, `1a15072`, `26c95f9`, `09fcc63`, `42f9b5b`, plus `enrollment-screen.tsx`'s H29 recurrence independently reproduced and resolved as a documented exception, not a split — `d919119`), each independently re-verified byte-verbatim with clean gates. Full gates then surfaced 2 more H10-category faked-clock failures (POS `972b771`) and a `test:contract` gap never actually run as a task-8 acceptance gate before now: POS had 44 mismatches (root-caused against the backend's own passing contract suite — fixtures are accurate, POS's own mocks had drifted; fixed `11379c4`), portal had 7 (6 safe mock-fidelity gaps fixed `ebe2767`; the 7th a confirmed real production bug — the login "account not activated" banner can never show because the real backend returns 401, which `lib/api/client.ts` intercepts globally before the mocked-403 test's body-check ever runs — registered as **F-58**, deferred to PR 4, with an accepted `exceptions.json` entry so the gate reports the known gap instead of an unreviewed one, portal `d5005d7`). `css-diff.cjs` clean both apps; `compare.mjs` against the Track A base (POS `2005b91`, portal `d46d719`) found only pre-existing, non-regressing crashes (identical on base and changed build) — grouped into **F-56** (6 hardcoded enum/status lookups with no fallback) and **F-57** (a portal hydration-mismatch on `/pre-register`), both PR 4; one `LOOK` line (`/kiosk`, same HTML/different pixels) opened and explained as a running animation. All three F-items registered in design.md Appendix B.0 (`aa8e897` H29 addendum, `e0c1da5` F-56/F-57, `de07430` F-58). Independently re-ran every gate myself as the final check: both apps' full suites, `TZ=UTC`, `RENDER_FIXTURES=compare`, the size check, and `test:contract` (POS 0 failing/8 exceptions, portal 0 failing/10 exceptions) all clean. Full-stack smoke checklist (design §20.1) and the login-bug fix approach (F-58) reported to the user; both still await the user before task 9 begins. Named for design §4.9: none — no commit in task 8 relies on Spec 16 reaching production first.
    - _Requirements: 6.1, 4.5, 2.10_

## PR 4 phase: Track B2 (same branch, after task 8.3; failing test first except FB-01)

- [ ] 9. Approved fixes
  - [x] 9.0 Next.js security upgrade, both apps (design §13.4 addendum). Done (POS `d387b0d`, portal `68c810f`), accepted 2026-12-05. First pass left `next` on a caret range (`npm install` defaults to one, `save-exact` isn't set in either app) and skipped `eslint-config-next`, breaking task 1.1's original exact-pin convention — sent back; redo used `--save-exact` and bumped both to `16.5.0` exact, confirmed in `package.json` and `node_modules`. Also rolled in portal's missing `--runInBand` on the `test:contract` script (H31 — the one gate command that had never gotten it). Independently re-verified both apps myself: installed versions, full suite, `RENDER_FIXTURES=compare`, `test:contract` (POS 0 failing/8 exceptions, portal 0 failing/10 exceptions), size check, and confirmed `npm audit` no longer lists `next` at all (was 7 advisories) and `next build` no longer prints the `SecurityFatalError` nudge.
  - [x] 9.1 FB-01: POS token comment (design §15.1). Done (POS `0c4c0de`), accepted 2026-12-05. The old docblock was simply wrong (claimed `partialize` excluded the token; it includes it at line 38), not describing an unimplemented intent. New sessionStorage test logs in, reads the `sunbites-pos-auth` entry, resets the live store's state, restores the sessionStorage snapshot (the reset would otherwise re-persist nulls over it), then calls `useAuthStore.persist.rehydrate()` and confirms the token/user return. Independently verified: docblock matches design's exact text, test logic sound, suite 1562/1562, `TZ=Asia/Manila RENDER_FIXTURES=compare` clean, type-check 0, lint 0, format:check clean (3 pre-existing unrelated warnings).
    - _Requirements: 14.1, 14.2_
  - [x] 9.2 FB-02: error screens (design §15.2). Done (POS `068b1b3`, portal `2d94583`), accepted 2026-12-05. Next 16.5 made `retry` (re-fetch and re-render the segment) the primary recovery prop on `error.tsx`/`global-error.tsx`, demoting `reset` — confirmed myself against `node_modules/next/dist/docs/app/api-reference/file-conventions/error.md`, matches design's own test wording ("Try again calls `retry`") exactly, so every wrapper uses `{ error, retry }`. jsdom 26 (bundled with jest-environment-jsdom 30.5.2) makes `window.location.reload` permanently non-configurable — confirmed empirically myself (`Object.defineProperty` throws "Cannot redefine property: reload") — so `error-screen.tsx` calls a one-line `lib/browser.ts#reloadPage()` seam instead, mocked in tests; both files byte-identical between apps, confirmed via `diff`. `ErrorScreen`'s shape, both apps' copy, and every file list matches design §15.2 exactly. Caught my own staging mistake before it stuck: a `git add -A` in POS briefly swept in the implementer's uncommitted 9.3 WIP (`student-detail-screen.tsx` + a new test file) — caught from the commit's file list, undone with `git reset --soft HEAD^`, re-split correctly, WIP confirmed intact afterward. Independently verified both apps: POS suite 1579/1579, portal 384/384, `RENDER_FIXTURES=compare` clean both (`TZ=Asia/Manila`), type-check/lint 0 both, format:check clean both, `test:contract` unchanged both (POS 8 exceptions, portal 10), size check clean both.
    - _Requirements: 14.3, 13.4_
  - [x] 9.3 FB-03: the detail-page top-up refreshes the student list (design §15.3). Done (POS `9c3332a`), accepted 2026-12-05. One-line fix: `studentKeys.listAll` added to the detail screen's `WalletTopUpModal` `invalidateKeys`, matching the list screen's own call exactly (confirmed by reading both call sites and `studentKeys.listAll`'s value, `["students"]`, matching design's text). Test shares one real `QueryClient` across two separate mounts (list, then detail, then list again), configured with the real `staleTime: 60_000` from `app/providers.tsx` (confirmed) rather than the test-utils default, so it genuinely exercises the staleTime window the bug lives in; asserts the request count, not just the UI. Confirmed red before the fix, green after. Independently verified: suite 1580/1580, `TZ=Asia/Manila RENDER_FIXTURES=compare` clean, type-check/lint 0, format:check clean (3 pre-existing), `test:contract` 0 failing/8 exceptions (unchanged).
    - _Requirements: 14.4_
  - [x] 9.4 FB-04.n: each refresh gap the user approved from Appendix B §B.5, one commit each, same test pattern as 9.3. Nothing to do — checked 2026-12-05: B.5 has only ever had the one row (the detail-page wallet top-up), already approved and shipped as FB-03 (task 9.3). Tasks 6.3/6.4 found no other refresh gaps to add to the register.
    - _Requirements: 14.5_
  - [x] 9.5 F-4+: each frontend/backend mismatch the user approved from Appendix B, one commit each; failing test first with fixture-shaped data. Done 2026-12-10: every approved row (F-10 through F-59, F-9/F-12/F-6/F-7/F-8/F-13 correctly left out per Appendix B.0's "Either"/"Backend" dispositions, F-42 withdrawn) is shipped on both branches — POS HEAD `661879e`, portal HEAD `1b06216` at time of this check. Appendix B's "Shipped in 9.5" annotations on each row already carry the per-item commit SHAs; not duplicated here. F-59 (found by 9.6's own faked-clock sweep) is also shipped, ahead of 9.6 being ticked below.
    - _Requirements: 2.8, 14.7_
  - [ ] 9.6 **Final checkpoint, no commit.** In each repo: the full suite 3 consecutive runs, `TZ=UTC npx jest --ci` and the faked-clock sweep (design §22). Report every commit and every smoke step (design §5.4, §20.1 and tasks 9.1–9.5). The user pushes each branch once and opens one PR per app to `staging`.
    - `TZ=UTC npx jest --ci` passes and the faked-clock sweep adds no failure (design §22).
    - Smoke: FB-02 by throwing in a dev build; FB-03 by a top-up and back navigation within 60 s.

## Standards documents (spec owner, in `~/sunbites-api`; each needs the user's approval of the exact text)

- [ ] 10. Documents match the code (after PR 3 is handed over)
  - [ ] 10.1 `.claude/rules/frontend/frontend-standards.md` per design §14
    - _Requirements: 12.1_
  - [ ] 10.2 `.claude/rules/testing.md` frontend section per design §14
    - _Requirements: 12.2_
  - [ ] 10.3 `.kiro/steering/tech.md` and `structure.md`: the exact before/after in design §14, applied only after approval; the versions once PR 1 is merged, and D1 once FB-01 is merged
    - _Requirements: 12.3, 14.2_

---

## Coverage check

| Requirement | Tasks |
|---|---|
| 1.1–1.5 | 1.1–1.4 |
| 2.1 | 4.3 (and every task's citation rule) |
| 2.2 | 2.3, 4.2, 4.3, 4.4 |
| 2.3 | 2.1, 4.3 |
| 2.4, 2.5 | 4.1, 4.2 |
| 2.6 | 4.3, 6.5, 9.5 |
| 2.7 | 4.3, 4.4 |
| 2.8 | 4.2, 4.3, 4.4, 9.5 |
| 2.9 | ground rules; 2.1, 2.3, 4.x |
| 2.10 | 8.3 |
| 2.11 | 4.3 |
| 2.12–2.15 | ground rules (backend checks, direct calls); task 4.3 (design §4.10) |
| 3.1–3.5 | 2.1–2.3, 2.7 |
| 3.6 | 2.4, 2.5, 2.6 |
| 4.1, 4.2, 4.6 | 5.1–5.9 |
| 4.3 | ground rules; every task in 6–8 |
| 4.4 | 3.3, 5.x, 6.x, 7 |
| 4.5 | 3.3, 8.2 |
| 5.1–5.5 | 6.1 (5.3 also 5.6, 5.7) |
| 6.1–6.4 | 6.2, 8.3 |
| 7.1–7.4 | 6.3 |
| 7.5 | design H16 (no task: nothing is shared) |
| 8.1–8.5 | 6.4 |
| 9.1, 9.2 | 6.6 |
| 9.3 | 6.1, 6.7 |
| 9.4 | 6.8 |
| 10.1–10.4 | 7 |
| 11.1 | 3.2, 6.8 |
| 11.2, 11.3 | 3.2 |
| 11.4 | 3.1 |
| 12.1–12.3 | 10.1–10.3 |
| 12.4 | ground rules (`AGENTS.md` block never edited) |
| 13.1–13.4, 13.6, 13.7 | ground rules; 9.2 (13.4) |
| 13.5 | 8.1 |
| 14.1, 14.2 | 9.1, 10.3 |
| 14.3 | 9.2 |
| 14.4 | 9.3 |
| 14.5 | 6.4 (recording), 9.4 |
| 14.6 | none (FB-05 left out) |
| 14.7 | ground rules ("Found, not fixed"), 9.5 |
