# Requirements Document

## Introduction

`/code-review xhigh` compared `.kiro/specs/17-frontend-code-quality` against the code actually
shipped in `~/sunbites-pos` and `~/sunbites-portal` (both on their `bump-latest-upgrade-*`
branches) and against `.claude/rules/frontend/frontend-standards.md` and
`.claude/rules/testing.md`. It found no application bugs in the shipped diff. It found that the
project's own rule and steering documents — the ones a developer or an agent is told to follow —
describe an architecture spec 17 already replaced, list versions spec 17 already upgraded past,
and are silent on gates spec 17 made mandatory. One of its findings (vestigial `loading.tsx`
files) is a small, real code change once the docs catch up to why it's now dead weight.

This spec closes out spec 17's own task 10 (`.claude/rules/frontend/frontend-standards.md`,
`.claude/rules/testing.md`, `.kiro/steering/tech.md`) and extends it with the two gaps that
10.1–10.3 don't name: the undocumented `any` exception class, and the vestigial loading
skeletons. Nothing here is a design decision up for debate — it is writing down what is already
true of code the spec 17 relay already reviewed and accepted. Task 10's own convention carries
over: every changed section's exact replacement text needs the user's explicit approval before
it's written, file by file. Each requirement below ends with a **Doc note**, if it has no
code to write, or **Needs user approval**, if it does.

Two different repos, two different change processes:

- `.kiro/steering/` and `.claude/rules/` live in `~/sunbites-api`, edited directly by whoever
  implements this spec, each changed section's text approved by the user before it's written.
- `~/sunbites-pos` and `~/sunbites-portal` are the frontend repos spec 17's implementer/spec-owner
  relay already set up (`HANDOFF.md`). The `loading.tsx` removal (Requirement 6) is a real code
  change there and follows that relay's existing discipline: one commit per app, gates, and a
  report — not a direct edit from this session.

## Requirements

### Requirement 1: Frontend standards doc matches the shipped Server/Client architecture

**User Story:** As a developer (or agent) building a new page in either Next.js app, I want
`frontend-standards.md` to show the pattern every real page actually uses, so that I don't build
a server-fetching page that can't reach the API (the auth token lives in the browser) or diverges
from every other screen in the codebase.

#### Acceptance Criteria

1. WHEN `frontend-standards.md`'s "Server vs Client Components" section is read THEN it SHALL
   show `page.tsx` as a thin shell (`return <XScreen />`) with no server-side data fetch, matching
   the real `app/(kitchen)/students/page.tsx` pattern spec 17 task 6.1 shipped in both apps
   (accepted 2026-11-30).
2. WHEN the section explains why data fetching stays client-side THEN it SHALL state the reason
   (the auth token lives in the browser, not on the server) rather than presenting the change as
   stylistic.
3. IF a future page genuinely needs server-side fetching (a public, unauthenticated route) THEN
   the doc SHALL say so is still possible, so the thin-shell pattern doesn't read as an absolute
   rule where none is intended.

Needs user approval: the exact replacement text for this section.

### Requirement 2: Frontend standards doc matches the shipped error/loading architecture

**User Story:** As a developer building a new screen, I want the Error & Loading States section
to name components and mechanisms that actually exist, so that I don't import a module that
isn't there or build a duplicate of something the codebase already consolidated.

#### Acceptance Criteria

1. WHEN the Error & Loading States section is read THEN it SHALL NOT reference `ErrorMessage` or
   `EmptyState` from `components/ui/`, which do not exist in either app.
2. WHEN the section describes `loading.tsx` THEN it SHALL state its real current scope: a
   first-load, code-split-chunk fallback only, never a data-loading fallback, since every
   `page.tsx` is a synchronous client shell with no server-side async work to suspend on.
3. WHEN the section describes how a screen shows a loading state while fetching data THEN it
   SHALL point to the pattern every screen now uses: the screen component's own branch on
   TanStack Query's `isLoading` (or equivalent).
4. WHEN the section describes error UI THEN it SHALL describe whatever pattern spec 17's FB-02
   actually shipped (per-app `error.tsx`/`global-error.tsx`, `{ error, retry }`) instead of the
   pre-FB-02 text.

Needs user approval: the exact replacement text for this section.

### Requirement 3: Frontend standards doc's "No any" rule documents its one reviewed exception class

**User Story:** As a developer who runs into the same generic-setter problem the 5
`components/users/*-section.tsx` files already solved, I want the standards doc to say this
exception exists and why, so I don't waste time hunting for a type-safe alternative that doesn't
exist (confirmed: replacing `any` with `unknown` here breaks `tsc` under contravariant generic
parameter checking) or conclude the shipped code violates a rule with no stated exception.

#### Acceptance Criteria

1. WHEN the "No `any`" rule is read THEN it SHALL name the one exception class it already allows
   in practice: a generic setter prop whose value type can't be related across two independently
   generic-parameterized callers, lint-suppressed with a reasoned
   `eslint-disable @typescript-eslint/no-explicit-any` comment citing the specific site.
2. IF a developer reaches for `any` for any other reason THEN the doc SHALL remain clear that the
   rule still applies without exception.

Doc note: this is a two-sentence addition to the existing rule, not a new section.

### Requirement 4: Testing standards doc lists spec 17's mandatory frontend gates

**User Story:** As a developer about to refactor a frontend screen, I want `testing.md`'s frontend
section to tell me about the gates spec 17 made mandatory for exactly that kind of change, so
that I don't ship a refactor that silently changes markup or drifts from the backend contract —
the two regression classes those gates exist to catch.

