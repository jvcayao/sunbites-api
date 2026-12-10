# Design Document

## Overview

Six requirements, two kinds of change:

- **Doc track** (Requirements 1–5): edit four files in `~/sunbites-api` — `.claude/rules/frontend/frontend-standards.md`, `.claude/rules/testing.md`, `.kiro/steering/tech.md` — to say what spec 17 already shipped. No code, no tests, no gates. Each section below gives the exact current text and the exact proposed replacement, so approval is a yes/no on real wording, not a description of an edit.
- **Code track** (Requirement 6): delete the vestigial `loading.tsx` files and their test blocks in `~/sunbites-pos` and `~/sunbites-portal`. Real code, real gates, one commit per app.

Research performed for this design, and one correction made to an earlier pass of this same design before it was shown to the user:

- Read the four target doc files in full (already in context from this session's earlier work).
- Read the full content of **every one of the 29 `loading.tsx` files** (28 POS, 1 portal) — not a sample. Every one is a plain skeleton built from `animate-pulse` divs or the shadcn `Skeleton` component; none does anything data-dependent or bespoke. None trips Requirement 6's acceptance criterion 4 (the "found non-trivial, leave in place" escape hatch).
- **Corrected an initial, wrong assumption:** a first pass of this design claimed every `loading.tsx` has a matching `describe("loading.tsx")` test block, generalizing from one file. A directory-by-directory recheck (`grep -l 'from "./loading"' <dir>/*.test.tsx` for each of the 28, not a recursive grep that silently pulled in sibling directories' test files) found that's true for only **10 of 28** POS files; the other **18 have no test referencing them at all**, and neither call ever touches a render fixture. The exact per-file list is in Requirement 6 below — a generic "delete the import and the describe block" instruction would have sent an implementer hunting for a block that doesn't exist in 18 of 28 files, and the 10 that do exist don't share one shape (bare `it(...)` in some files, a wrapping `describe(...)` in others, different import alias names, different assertion styles).
- **Found one of the 18 is dead code today, independent of this spec:** `app/(kitchen)/pos/loading.tsx` has no `page.tsx` anywhere in its own directory or any subdirectory (confirmed: the directory contains only this one file) — there is no route here at all, so this file has never been reachable by Next.js. Its last commit is Spec 4 (`c5443da`), unrelated to spec 17. The real `/pos` checkout screen lives at `app/(pos)/pos/page.tsx`, a different route group. A stale comment at `app/(pos)/pos/_components/pos-screen.tsx:17-19` still says "Those tabs already live in (kitchen)/pos/page.tsx" — that file doesn't exist; the comment is wrong today regardless of this spec, and since it's naming the exact dead route this task removes, fixing it is in scope for task 5 rather than a separate "found, not fixed" report.
- Read `jest.config.ts` in both apps and found `testing.md`'s own coverage-threshold example (`80, 80, 80, 80`) is also stale — spec 17 task 8.2 raised the real thresholds to measured values (POS 88.85/83.62/96.51/96.51, portal 93.75/87.65/97.35/97.35) — folded into Requirement 4's fix since it's the same doc, same staleness class, and no separate requirement is worth writing for one example block.

## Architecture

```mermaid
flowchart TD
    subgraph "Doc track — this session, ~/sunbites-api"
        R1[Req 1: Server/Client pattern] --> D1[frontend-standards.md]
        R2[Req 2: Error/Loading states] --> D1
        R3[Req 3: any exception] --> D1
        R4[Req 4: testing gates] --> D2[testing.md]
        R5[Req 5: versions + D1] --> D3[tech.md]
    end
    subgraph "Code track — ~/sunbites-pos, ~/sunbites-portal"
        R6[Req 6: remove loading.tsx] --> C1[POS: 28 files + test blocks]
        R6 --> C2[Portal: 1 file]
    end
    C1 --> R2
    C2 --> R2
    note1[Req 2's final wording depends on\nReq 6 landing first, so the doc\ndescribes the post-removal reality]
```

**Execution model for the code track.** Spec 17's `HANDOFF.md` runs a two-session relay (implementer + spec-owner) because its scope is months of work across ~220 commits and needs that separation for review discipline. Requirement 6 is roughly 29 file deletions plus matching test-block removals, verified by the same gates spec 17 already established (type-check, lint, `jest --ci`, build, `RENDER_FIXTURES=compare`). Proposal: execute it directly in this session — same gates, one commit per app, nothing pushed — rather than standing up a second relay session for a change this size. **Flagging this for approval along with the doc text**, since requirements.md said it would follow the existing relay process; this design proposes a lighter version of that process instead, not a different one (still one commit per app, still full gates, still no push).

## Components and Interfaces

### Requirement 1: `frontend-standards.md` — Server vs Client Components

**Current** (the section verbatim):
```
## Server vs Client Components

Next.js App Router default: **every component is a Server Component** unless marked otherwise.

```
// Server Component (default — no directive needed)
export default async function StudentsPage() {
  const students = await studentApi.list(); // server-side fetch
  return <StudentList students={students} />;
}

// Client Component — only when needed
"use client";

export function SearchInput({ onSearch }: Props) {
  const [query, setQuery] = useState("");
  // ...
}
```

Use `"use client"` **only** when the component needs:
- `useState`, `useReducer`, `useEffect`, or other React hooks
- Browser APIs (`window`, `document`, `localStorage`)
- Event listeners or interactive UI

Push Client Components to leaf nodes. Layouts and page shells stay Server Components.
```

**Proposed replacement:**
```
## Server vs Client Components

Both apps authenticate with a bearer token kept in the browser (`lib/store/auth.ts`,
`sessionStorage`), never on the server, so every `page.tsx` is a thin **server shell** with
no server-side fetch — it renders one Client Component and nothing else:

```
// app/(kitchen)/students/page.tsx — the whole file
import { StudentsScreen } from "./_components/students-screen";

export default function StudentsPage() {
  return <StudentsScreen />;
}

// app/(kitchen)/students/_components/students-screen.tsx
"use client";

export function StudentsScreen() {
  const { data } = useStudents(); // TanStack Query, client-side
  // ...
}
```

`page.tsx` stays a Server Component only because Next requires one at that file; it does no
server work. All real logic — data fetching, state, interaction — lives in the `_components/`
screen Client Component underneath it. This is a deliberate exception to the usual Next.js App
Router default (server-fetch-by-default), not a stylistic choice: don't add `await` or a data
call to a `page.tsx` here, and don't treat this project as a counterexample to the general rule
in a codebase whose auth token lives on the server instead.

Six `page.tsx` across both apps don't follow the shell shape, and don't need to — none is a
counterexample to the token constraint above, they just don't have the problem it solves:
- Three are a plain `redirect()` and nothing else: POS `app/page.tsx` and `app/(pos)/page.tsx`,
  portal `app/page.tsx`.
- Portal's `(public)/pre-register/page.tsx` is public and unauthenticated — no token to avoid —
  so it's a real static Server Component with a `metadata` export.
- Portal's `(auth)/activate/page.tsx` and `(auth)/reset-password/page.tsx` wrap their client form
  in `<Suspense fallback={<Skeleton .../>}>`, needed because the form reads `useSearchParams()`,
  not because of a server fetch.
```

(Verified by reading all six files directly, not inferred from the general rule.)

### Requirement 2: `frontend-standards.md` — Error & Loading States (depends on Requirement 6 landing first)

**Current:**
```
## Error & Loading States

Every component that consumes async data must handle all three states:

```typescript
if (isLoading) return <StudentListSkeleton />;
if (error) return <ErrorMessage message="Failed to load students." />;
if (!students?.length) return <EmptyState message="No students found." />;

return <StudentList students={students} />;
```

- Skeleton components are preferred over spinners for list/table data
- `ErrorMessage` and `EmptyState` are shared components from `components/ui/`
- Never show raw error objects or stack traces to users
```

**Proposed replacement:**
```
## Error & Loading States

Every screen component (the Client Component under `_components/`, not `page.tsx`) handles
loading, error and empty states itself, from TanStack Query's own flags — there is no
`loading.tsx` convention here (see below) and no shared `ErrorMessage`/`EmptyState` component:

```typescript
if (isLoading) return <StudentListSkeleton />;
if (error) return <p className="text-destructive">Failed to load students.</p>;
if (!students?.length) return <p className="text-muted-foreground">No students found.</p>;

return <StudentList students={students} />;
```

- Skeleton components are preferred over spinners for list/table data; build the message
  inline or as a small local component — don't import `ErrorMessage`/`EmptyState` from
  `components/ui/`, which don't exist in either app
- Never show raw error objects or stack traces to users
- `error.tsx` / `global-error.tsx` (one per app) are the route-level crash boundary for an
  unhandled exception, not the pattern above: they receive `{ error, retry }`, show a generic
  "Something went wrong" screen, and `retry` re-renders the segment (Next 16.5's `retry` is the
  primary recovery prop; `reset` still exists but is secondary)
- `loading.tsx` is not used in either app: every `page.tsx` is a synchronous shell with no
  server-side async work to suspend on, so a route-level loading boundary has nothing to catch.
  Each screen's own `isLoading` branch above is what the user actually sees while data loads.
- One unrelated exception exists and is fine: portal's `(auth)/activate/page.tsx` and
  `(auth)/reset-password/page.tsx` wrap their form in `<Suspense fallback={<Skeleton .../>}>`
  directly in `page.tsx`. That's not the `loading.tsx` convention above — it's a Suspense
  boundary needed because the form reads `useSearchParams()`, and it's inline because only
  these two pages need it.
```

### Requirement 3: `frontend-standards.md` — TypeScript Rules, the `any` exception

**Current:**
```
## TypeScript Rules

- **No `any`** — use `unknown` with type narrowing, or define the proper type
```
(other bullets unchanged)

**Proposed replacement (first bullet only):**
```
- **No `any`**, with one narrow exception: a generic setter prop (`set<K extends keyof
  Values>(key: K, value: ...) => void`) whose value type can't be related across two
  independently generic-parameterized callers — `unknown` fails `tsc` here the same way a
  concrete type does, because the real setter's parameter type isn't a supertype of `unknown`
  under contravariant checking. Each of the 5 sites in `components/users/*-section.tsx` carries
  a reasoned `eslint-disable @typescript-eslint/no-explicit-any` comment; don't reach for `any`
  for any other reason, and don't copy the pattern without hitting the same specific
  contravariance problem first.
```

### Requirement 4: `testing.md` — frontend gates and coverage policy

**Current** (relevant excerpt, end of the Frontend section):
```
### Coverage Threshold
Both Next.js apps target **80% coverage** for branches, functions, lines, and statements. Configure in `jest.config.ts`:

```typescript
coverageThreshold: {
  global: {
    branches: 80,
    functions: 80,
    lines: 80,
    statements: 80,
  },
},
```

Run with `npm run test:coverage`.
```

**Proposed replacement**, plus one new subsection inserted immediately before it:
```
### Refactor Gates (mandatory for any change that must not alter behavior)

A Track A–style refactor — moving or splitting code with no visible change — is not done until
all of these pass, in both apps:

- **Characterization tests first.** Before refactoring a screen, its existing (or newly written)
  test file must call `expectRenderFixture` at each settled UI state, with fixtures recorded via
  `TZ=Asia/Manila RENDER_FIXTURES=record`.
- **Render-fixture compare on every refactor commit:**
  `TZ=Asia/Manila RENDER_FIXTURES=compare npx jest`. A digest change means the refactor changed
  real output — fix the code, never re-record the fixture to make it pass.
- **Contract check:** `npm run test:contract` must exit 0. Mock data in `__tests__/mocks/` must
  match the backend's real response shape (type, nullability, enum values) — a passing frontend
  type is not evidence of what the API actually sends; check the backend fixture or code.
- **Coverage never drops.** `npm run test:coverage` must meet each app's threshold in
  `jest.config.ts`. The threshold is set to the measured value and only ever raised, never
  lowered — don't treat a fixed percentage below the configured value as acceptable in either
  app; check `jest.config.ts` for the current number rather than assuming 80%.

These gates exist to catch exactly two regression classes a refactor can introduce invisibly:
a markup change with no failing assertion, and a mock that quietly drifted from what the backend
really returns.

### Coverage Threshold

Configured per app in `jest.config.ts`'s `coverageThreshold.global`, at the measured value for
branches/functions/lines/statements — never a fixed round number, and never lowered once raised.
Run with `npm run test:coverage`.
```

### Requirement 5: `tech.md` — Stack table and D1

**Current (Stack table, the two frontend rows and React):**
```
| POS & admin frontend | Next.js (App Router) | 16.2.6 |
| Parent portal frontend | Next.js (App Router) | 16.2.6 |
| React | React | 19.2 |
```

**Proposed replacement:**
```
| POS & admin frontend | Next.js (App Router) | 16.5.0 |
| Parent portal frontend | Next.js (App Router) | 16.5.0 |
| React | React | 19.3.1 |
```

**Current (D1 row):**
```
| D1 | POS staff token **is persisted** to `sessionStorage`; the code comment says it is kept in-memory only. Portal parent token is also in `sessionStorage` (intended). | `~/sunbites-pos/lib/store/auth.ts` `partialize` includes `token` |
```

**Proposed replacement**, matching D2–D6's existing convention:
```
| D1 | *(Resolved by spec 17 FB-01, POS `0c4c0de`, accepted 2026-12-05.)* POS staff token **is**
persisted to `sessionStorage`, and the docblock in `lib/store/auth.ts` now says so instead of
claiming in-memory-only. Portal parent token is also in `sessionStorage` (intended, unchanged). | `~/sunbites-pos/lib/store/auth.ts` |
```

Also update the "as of 2026-11-07" date in the Stack section's intro line and its commit list to
include the spec 17 upgrade commits, so the provenance note stays accurate — exact wording is
part of the same approval, not a separate requirement.

### Requirement 6: Remove vestigial `loading.tsx` files

**Scope, verified file by file (not sampled) — 28 POS, 1 portal:**

**Group A — 18 POS files with no test referencing them. Delete the file only, nothing else:**
`announcements/loading.tsx`, `dashboard/loading.tsx`, `notifications/loading.tsx`,
`reminders/loading.tsx`, `reminders/[parentId]/loading.tsx`, `announcements/[id]/loading.tsx`,
`(kiosk)/kiosk/loading.tsx`, `reports/{sales,activity,subscription,students,daily-summary,
inventory,wallet,credits,billing,analytics}/loading.tsx` (10 report screens), and
`(kitchen)/pos/loading.tsx` — this last one is the dead-code case above: deleting it removes an
already-unreachable file, and the same commit also fixes the stale comment at
`app/(pos)/pos/_components/pos-screen.tsx:17-19` (drop the two-line comment and the "Inline
re-export... to avoid duplication" framing it supports, since it's describing a route that
doesn't exist; the `import`s of `MenuMgmtTab`/`InventoryTab` right below it are real and stay).

**Group B — 10 POS files with a real test to update in the same commit.** Each test's exact
assertion text and import alias (confirmed by reading every one, not inferred):

| `loading.tsx` | Test file | Import line to delete | Block to delete |
|---|---|---|---|
| `enrollment/loading.tsx` | `enrollment.test.tsx:8` | `import EnrollmentLoading from "./loading";` | `describe("loading.tsx", ...)` wrapping one `it`, near the file's end |
| `students/loading.tsx` | `student-list.test.tsx:18` | `import Loading from "./loading";` | `describe("loading.tsx", ...)` wrapping one `it` |
| `students/[id]/loading.tsx` | `student-detail.test.tsx:16` | `import StudentDetailLoading from "./loading";` | `describe("students/[id]/loading.tsx", ...)` wrapping one `it` |
| `pre-registrations/loading.tsx` | `pre-registration-list.test.tsx:11` | `import PreRegistrationsLoading from "./loading";` | bare `it("renders app/(kitchen)/pre-registrations/loading.tsx without throwing", ...)` |
| `pre-registrations/[id]/loading.tsx` | `pre-registration-detail.test.tsx:11` | `import PreRegistrationDetailLoading from "./loading";` | bare `it("renders app/(kitchen)/pre-registrations/[id]/loading.tsx without throwing", ...)` |
| `references/system-settings/loading.tsx` | `system-settings.test.tsx:11` | `import SystemSettingsLoading from "./loading";` | bare `it("renders the loading.tsx route skeleton without throwing", ...)` |
| `references/inventory/loading.tsx` | `inventory.test.tsx:13` | `import InventoryLoading from "./loading";` | bare `it("renders the loading.tsx skeleton without throwing", ...)` |
| `references/branches/loading.tsx` | `branches.test.tsx:10` | `import BranchesLoading from "./loading";` | bare `it("renders the loading.tsx route skeleton without throwing", ...)` |
| `references/subscription-config/loading.tsx` | `subscription-config.test.tsx:11` | `import SubscriptionConfigLoading from "./loading";` | bare `it("renders the loading.tsx route skeleton without throwing", ...)` |
| `references/meal-planner/loading.tsx` | `meal-planner.test.tsx:11` | `import MealPlannerLoading from "./loading";` | bare `it("renders the loading.tsx route skeleton without throwing", ...)` |

None of these 10 blocks calls `expectRenderFixture` (confirmed by reading each) — no render
fixture is tied to any of the 28 POS files, so Requirement 6's acceptance criterion 2 (dropping
a fixture) does not apply to any of them. Line numbers are the import line only, as of this
design's research; locate each block by the quoted test description, not by a line number that
may have drifted.

**Portal — 1 file, Group A pattern:** delete `app/(portal)/notifications/loading.tsx`. No test
in either `notifications.test.tsx` or anywhere else in the repo references it (confirmed by a
repo-wide grep for `"./loading"` imports, not just the same directory).

**Per-file procedure:**
1. Delete the `loading.tsx` file.
2. Group B files only: delete the exact import line and the exact block named in the table
   above, from the exact test file named. Group A files: no test change.
3. The one exception inside Group A (`(kitchen)/pos/loading.tsx`): also remove the stale
   two-line comment in `pos-screen.tsx` as described above.

**Verification gate**, run once after all deletions in an app, not per file:
- **Formatting first** (spec 17 §22's rule: never reformat a file beyond the fix itself). POS:
  `npx prettier --write` on every file this task edits (the 10 test files and
  `pos-screen.tsx`) — none of them is on spec 17's 10-file POS "stays unformatted" exception
  list (`kiosk.test.tsx`, `notifications/page.tsx`, `pre-registrations/page.tsx`,
  `reports/sales/page.tsx`, `void-topup-dialog.tsx`/`.test.tsx`, `wallet-tab.test.tsx`,
  `notification-bell.tsx`, `types/feedback.ts`, `types/meal-planner.ts` — cross-checked by name,
  none overlap), so no hand-formatting is needed. Portal: run `npm run format:check` as a gate
  (nothing to format since task 6 only deletes a file, but spec 17's convention runs it on every
  portal commit regardless).
- `npm run type-check`, `npm run lint`, `npx jest --ci`, `npm run build` — all pass
- `TZ=Asia/Manila RENDER_FIXTURES=compare npx jest` — unchanged for every remaining fixture
- `next build`'s `Route (app)` table — same routes minus the removed loading boundaries, no new
  error type
- `npm run test:contract` — unchanged exit code and exception count

**Cross-check on the file inventory itself:** spec 17's own design.md Appendix A (dated
2026-10-31, before any spec 17 test was written) independently lists all 28 POS files and the 1
portal file by the same paths and the same line counts found above — strong corroboration that
this design's `find`-based inventory is complete, not missing or inventing a file. Appendix A
predates task 5's characterization tests, so it shows all 28+1 as "no test loads this file,"
which is not a contradiction: it's the baseline before the 10 POS test files above existed.

**Commit, one per app:** `chore(app): remove vestigial loading.tsx files` (or `refactor(app): ...`
if the project's convention treats this as a refactor rather than a chore — follow whichever
matches the most recent similar commit in each repo's `git log`).

**Ordering:** Requirement 6 lands in both apps before Requirement 2's doc text is finalized in
`~/sunbites-api`, so the doc states a completed fact ("`loading.tsx` is not used in either app")
rather than a forward-looking plan.

## Integration Points

- No API contract, database, or shared-type change. Nothing here touches `~/sunbites-api`'s
  `app/`, `routes/`, or any backend contract.
- Depends on spec 17 being in the state this design found it in (task 9.5 shipped, 9.6 pending,
  branches `bump-latest-upgrade-pos`/`-portal` not yet pushed). If spec 17's final checkpoint
  (task 9.6) pushes and opens a PR before this spec's Requirement 6 commits land, those two
  commits ride along in the same PR instead of a separate one — not a blocker either way, just
  worth naming so the two efforts don't collide on the same branches without each session knowing
  about the other's commits.

## Data Models

N/A — no schema, no type contract change.

## Security Considerations

N/A — no auth, authorization, or data-exposure change. Confirmed: Requirement 6 touches only
presentation-layer fallback components with no data access of their own.

## Migration & Rollout

No schema or shared-infrastructure change. Rollout is: commit the doc changes directly (no
build/deploy step — they're read as text, not executed); commit the two frontend-repo changes
on their existing upgrade branches, same as every other spec 17 commit, not pushed until the
branch owner pushes per spec 17's own rule (HANDOFF.md §6.1: "the user pushes each branch once").
No rollback mechanism needed beyond `git revert`, since nothing here is destructive to data.

## Error Handling

N/A for the doc track. For Requirement 6: if deleting a `loading.tsx` surfaces a test failure
that isn't the expected "no such file" compile error from an un-updated test import (i.e.
something the task didn't anticipate), stop and report rather than editing the surprising test
to make it pass, consistent with spec 17's own "a test you didn't write fails after your change →
find what you broke" rule.

## Testing Strategy

- **Doc track:** no tests — these are prose files. Verification is the user's explicit approval
  of each exact text block above, not an automated check.
- **Code track:** covered under Requirement 6's verification gate — full existing suite, render
  fixtures, contract check, lint, type-check, build, in both apps. No new tests are written
  (removing dead code has nothing new to cover); the existing area test file's own remaining
  tests continue to prove the screen's real loading behavior (the `isLoading` branch), which was
  never dependent on the file being deleted.
