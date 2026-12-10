# Implementation Plan

Ground rules for this spec:

- **One task at a time.** Each task below is one file edit or one commit; stop after each and
  wait for review, same as every other spec in this repo.
- **Doc tasks (1–4, 7) need the user's explicit approval of the exact text before it's written** —
  design.md's "Proposed replacement" blocks are the draft; the user may edit them before
  approval. No test suite applies; the approval itself is the verification gate.
- **Code tasks (5–6) run real gates** — type-check, lint, `jest --ci`, build, `RENDER_FIXTURES=compare`,
  `test:contract` — in the repo the task names. Executed directly in this session per design.md's
  "Execution model" note (not spec 17's two-session relay), one commit per app, nothing pushed.
- Task 7 depends on tasks 5 and 6 being committed first, so its text describes a completed fact.

- [ ] 1. `frontend-standards.md`: replace the Server vs Client Components section (Requirement 1)
  - Get the user's approval of design.md's proposed replacement text (or their edited version)
    before writing it.
  - Replace the section in `.claude/rules/frontend/frontend-standards.md` with the approved text.
  - Verification: re-read the written section against the approved text; no other part of the
    file changes.
  - Commit `docs(frontend-standards): show the real server-shell pattern (spec 19)`.
  - _Requirements: 1.1, 1.2, 1.3_

- [ ] 2. `frontend-standards.md`: add the `any` exception to the TypeScript Rules section (Requirement 3)
  - Get the user's approval of the proposed replacement bullet.
  - Replace the "No `any`" bullet in the TypeScript Rules section with the approved text; leave
    the other four bullets in that section untouched.
  - Verification: the other bullets are byte-identical before and after; `git diff` shows only
    the one bullet changed.
  - Commit `docs(frontend-standards): document the generic-setter any exception (spec 19)`.
  - _Requirements: 3.1, 3.2_

- [ ] 3. `testing.md`: add the Refactor Gates subsection and fix the Coverage Threshold example (Requirement 4)
  - Get the user's approval of the proposed new subsection and the replacement Coverage
    Threshold text.
  - Insert the new "Refactor Gates" subsection immediately before "Coverage Threshold" in
    `.claude/rules/testing.md`'s Frontend section, and replace "Coverage Threshold" with the
    approved text (drops the hardcoded `80, 80, 80, 80` example in favor of "measured, never
    lowered," matching the real `jest.config.ts` in both apps, which the design's research
    confirmed as 88.85/83.62/96.51/96.51 (POS) and 93.75/87.65/97.35/97.35 (portal)).
  - Verification: re-read against the approved text; the rest of the Frontend section (Stack,
    File Organisation, Custom Render, Querying, MSW, Component Test Structure, What to
    Test/Not Test) is untouched.
  - Commit `docs(testing): add spec 17's mandatory frontend refactor gates (spec 19)`.
  - _Requirements: 4.1, 4.2, 4.3, 4.4_

- [ ] 4. `tech.md`: fix the Stack table's frontend versions and resolve D1 (Requirement 5)
  - Get the user's approval of the proposed Stack table rows, the D1 replacement row, and the
    updated provenance line (the "as of 2026-11-07" sentence and its commit list).
  - Apply the three approved edits to `.kiro/steering/tech.md`. **This is a steering file: the
    kiro workflow's own rule applies — no edit without this explicit approval, no exceptions,**
    even though the content is a straightforward version-number correction.
  - Verification: re-read the three changed spots against the approved text; everything else in
    `tech.md` (Libraries and Tools, Architecture Patterns, Standards, Constraints, Integration
    Points, D2–D8) is untouched.
  - Commit `docs(steering): update frontend versions, resolve D1 (spec 19)`.
  - _Requirements: 5.1, 5.2, 5.3_

- [x] 5. POS: remove the 28 vestigial `loading.tsx` files
  - **Group A (18 files, delete the file only — no test references any of these, confirmed by
    design.md's file-by-file research, not a sample):** `announcements/loading.tsx`,
    `dashboard/loading.tsx`, `notifications/loading.tsx`, `reminders/loading.tsx`,
    `reminders/[parentId]/loading.tsx`, `announcements/[id]/loading.tsx`,
    `(kiosk)/kiosk/loading.tsx`, and `reports/{sales,activity,subscription,students,
    daily-summary,inventory,wallet,credits,billing,analytics}/loading.tsx`.
  - **`(kitchen)/pos/loading.tsx` (part of Group A, one extra step):** delete the file — it has
    no `page.tsx` anywhere in its own tree, so it's already unreachable (dead since the Spec 4
    commit `c5443da`, unrelated to spec 17 or 19). In the same commit, also remove the 2-line
    stale comment at `app/(pos)/pos/_components/pos-screen.tsx:17-18` ("Inline re-export of the
    kitchen POS menu/inventory content..." / "Those tabs already live in
    (kitchen)/pos/page.tsx...") — that file doesn't exist, so the comment is already wrong,
    independent of this deletion. Leave the `MenuMgmtTab`/`InventoryTab` imports on the lines
    right after it untouched; only the comment above them goes.
  - **Group B (10 files, delete the file AND a matching test block — exact import line and exact
    block to remove, from design.md's verified table):**
    - `enrollment/loading.tsx` — in `enrollment.test.tsx`: delete
      `import EnrollmentLoading from "./loading";` and the `describe("loading.tsx", ...)` block.
    - `students/loading.tsx` — in `student-list.test.tsx`: delete `import Loading from
      "./loading";` and the `describe("loading.tsx", ...)` block.
    - `students/[id]/loading.tsx` — in `student-detail.test.tsx`: delete
      `import StudentDetailLoading from "./loading";` and the
      `describe("students/[id]/loading.tsx", ...)` block.
    - `pre-registrations/loading.tsx` — in `pre-registration-list.test.tsx`: delete
      `import PreRegistrationsLoading from "./loading";` and the bare `it("renders
      app/(kitchen)/pre-registrations/loading.tsx without throwing", ...)` test.
    - `pre-registrations/[id]/loading.tsx` — in `pre-registration-detail.test.tsx`: delete
      `import PreRegistrationDetailLoading from "./loading";` and the bare `it("renders
      app/(kitchen)/pre-registrations/[id]/loading.tsx without throwing", ...)` test.
    - `references/system-settings/loading.tsx` — in `system-settings.test.tsx`: delete
      `import SystemSettingsLoading from "./loading";` and the bare `it("renders the
      loading.tsx route skeleton without throwing", ...)` test.
    - `references/inventory/loading.tsx` — in `inventory.test.tsx`: delete
      `import InventoryLoading from "./loading";` and the bare `it("renders the loading.tsx
      skeleton without throwing", ...)` test.
    - `references/branches/loading.tsx` — in `branches.test.tsx`: delete
      `import BranchesLoading from "./loading";` and the bare `it("renders the loading.tsx
      route skeleton without throwing", ...)` test.
    - `references/subscription-config/loading.tsx` — in `subscription-config.test.tsx`: delete
      `import SubscriptionConfigLoading from "./loading";` and the bare `it("renders the
      loading.tsx route skeleton without throwing", ...)` test.
    - `references/meal-planner/loading.tsx` — in `meal-planner.test.tsx`: delete
      `import MealPlannerLoading from "./loading";` and the bare `it("renders the loading.tsx
      route skeleton without throwing", ...)` test.
  - None of the 10 Group B blocks calls `expectRenderFixture` (confirmed by reading each), so no
    `.render-fixtures/` file needs dropping for any of the 28.
  - IF any file is found, during this task, to render something beyond a generic skeleton that
    this design's research missed THEN leave that one file and its test in place, and note it in
    the commit body as an exception with a one-line reason — but note design.md already read the
    full content of all 28, not a sample, so this should not trigger.
  - Test: run the full existing suite after all deletions — no new tests are written, since
    removing dead code has nothing new to cover; the area screens' own `isLoading` branches
    (already tested, separately from the removed files) are what actually prove the loading UI
    today.
  - Verification gate (run once for the whole file set, in `~/sunbites-pos`): first,
    `npx prettier --write` on every file this task edited (the 10 test files plus
    `pos-screen.tsx`) — confirm none of them is on spec 17 design.md §22's 10-file POS
    "stays unformatted" exception list before assuming this step is safe, then run
    `npm run type-check`, `npm run lint`, `npx jest --ci`, `npm run build`,
    `TZ=Asia/Manila RENDER_FIXTURES=compare npx jest`, `npm run test:contract`. All must pass
    unchanged (contract exceptions count unchanged; render fixture digest unchanged, since none
    of these 28 owned a fixture).
  - Commit `chore(app): remove vestigial loading.tsx files` on `bump-latest-upgrade-pos`, body
    listing all 28 removed files (Group A / Group B split), the `pos-screen.tsx` comment fix, and
    any exception kept.
  - _Requirements: 6.1, 6.2, 6.3, 6.4_

- [x] 6. Portal: remove the 1 vestigial `loading.tsx` file
  - Delete `app/(portal)/notifications/loading.tsx`. No test references it (confirmed in
    design.md's research), so no test file changes.
  - IF that turns out wrong on a fresh check (a test added since this design was written)
    THEN follow task 5's per-file procedure for it instead of assuming no test exists.
  - Test: run the full existing suite — no new tests, same reasoning as task 5.
  - Verification gate, in `~/sunbites-portal`: `npm run type-check`, `npm run lint`,
    `npx jest --ci`, `npm run build`, `TZ=Asia/Manila RENDER_FIXTURES=compare npx jest`,
    `npm run test:contract`, and `npm run format:check` (spec 17's convention runs this on every
    portal commit; nothing to reformat here since the only change is a file deletion). All must
    pass unchanged.
  - Commit `chore(app): remove vestigial loading.tsx file` on `bump-latest-upgrade-portal`.
  - _Requirements: 6.1, 6.2, 6.3, 6.4_

- [ ] 7. `frontend-standards.md`: replace the Error & Loading States section, and the `loading.tsx` line in Page & Route Structure (Requirement 2)
  - Depends on tasks 5 and 6 being committed. Confirm both apps' `loading.tsx` files are gone
    (not just that this plan says so) before writing text that asserts it.
  - Get the user's approval of the proposed replacement text for Error & Loading States, and a
    matching one-line fix to the Page & Route Structure section's `loading.tsx ← skeleton UI
    while data loads` line (drop it from the example tree, or mark it not used — exact wording
    part of the same approval).
  - Replace both spots in `.claude/rules/frontend/frontend-standards.md` with the approved text.
  - Verification: re-read against the approved text; confirm the doc no longer tells a reader to
    import `ErrorMessage`/`EmptyState` or to rely on `loading.tsx` for data-loading UI anywhere
    in the file (grep the whole file for both strings — zero matches).
  - Commit `docs(frontend-standards): match error/loading states to what's shipped (spec 19)`.
  - _Requirements: 2.1, 2.2, 2.3, 2.4_

## Coverage check

| Requirement | Tasks |
|---|---|
| 1.1–1.3 | 1 |
| 2.1–2.4 | 7 |
| 3.1–3.2 | 2 |
| 4.1–4.4 | 3 |
| 5.1–5.3 | 4 |
| 6.1–6.4 | 5, 6 |