#### Acceptance Criteria

1. WHEN the frontend testing section is read THEN it SHALL mention characterization tests and
   render-fixture compare (`RENDER_FIXTURES=compare`) as the required before/after proof for any
   refactor that must not change behavior.
2. WHEN the section is read THEN it SHALL mention `npm run test:contract` and that MSW fixtures
   must be shaped like the backend's real fixtures, not just the frontend's own types.
3. WHEN the section is read THEN it SHALL mention the `collectCoverageFrom`-based coverage
   thresholds (measured, never lowered) as the standing bar for both apps.
4. WHERE these gates don't apply (a change with no behavior-preservation requirement) THEN the
   doc SHALL make clear they're for refactors specifically, not every change.

Needs user approval: the exact replacement text for this section.

### Requirement 5: Tech steering doc matches the shipped frontend versions and resolved discrepancy

**User Story:** As anyone reading `tech.md` to decide what's deployed or what's still broken
(a security review, a dependency audit, a new session planning work), I want the stack table and
Known Discrepancies table to say what's actually true today, so I don't report a shipped fix as
still open or assume an older, different Next/React version than what's installed.

#### Acceptance Criteria

1. WHEN the Stack table's frontend rows are read THEN they SHALL show Next.js 16.5.0 and React
   19.3.1 (the versions actually installed in both apps as of this spec), not 16.2.6 / 19.2.
2. WHEN Known Discrepancy D1 is read THEN it SHALL state that it is resolved: FB-01 (POS commit
   `0c4c0de`, accepted 2026-12-05) corrected the docblock in `lib/store/auth.ts` to say the token
   **is** persisted to `sessionStorage`, matching the code; it SHALL follow D2–D6's existing
   "Resolved" convention (strikethrough or an explicit "Resolved" note with the evidence).
3. WHEN the "Frontend (both Next.js apps)" library table and the Libraries/Tools section are
   checked against each app's installed `package.json` THEN any other version number stated SHALL
   match what's installed, or the table SHALL use the existing "x.x" convention where the
   codebase doesn't pin an exact patch version project-wide.

Needs user approval: the exact replacement text for the Stack table row and the D1 entry.

### Requirement 6: Remove the vestigial route-level loading.tsx files

**User Story:** As a developer adding a new slow data fetch to an existing screen, I want there
to be no `loading.tsx` file implying Next.js already shows a skeleton for it, so that I don't
ship a slow screen believing an existing fallback covers the wait when in fact the user sees
nothing (or whatever the screen itself renders) during the fetch.

#### Acceptance Criteria

1. WHEN a route's `page.tsx` is a synchronous client shell with no server-side async work (spec
   17 task 6.1's shape, true for every route-level `loading.tsx` site found in the review) THEN
   that route's `loading.tsx` SHALL be removed, in both `~/sunbites-pos` and `~/sunbites-portal`.
2. WHEN a `loading.tsx` is removed THEN its own characterization test (if task 5 wrote one) SHALL
   be removed with it, and any render fixture it owns SHALL be dropped from `.render-fixtures/`.
3. WHEN all target `loading.tsx` files are removed THEN each app's render-fixture compare, the
   full test suite, type-check, lint and build SHALL still pass, and the `Route (app)` table from
   `next build` SHALL show the same routes (minus the removed loading boundaries) with no new
   error.
4. IF a `loading.tsx` is found to render something non-trivial beyond a generic skeleton (e.g. a
   bespoke layout a plain Suspense fallback wouldn't reproduce) THEN it SHALL be flagged and left
   in place rather than removed, and reported rather than guessed at.
5. WHEN the removal is complete THEN `frontend-standards.md` (Requirement 2) SHALL no longer
   describe `loading.tsx` as a recommended pattern for a page that has no server-side async work.

Doc note: this requirement's code change happens in the frontend repos via the existing spec 17
relay process (`HANDOFF.md`), not as a direct edit from the `~/sunbites-api` session. It is listed
here because its outcome is what Requirement 2's doc text must describe.

## Cross-Cutting Requirements

- **Security / authorization**: N/A. No auth, permission, or route-exposure change anywhere in
  this spec.
- **Data isolation**: N/A. No data model or query change.
- **Performance**: Requirement 6 is expected to be perf-neutral — removing an unused `loading.tsx`
  does not change Next's own code-splitting, only removes a fallback component that no longer has
  anything to catch. Confirm this holds (no bundle or route-table regression) as part of its own
  acceptance criteria above.
- **Error handling**: N/A beyond Requirement 2's description of the already-shipped FB-02 error
  screens.
- **Observability**: N/A.

## Out of Scope

- Re-litigating any spec 17 decision, F-item disposition, or hazard. This spec only documents
  what spec 17 already shipped and decided.
- `structure.md`'s Feature Registry table, which stops at spec 16 and doesn't list specs 17 or 18
  — noticed while reading steering for this spec, but not one of the review's 7 findings. Flagged
  here as a separate, pre-existing staleness item for the user to decide whether to fold into this
  spec or raise on its own.
- Any dependency bump (`zustand` 5.0.16 → 5.1.0, `@tanstack/react-query` 5.105.0 → 5.108.7, `next`
  16.5.0 → 16.5.1). The review's finding 7 confirmed this is deliberate scope control under spec
  17's own non-negotiable rule ("never bump a dependency outside `undici`/`babel-plugin-react-compiler`
  for this spec"), not an oversight. A dependency-refresh pass is a separate spec if the user wants
  one.
- Spec 17 task 9.6 (final checkpoint) and the push/PR it ends with. This spec does not block or
  substitute for it.
