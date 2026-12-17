# Implementation Plan

Branch and tooling conventions follow `CLAUDE.md` and `.claude/rules/backend/laravel-pint.md`:
every task runs through Sail, and `vendor/bin/sail bin pint --dirty --format agent` runs before
that task is reported done. Each task is committed on its own once its verification gate passes;
tasks are executed and reviewed one at a time (no batching ahead).

- [x] 1. Pin the test database connection in `phpunit.xml`
  - Add `DB_CONNECTION=mysql`, `DB_HOST=mysql`, `DB_PORT=3306`, `DB_USERNAME=sail`,
    `DB_PASSWORD=password` to the existing `<php>` block, next to `DB_DATABASE`.
  - Verification (no new test file; this is a config change, proven by running the suite):
    confirm the developer's own `.env.testing` on this machine still has `DB_CONNECTION=sqlite`
    (or remove/rename it temporarily to prove the point either way), then run
    `vendor/bin/sail artisan test --compact` and confirm the run connects to Sail's MySQL
    `testing` schema — e.g. by a passing count matching the known MySQL-gate total, or by adding
    a throwaway `dd(DB::getDriverName())` in one test and removing it after confirming `mysql`.
  - Run the full suite once more cleanly and record the passed/total count.
  - **Escape-hatch check — superseded 2026-12-10:** this task originally required re-running
    Spec 17's SQLite escape hatch unchanged (old Requirement 1.4). The user later decided to remove
    SQLite from testing entirely instead, and Spec 17's design was corrected to run on MySQL (see
    Task 2/3 history below and requirements.md's "Cross-spec dependency" section). Nothing to
    re-check here any more; `phpunit.xml`'s MySQL pin is unconditional.
  - _Requirements: 1.1, 1.2, 1.3_

