# Requirements Document

## Introduction

Spec 16 (T-24, `.kiro/specs/16-backend-code-quality/design.md` §18) deliberately switched CI to a
MySQL-8.4-only test job, but kept a **second, local-only SQLite test gate** on purpose: running the
same suite on both drivers, locally, was how several real bugs were caught during that refactor
(row locking, integer division, JSON quoting). `.kiro/steering/tech.md` records this as **Known
Discrepancy D5**: *"Still SQLite only: local `vendor/bin/sail artisan test` (Collision loads the
gitignored `.env.testing`)"* — flagged to "resolve or accept, then remove."

A trace of the current codebase (2026-12-10) confirmed SQLite is still live in local testing:
- A developer's gitignored `.env.testing` sets `DB_CONNECTION=sqlite`, so `vendor/bin/sail artisan
  test` silently runs on SQLite today, while CI runs the same suite on MySQL 8.4. The two never
  test the same database engine locally unless a developer remembers the separate MySQL gate
  command.
- Two controllers carry a driver-conditional branch (`AnalyticsController::isSqlite()`,
  `SpendingSummaryController`'s `monthExpr`) that exists only to produce correct SQL on SQLite.
- The contract-test harness (`tests/Support/Contract/AssertsApiContract.php`) supports a
  `.sqlite.json` fixture override for routes whose JSON shape differs on SQLite, plus two unit
  tests proving that mechanism.
- Two feature tests (`CheckoutActionTest`, `InventoryStockServiceTest`) assert different SQL
  (`for update` vs. nothing) depending on which driver the suite happens to be running on.

This spec removes SQLite from local testing entirely, so a developer's local run always exercises
the same engine production and CI use (MySQL), and deletes the code and tests that exist solely to
keep the suite green on SQLite. It resolves Known Discrepancy D5.

**Depends on:** Spec 16 (all 53 steps merged; this spec continues the alignment T-24 started).
**Verification basis:** every surface named above was confirmed by reading the current file and,
for the test-driver precedence claim, by the fact that `phpunit.xml`'s `<env name="DB_DATABASE"
value="testing"/>` already overrides whatever a local `.env`/`.env.testing` sets for that same key
(proven by the project's existing "Sail's shared `testing` schema" behavior).

### Steering alignment

No steering amendment is required to start this spec: `tech.md` already names D5 as an accepted,
trackable discrepancy. This spec's only steering impact is **closing** D5 and updating the testing
section once the work lands — both proposed to the human at that point, not edited silently.

### Cross-spec dependency — found during this spec, then corrected by user decision (2026-12-10)

**Spec 17 (`.kiro/specs/17-frontend-code-quality`), currently active, used to depend on SQLite
being runnable on demand.** Its design §4.10.2 ran the contract suite with
`docker compose exec -T -u sail -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: laravel.test php
vendor/bin/phpunit tests/Feature/Contract --no-progress`, specifically **because** SQLite-in-memory
cannot disturb the shared MySQL `testing` schema, so it was safe to run while another session runs
the MySQL gate concurrently. An earlier draft of this spec (Requirement 1.4, since superseded)
preserved SQLite as an explicitly-selectable option purely to keep that command working.

**This was superseded.** The user decided SQLite must be removed from local testing and CI
entirely — no exceptions, including this escape hatch — and that Spec 17's design was the thing
to correct, not this spec's scope. Spec 17's design §4.10.2 and its `HANDOFF.md` (§11, §12) were
updated (2026-12-10) to run the contract suite against the same shared MySQL `testing` schema as
the full suite, under the same existing "never run two MySQL test runs at once" constraint that
already applied to the full suite. SQLite is no longer selectable as a supported option anywhere
in this repo's testing (see Requirement 1, corrected below). `AnalyticsController` and
`SpendingSummaryController` no longer carry a SQLite branch (Requirement 2, corrected below) —
removing it is now safe because nothing exercises these routes on SQLite any more.

---

## Requirements

### Requirement 1: Local test runs always use MySQL, with no silent fallback

**User Story:** As a backend developer, I want every local test run to use the same database
engine as CI and production, so that a green local run is actually evidence the code works where
it matters, and I never debug a failure that only exists on a driver nobody deploys.

#### Acceptance Criteria

1. WHEN a developer runs `vendor/bin/sail artisan test` (with no extra flags) THEN the suite SHALL
   connect to MySQL, using Sail's `testing` schema — the same database the explicit MySQL gate
   command already uses.
2. The system SHALL NOT depend on a developer's local, gitignored `.env.testing` file to choose
   the test database driver. A machine with no `.env.testing`, or one that still sets
   `DB_CONNECTION=sqlite` from before this spec, SHALL still run on MySQL.
3. WHEN the full suite is run locally by any of the project's documented commands
   (`vendor/bin/sail artisan test`, `vendor/bin/sail artisan test --compact`,
   `vendor/bin/sail bin phpunit`) THEN all SHALL target MySQL identically. No separate "MySQL
   gate" invocation with extra `-e DB_CONNECTION=mysql ...` flags SHALL be necessary.
4. ~~IF a developer or another spec's documented command explicitly passes
   `-e DB_CONNECTION=sqlite -e DB_DATABASE=:memory:` (or equivalent) to `docker compose exec`
   THEN it SHALL still run against SQLite exactly as before~~ — **superseded 2026-12-10 (user
   decision):** SQLite SHALL NOT be used anywhere in local or CI testing, including this escape
   hatch. No documented command in this repo or in any other spec SHALL select SQLite for tests.
   Spec 17's design §4.10.2, which used to rely on this, was corrected instead (see "Cross-spec
   dependency" above) to run on the same shared MySQL schema as every other local test run.

### Requirement 2: Remove driver-conditional production code that exists only for SQLite

**History (kept for the record):** this requirement was implemented, then reverted during final
QA (2026-12-10, commit `2c75039`) when Spec 17's SQLite escape hatch broke — at that time Spec 17
still depended on SQLite being runnable (old Requirement 1.4), so removing these branches was
premature. The user then decided (2026-12-10) to remove SQLite entirely, including that escape
hatch, and corrected Spec 17's design instead of preserving SQLite here. With that correction in
place, nothing in the repo runs these two controllers against SQLite any more, so this
requirement's original premise now holds and it was **re-implemented** (not reverted a second
time): `AnalyticsController` no longer has `isSqliteDriver`/`isSqlite()`, and
`SpendingSummaryController` no longer has a conditional `$monthExpr`. Both verified passing on
MySQL: `AnalyticsContractTest`, `SpendingSummaryContractTest`,
`SpendingSummaryControllerTest` — 22/22 tests, 67 assertions.

**User Story:** As a backend developer, I want controllers to contain one SQL path instead of two,
so that the code that actually runs in production is the only code anyone has to read or test.

#### Acceptance Criteria

1. WHEN `AnalyticsController` builds its date/JSON SQL fragments THEN it SHALL use the MySQL-only
   expression unconditionally; `isSqlite()` and the SQLite branches of the two methods that call it
   SHALL be removed.
2. WHEN `SpendingSummaryController` builds its month-grouping SQL expression THEN it SHALL use the
   MySQL-only expression unconditionally; the SQLite branch SHALL be removed.
3. WHEN either controller's queries run against the Sail `testing` MySQL schema THEN their existing
   feature tests SHALL still pass unchanged (removing a dead branch must not change the response
   for the one driver that remains).
4. The system SHALL NOT change the response shape, values, or status code of any route these
   controllers serve. This is a Track-A-style refactor: behaviour-neutral, driver-support-reducing.

### Requirement 3: Remove the SQLite contract-fixture override mechanism

**User Story:** As a backend developer maintaining the API contract tests, I want one fixture per
route instead of an optional per-driver variant, so that the contract-test harness has one fewer
thing to understand and nobody writes a new `.sqlite.json` override that will never be read again.

#### Acceptance Criteria

1. WHEN a contract test records or asserts a fixture THEN `AssertsApiContract.php` SHALL always
   use the single primary fixture file; the `.sqlite.json` override path, `contractDatabaseDriver()`,
   `isRecordingDriverOverrides()`, and the `CONTRACT_DRIVER_OVERRIDE` env flag SHALL be removed.
2. The two unit tests in `AssertsApiContractTest.php` that prove the SQLite-override behavior
   (`test_sqlite_override_is_written_only_when_the_shape_differs`,
   `test_sqlite_run_prefers_the_override_fixture`) SHALL be removed along with the behavior they
   test.
3. The system SHALL NOT remove or alter `CONTRACT_RECORD` or any other part of the record-mode
   mechanism that is unrelated to the SQLite override.

### Requirement 4: Simplify tests that branch on the database driver

**User Story:** As a backend developer, I want a test to assert the one real behaviour that runs
in production, so that a reader never has to ask "which branch of this assertion actually matters?"

#### Acceptance Criteria

1. WHEN `CheckoutActionTest` asserts that stock rows are locked, THEN it SHALL assert the MySQL
   `for update` SQL fragment unconditionally; the `DB::getDriverName() !== 'sqlite'` conditional
   SHALL be removed.
2. WHEN `InventoryStockServiceTest` asserts the same locking behaviour THEN it SHALL do the same at
   **both** of its call sites — `test_restock_for_void_locks_its_items_in_one_ordered_query` (which
   also has its own regex with a second, separate SQLite-driven optional group that must be
   tightened the same way) and `test_adjust_rereads_the_item_under_a_lock_inside_a_transaction` —
   assert `for update` unconditionally, with the driver-conditional helper (`expectsLockClause()`)
   removed.
3. The system SHALL NOT weaken any of these assertions (e.g. by asserting the SQL always contains
   `lockForUpdate` syntax without checking the compiled `for update` fragment, or by leaving a
   regex's `for update` group optional when the preceding bullet requires it) — every one of these
   tests must still fail if the row lock silently stopped compiling to SQL on MySQL.
4. WHEN `StudentLedgerQuery::walletLeg()`'s docblock, or `StudentLedgerTest`'s
   `test_wallet_amounts_convert_from_minor_units_without_losing_centavos()`'s assertion failure
   message, explains the `/100.0` divisor, THEN each SHALL no longer cite SQLite as the reason
   (that driver no longer runs by default), while the code and the asserted value (`25.5`) are
   unchanged — this is a wording-only correction.
5. WHEN `AnnouncementReadCountTest`'s class docblock explains why its read-count values are pinned
   exactly, THEN it SHALL no longer cite "MySQL and SQLite extract differently" as the reason,
   while the pinned values and the test's assertions are unchanged.

### Requirement 5: Update living documentation; propose the steering correction

**User Story:** As anyone reading this repo's testing docs, I want them to describe the one
database engine tests actually use, so that I do not set up a `.env.testing` pointing at SQLite
because an old doc told me to.

#### Acceptance Criteria

1. WHEN this spec's tasks are complete THEN the implementer SHALL propose an exact before/after
   edit to `.kiro/steering/tech.md`'s testing section and to Known Discrepancy D5 (closing it),
   for explicit human approval — steering is never edited directly by this spec (project rule).
2. The system SHALL NOT edit any closed spec's historical record as part of this work —
   `.kiro/specs/16-backend-code-quality/*`, and the SQLite mentions in Specs 14 and 15's own
   `requirements.md`/`design.md`/`tasks.md`/`HANDOFF.md` (all merged before this spec; their
   `/100.0`-divisor and raw-SQL-portability notes describe decisions already made and verified
   under the old dual-driver reality, which this spec does not revise).
3. IF any other committed, current doc (`CLAUDE.md`, `.claude/rules/testing.md`,
   `.claude/rules/backend/laravel-pint.md`) is found during implementation to assert that local
   tests run on SQLite THEN it SHALL be corrected in the same PR; a trace at requirements time found
   no such claim in any of the three.

## Cross-Cutting Requirements

- **Security / authorization:** not applicable — this spec touches test infrastructure and two
  read-only reporting controllers' internal SQL construction, not any authorization check.
- **Data isolation:** not applicable — no change to branch scoping or query filtering logic, only
  to which SQL dialect a query is compiled for.
- **Performance:** not applicable — MySQL is already the production and CI engine; no new load is
  introduced locally that CI does not already carry.
- **Error handling:** N/A — no new failure path is introduced. Removing a driver branch removes a
  code path, not a behaviour users or the frontends can observe.
- **Observability:** N/A — no logging, metrics, or activity-log change.

## Out of Scope

- Changing `.env.example`'s `DB_CONNECTION=sqlite` default, `config/database.php`'s default driver
  fallback, or `config/queue.php`'s two `env('DB_CONNECTION', 'sqlite')` fallbacks for the
  `database` queue connection. The live `.env` already uses MySQL, and CI explicitly overrides the
  connection per step, so none of these fallback defaults is ever reached today; they only matter
  before a developer's first `.env` exists, which this spec does not change. Revisit only if the
  user asks for it explicitly.
- The `config('permission.testing')` comment in the vendor-published
  `2026_05_10_003234_create_permission_tables.php` migration. It is not configured anywhere in
  this app (grep confirmed), is inert, and this spec does not touch migrations.
- **Superseded 2026-12-10:** this bullet previously said removing SQLite as an option entirely
  (the PHP extension, `database/database.sqlite`, `composer.json`'s install-time `touch`, the
  `config/database.php`/`config/queue.php` `'sqlite'` fallback defaults, `.env.example`'s
  `DB_CONNECTION=sqlite`) was out of scope, because the old Requirement 1.4 required SQLite to
  remain explicitly selectable for Spec 17. That requirement no longer exists (see "Cross-spec
  dependency" above) — Spec 17 was corrected instead. Whether to also purge these general
  app-scaffold defaults (none of which run during any test, CI or local) is a separate decision
  from "remove SQLite from testing," which this spec has now fully completed; it is flagged to the
  user as an optional follow-up, not silently done here.
- Any change to `.github/workflows/*.yml` — CI is already MySQL-only (Spec 16 T-24) and is not
  touched here.
- Editing `docs/superpowers/plans/2026-06-30-student-report-filter-v2.md` (an archived planning
  doc from a past feature, dated 2026-06-30, that happens to mention SQLite retry behavior). It is
  historical record, not living documentation, and Requirement 5.3 names the three current docs
  this spec does check — this file is deliberately not one of them.
- Any new test for "SQLite no longer works" — this spec does not need to prove the absence of a
  behaviour; the existing MySQL-only tests already prove what remains.