- [x] 2. Remove the SQLite branch from `AnalyticsController`
  - **Timeline:** implemented → reverted (commit `2c75039`, reverting `780205e`) when final QA
    found it broke Spec 17's then-still-SQLite-based escape hatch → **re-implemented** (same diff
    as originally planned) after the user decided to remove SQLite from testing entirely and Spec
    17's design was corrected instead of this controller being compromised again. See
    requirements.md Requirement 2 and design.md component 2 for the full history.
  - Delete `$isSqliteDriver` and `isSqlite()`; collapse `yearMonthExpr()`, `hourExpr()`, and
    `jsonExtract()` to their MySQL-only expression, unconditionally, exactly as design §"Components
    and Interfaces" item 2 shows.
  - **Keep the `use Illuminate\Support\Facades\DB;` import** — verified at design time: the file
    has 14 other `DB::table(...)`/`DB::query()` calls, so removing it would break the file.
  - Test: run `tests/Feature/Contract/Kitchen/AnalyticsContractTest.php` (the only test covering
    this controller — route `GET /api/v1/reports/analytics`; it is fixture-based, so the local
    gitignored contract-fixtures directory must be present or it skips instead of verifying
    anything) and confirm it passes unchanged — this is the proof the deleted branch was
    unreachable for the one driver that remains. No new test is added.
  - **Result:** passes on MySQL (22/22, 67 assertions, run together with Task 3's tests).
  - _Requirements: 2.1, 2.3, 2.4_

- [x] 3. Remove the SQLite branch from `SpendingSummaryController`
  - **Timeline:** same as Task 2 — implemented → reverted (commit `2c75039`, reverting `b105827`)
    → re-implemented after Spec 17's design was corrected.
  - Replace the conditional `$monthExpr` with the MySQL-only expression, unconditionally, as
    design item 3 shows.
  - **Remove the `use Illuminate\Support\Facades\DB;` import** — verified at design time: line 30
    (the line being removed) is the file's only `DB::` call, so the import becomes unused.
  - Test: run `tests/Feature/Portal/SpendingSummaryControllerTest.php` (15 tests) and
    `tests/Feature/Contract/Portal/SpendingSummaryContractTest.php` and confirm
    it passes unchanged. No new test is added.
  - **Result:** passes on MySQL (part of the same 22/22, 67-assertion run as Task 2).
  - _Requirements: 2.2, 2.3, 2.4_

- [x] 4. Remove the SQLite fixture-override mechanism from the contract-test harness
  - In `tests/Support/Contract/AssertsApiContract.php`: remove `isRecordingDriverOverrides()`,
    `contractDatabaseDriver()`, the `$overridePath`/`$onSqlite` branching in
    `assertMatchesContractFixture()`, and the doc-comment describing the override. The method
    always reads/writes `$primaryPath`.
  - In `tests/Unit/Contract/AssertsApiContractTest.php`: delete
    `test_sqlite_override_is_written_only_when_the_shape_differs` and
    `test_sqlite_run_prefers_the_override_fixture`; remove the stub's now-unused `$driver`
    property and `$recordingOverrides` property and their `contractDatabaseDriver()` /
    `isRecordingDriverOverrides()` overrides. **Verified at spec-writing time** (`grep -rn
    "CONTRACT_DRIVER_OVERRIDE\|isRecordingDriverOverrides\|contractDatabaseDriver"` repo-wide,
    and `grep -n '\$this->driver\|\$this->recordingOverrides'` in this file): both properties and
    all three methods are used only inside the two tests being deleted, nowhere else in the repo —
    re-run both greps after deleting to confirm zero remaining matches before moving on.
  - Test: run `tests/Unit/Contract/AssertsApiContractTest.php` and every file under
    `tests/Feature/Contract/` and confirm all pass. The harness's own remaining unit tests
    (record mode, compare mode, missing-fixture failure, missing-directory skip) already cover the
    one path that remains — no new test is added.
  - _Requirements: 3.1, 3.2, 3.3_

- [x] 5. Simplify tests that branch on the database driver
  - [x] 5.1 `CheckoutActionTest`: replace the regex-with-optional-group assertion and the separate
    `assertSame(DB::getDriverName() !== 'sqlite', ...)` line in
    `test_checkout_locks_its_inventory_rows_in_id_order_inside_the_transaction` with one exact-match
    `assertSame` of the full SQL string including ` for update`, as design item 6 shows. Remove the
    outdated SQLite sentence from the `queriesDuring()` doc-comment.
    - Test: run this one test method, then the whole file, and confirm it still fails if the lock
      clause is removed (temporarily comment out `lockForUpdate()` in `InventoryStockService` to
      prove the simplified assertion still catches a regression, then restore it) before moving on.
  - [x] 5.2 `InventoryStockServiceTest`: this file has **two** call sites, not a single repeated
    pattern — handle both exactly as design item 7 shows:
    - `test_restock_for_void_locks_its_items_in_one_ordered_query` (line 86) has its own regex with
      a second, separate SQLite-driven optional group (`( for update)?`) in addition to the
      `assertSame($this->expectsLockClause(), ...)` line (line 87, same pattern as the other call
      site). Tighten the regex's optional group to a required ` for update` AND replace the
      `assertSame` line with `assertTrue(str_ends_with(...))`. Leave the regex's other optional
      group (`( and inventory_items\.branch_id = \?)?`) untouched — it is about `BranchScope`, not
      the driver.
    - `test_adjust_rereads_the_item_under_a_lock_inside_a_transaction` (line 101) has no regex to
      tighten; only replace its `assertSame($this->expectsLockClause(), ...)` line with
      `assertTrue(str_ends_with(...))`.
    - Delete `expectsLockClause()` once both call sites no longer reference it.
    - Test: run both affected test methods, then the whole file, with the same temporary
      lockForUpdate-removal check as 5.1 to prove each assertion still catches a regression.
  - [x] 5.3 `StudentLedgerQuery::walletLeg()`'s docblock AND
    `StudentLedgerTest::test_wallet_amounts_convert_from_minor_units_without_losing_centavos()`'s
    assertion failure message: correct both so neither claims tests run on SQLite, per design
    item 8. The `/100.0` divisor and the asserted value (`25.5`) are unchanged in both files —
    only the explanatory text changes.
    - Test: run `StudentLedgerTest` and confirm it still passes — this proves the comment/message
      edit changed nothing behavioral.
  - [x] 5.4 `AnnouncementReadCountTest`'s class docblock: drop the "MySQL and SQLite extract
    differently" claim per design item 9, keeping the "values are pinned" reasoning. No assertion
    in the file changes.
    - Test: run `AnnouncementReadCountTest` and confirm it still passes unchanged.
  - _Requirements: 4.1, 4.2, 4.3, 4.4, 4.5_

- [x] 6. Full regression run, documentation sweep, and the steering proposal
  - Run the complete suite (`vendor/bin/sail artisan test --compact`, now MySQL-backed by Task 1)
    and record the passed/total count. **Verified baseline at spec-writing time: 1693/1693 passed**
    (full MySQL-gate run, 2026-12-10); after this spec's only test-method deletions (the 2 in
    Task 4), the expected total is **1691/1691**. **Result (2026-12-10, final, post all corrections
    above): OK (1691 tests, 4325 assertions)** — matches exactly.
  - Grep `CLAUDE.md`, `.claude/rules/testing.md`, and `.claude/rules/backend/laravel-pint.md` for
    any claim that local tests run on SQLite; requirements-time research found none, re-confirmed
    2026-12-10 after the Spec 17 correction below — still none.
  - **Done 2026-12-10, outside this spec's own files but required to fully remove SQLite from
    testing (user decision):** corrected `.kiro/specs/17-frontend-code-quality/design.md` §4.10.2
    (contract-check command, now `vendor/bin/sail artisan test --compact tests/Feature/Contract`
    on MySQL, with the usual "never run alongside another session's MySQL gate" note) and its
    `HANDOFF.md` §11/§12 (same correction, two references). Spec 17's own task list and checkboxes
    were not touched — only the parts of its design/handoff this spec's SQLite removal made
    inaccurate.
  - Present the human with the exact before/after edit to `.kiro/steering/tech.md` (testing
    section's SQLite paragraphs and Known Discrepancy D5) from design §"Integration Points", and
    apply it only on explicit approval — this task does not edit steering itself.
  - Run `vendor/bin/sail bin pint --dirty --format agent` across every file this spec touched; it
    must report no outstanding changes before the spec is considered complete.
  - _Requirements: 5.1, 5.2, 5.3_
