# Design Document

## Overview

Two independent fixes close Known Discrepancy D5 and the dead code it left behind:

1. **Force the test database connection from `phpunit.xml`**, the one file every local and CI test
   run already shares, instead of leaving it to each developer's gitignored `.env.testing`. This is
   the same technique already proven in this file today: `<env name="DB_DATABASE" value="testing"/>`
   already overrides whatever `.env`/`.env.testing` sets for that key (confirmed: Sail's `testing`
   schema is used today even though no committed file names it as the default). Adding
   `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` the same way makes
   `vendor/bin/sail artisan test`, `vendor/bin/sail bin phpunit`, and CI all resolve to the same
   Sail MySQL container, with no per-developer file able to silently switch the driver.
2. **Delete the driver-conditional code and tests that exist only because SQLite used to run
   locally.** Once no local run can select SQLite, the "other" branch of every
   `DB::getDriverName() === 'sqlite'` check is unreachable application code, and every SQLite-only
   test assertion exists only to prove unreachable code — PHPUnit even running one uses real
   wall-clock CI time for a branch nothing can hit.

This is a pure deletion-and-config-file change: no new class, no new config key beyond the five
`<env>` entries, no schema change, no API behavior change.

## Architecture

No architectural component is added. Five existing surfaces change:

```mermaid
graph LR
    subgraph "Before"
        ET[".env.testing (gitignored, per developer)"] -->|DB_CONNECTION=sqlite| PU1["phpunit.xml<br/>(DB_DATABASE only)"]
        PU1 --> SAT1["sail artisan test<br/>→ SQLite"]
        GATE["explicit -e DB_CONNECTION=mysql<br/>gate command"] --> SAT2["direct phpunit<br/>→ MySQL"]
    end
    subgraph "After"
        PU2["phpunit.xml<br/>(DB_CONNECTION, HOST, PORT,<br/>USERNAME, PASSWORD, DATABASE)"] --> SAT3["sail artisan test<br/>OR direct phpunit<br/>→ MySQL, always"]
    end
```

## Components and Interfaces

### 1. `phpunit.xml` — the single source of test-DB truth

- Purpose: force every test invocation onto Sail's MySQL `testing` schema.
- Add, inside the existing `<php>` block, alongside `DB_DATABASE`:
  ```xml
  <env name="DB_CONNECTION" value="mysql"/>
  <env name="DB_HOST" value="mysql"/>
  <env name="DB_PORT" value="3306"/>
  <env name="DB_USERNAME" value="sail"/>
  <env name="DB_PASSWORD" value="password"/>
  ```
- These are Sail's documented defaults (its own `docker-compose.yml` service is named `mysql`;
  `sail`/`password` are Sail's stock dev credentials, already the literal values in this repo's
  `.env`). They are not secrets; every Sail project ships them in its own `.env.example`.
- A developer whose `.env`/`.env.testing` has different MySQL credentials for some other reason
  can still override at invocation time (`-e DB_PASSWORD=...`), exactly as the old MySQL gate
  command already did (Requirement 1.4) — this file sets the *default*, not an unconditional value.
- No dependency on `.env.testing` existing, or on what it contains, remains after this change.

### 2. `AnalyticsController` — remove `isSqlite()` and its two branches

**History:** implemented, then reverted (final QA, 2026-12-10, commit `2c75039`) because Spec 17's
SQLite escape hatch still existed at that point (old Requirement 1.4) and broke when this branch
was removed — `AnalyticsContractTest` returned `500` against SQLite-in-memory, since SQLite has no
`DATE_FORMAT`, `HOUR`, or `JSON_UNQUOTE(JSON_EXTRACT(...))`. The user then decided (2026-12-10) to
remove SQLite entirely rather than keep this branch alive for it, and Spec 17's design §4.10.2 was
corrected to run on MySQL instead. With that correction in place this component was
**re-implemented** exactly as originally designed below, and verified on MySQL:
`AnalyticsContractTest` passes (part of the 22/22, 67-assertion run also covering component 3).

Current (`app/Http/Controllers/Kitchen/AnalyticsController.php`):
```php
private ?bool $isSqliteDriver = null;
...
private function isSqlite(): bool
{
    return $this->isSqliteDriver ??= DB::getDriverName() === 'sqlite';
}

private function yearMonthExpr(string $column): string
{
    return $this->isSqlite()
        ? "strftime('%Y-%m', {$column})"
        : "DATE_FORMAT({$column}, '%Y-%m')";
}

private function hourExpr(string $column): string
{
    return $this->isSqlite()
        ? "CAST(strftime('%H', {$column}) AS INTEGER)"
        : "HOUR({$column})";
}

private function jsonExtract(string $column, string $path): string
{
    // SQLite's json_extract returns unquoted values natively; MySQL needs JSON_UNQUOTE
    return $this->isSqlite()
        ? "json_extract({$column}, '{$path}')"
        : "JSON_UNQUOTE(JSON_EXTRACT({$column}, '{$path}'))";
}
```
After: delete `$isSqliteDriver` and `isSqlite()`; each of the three methods returns only its MySQL
expression (`DATE_FORMAT(...)`, `HOUR(...)`, `JSON_UNQUOTE(JSON_EXTRACT(...))`), unconditionally.
**Verified (`grep -n "DB::" app/Http/Controllers/Kitchen/AnalyticsController.php`): the file has 14
other `DB::table(...)`/`DB::query()` calls, so `use Illuminate\Support\Facades\DB;` SHALL stay —
removing it would break the file.**

### 3. `SpendingSummaryController` — remove the `monthExpr` branch

**History:** implemented, then reverted (final QA, 2026-12-10, commit `2c75039`), then
re-implemented after Spec 17's design was corrected — same sequence and reason as component 2.
Verified on MySQL: `SpendingSummaryContractTest` and `SpendingSummaryControllerTest` (15 tests)
pass.

Current:
```php
$monthExpr = DB::connection()->getDriverName() === 'sqlite'
    ? "strftime('%Y-%m', created_at) as month"
    : "DATE_FORMAT(created_at, '%Y-%m') as month";
```
After:
```php
$monthExpr = "DATE_FORMAT(created_at, '%Y-%m') as month";
```
**Verified (`grep -n "DB::" app/Http/Controllers/Portal/SpendingSummaryController.php`): line 30 is
the file's only `DB::` call. After this change `use Illuminate\Support\Facades\DB;` is unused and
SHALL be removed** — unlike `AnalyticsController`, this file has no other reason to keep it.

### 4. `tests/Support/Contract/AssertsApiContract.php` — remove the SQLite fixture override

Current `assertMatchesContractFixture()` branches on `contractDatabaseDriver() === 'sqlite'` to
prefer a `.sqlite.json` fixture when recording or asserting (see design excerpt in requirements.md
and the file itself, lines ~73–127). After this change:
- Remove `isRecordingDriverOverrides()`, `contractDatabaseDriver()`, and the `$overridePath` /
  `$onSqlite` logic.
- `assertMatchesContractFixture()` always writes to and reads from `$primaryPath`.
- The `CONTRACT_DRIVER_OVERRIDE` env flag is no longer read anywhere; it is simply unused once this
  method stops checking it (no separate removal step needed elsewhere — grep confirms this is its
  only reader).
- The doc-comment above the method ("The primary fixture is recorded on MySQL. A `.sqlite.json`
  override exists only where the SQLite shape differs (hazard H15)...") is removed since there is
  only one fixture path now.

### 5. `tests/Unit/Contract/AssertsApiContractTest.php` — remove the two SQLite-override tests

Delete `test_sqlite_override_is_written_only_when_the_shape_differs` and
`test_sqlite_run_prefers_the_override_fixture` (lines ~145–172). After component 4's removal, the
stub's `$driver` property, `contractDatabaseDriver()` override, and `$recordingOverrides` /
`isRecordingDriverOverrides()` override in this test class become unused and are removed in the
same commit (confirm with a grep across the file that nothing else reads them first — `$driver`
defaults to `'mysql'` and no other test in the file sets it to anything else today).

### 6. `CheckoutActionTest` — assert the lock unconditionally

Current:
```php
$this->assertMatchesRegularExpression('/^select \* from inventory_items where id in \(\?, \?\) order by id asc( for update)?$/', $locks[0]['sql']);
$this->assertGreaterThan($outerLevel, $locks[0]['level']);
$this->assertSame(DB::getDriverName() !== 'sqlite', str_ends_with($locks[0]['sql'], ' for update'));
```
After:
```php
$this->assertSame('select * from inventory_items where id in (?, ?) order by id asc for update', $locks[0]['sql']);
$this->assertGreaterThan($outerLevel, $locks[0]['level']);
```
The regex's optional `for update` group and the separate driver-conditional `assertSame` collapse
into one exact-match assertion: the SQL this test observes on the only driver that remains always
ends in ` for update`, so there is nothing left to branch on. The class doc-comment on
`queriesDuring()` ("SQLite compiles `lockForUpdate()` to nothing, so only MySQL shows `for update`.")
is removed with it.

### 7. `InventoryStockServiceTest` — remove `expectsLockClause()`

**Verified there are two call sites, not one pattern repeated identically — the first
(`test_restock_for_void_locks_its_items_in_one_ordered_query`, line 86) also has its own regex with
a SQLite-driven optional group that component 6's equivalent fix must not skip here:**

Call site 1 (lines 86–87):
```php
$this->assertMatchesRegularExpression('/^select \* from inventory_items where id in \(\?, \?\)( and inventory_items\.branch_id = \?)? order by id asc( for update)?$/', $locks[0]['sql']);
$this->assertSame($this->expectsLockClause(), str_ends_with($locks[0]['sql'], ' for update'));
```
After — tighten the regex's `( for update)?` to a required ` for update`, same treatment as
component 6 (the `( and inventory_items\.branch_id = \?)?` group is unrelated to the driver — it
reflects whether `BranchScope` added a `branch_id` filter to this query and stays optional):
```php
$this->assertMatchesRegularExpression('/^select \* from inventory_items where id in \(\?, \?\)( and inventory_items\.branch_id = \?)? order by id asc for update$/', $locks[0]['sql']);
$this->assertTrue(str_ends_with($locks[0]['sql'], ' for update'));
```

Call site 2 (`test_adjust_rereads_the_item_under_a_lock_inside_a_transaction`, line 101, no regex to
tighten — it only filters by `str_starts_with` and then checks the trailing clause directly):
```php
$this->assertSame($this->expectsLockClause(), str_ends_with($locks[0]['sql'], ' for update'));
```
After:
```php
$this->assertTrue(str_ends_with($locks[0]['sql'], ' for update'));
```

`expectsLockClause()` (lines ~249–252) is deleted once both call sites no longer reference it.

### 8. `StudentLedgerQuery::walletLeg()` — correct the docblock only

Current comment:
```php
/**
 * `ABS(amount) / 100.0` — bavix stores minor units and signs withdrawals negative.
 * The `.0` is mandatory: tests run on SQLite, which performs integer division, so
 * `2550 / 100` would silently yield 25 and destroy the centavos.
 * ...
 */
```
After: replace the second sentence so it no longer claims SQLite still runs, e.g.:
```php
 * `ABS(amount) / 100.0` — bavix stores minor units and signs withdrawals negative. The
 * explicit `.0` keeps this a float division regardless of driver.
```
The `/100.0` in the actual query string is unchanged (Requirement 4.4 allows keeping it; MySQL's
`/` already returns a decimal for two integers, so the literal `.0` is now belt-and-suspenders, not
load-bearing — removing it is unnecessary churn for zero benefit).

**Same wording fix, same file family** — `tests/Feature/Kitchen/StudentLedgerTest.php`, the
assertion this docblock explains:
```php
$this->assertSame(25.5, $response->json('data.0.amount'), 'SQLite integer division would truncate this to 25.');
```
After — only the third argument (the assertion's failure message) changes, the asserted value
(`25.5`) does not:
```php
$this->assertSame(25.5, $response->json('data.0.amount'), 'Integer division would truncate this to 25; the divisor must stay a float.');
```

### 9. `AnnouncementReadCountTest` — correct the class docblock only

Current:
```php
/**
 * Read counts and recipients come from the notifications' JSON `announcement_id`, which MySQL
 * and SQLite extract differently, so the values are pinned here (Spec 16 T-9 follow-up).
 */
class AnnouncementReadCountTest extends TestCase
```
After — drop the now-inaccurate cross-driver claim, keep the "why pinned" reasoning that stands on
its own:
```php
/**
 * Read counts and recipients come from the notifications' JSON `announcement_id`, so the
 * values are pinned here (Spec 16 T-9 follow-up).
 */
class AnnouncementReadCountTest extends TestCase
```
No assertion in the file changes.

## Integration Points

- **Depends on:** Spec 16 T-24 (CI is already MySQL-only; this spec does not touch
  `.github/workflows/*.yml`).
- **Consumed by:** nothing downstream — this is internal test/dev infrastructure, and no contract,
  event shape, route, or table this spec touches is exposed to either frontend.
- **Spec 17 cross-spec correction (2026-12-10, superseded the original plan):** Spec 17
  (`.kiro/specs/17-frontend-code-quality`), currently active, used to run its contract-check step
  (design §4.10.2) with `-e DB_CONNECTION=sqlite -e DB_DATABASE=:memory:`, specifically so it could
  run concurrently with another session's MySQL gate without colliding. The user decided SQLite
  must not be used anywhere in testing, including this escape hatch — overriding this spec's
  earlier Requirement 1.4 and Spec 17's design as originally written, not something to work around.
  Spec 17's `design.md` §4.10.2 and `HANDOFF.md` (§11, §12) were corrected (2026-12-10) to run the
  contract suite on the same shared MySQL `testing` schema as everything else, under the same
  existing "never run two MySQL test runs at once" rule the full suite already lives by. Verified:
  `vendor/bin/sail artisan test --compact tests/Feature/Contract` passes on MySQL (part of the
  22/22 run also covering components 2–3). No separate concurrency mechanism was built — the
  simpler option (shared schema, same existing constraint) was chosen over a dedicated second
  schema, by explicit user decision, to avoid adding infrastructure the problem doesn't need.
- **Steering:** proposes (does not make) an edit to `.kiro/steering/tech.md`:
  - Testing section, replace: *"Tests must pass on **both** MySQL (production engine) and SQLite.
    CI runs MySQL on every PR (`ci.yml`), and SQLite is checked locally. Driver-specific SQL needs a
    SQLite branch (see `AnalyticsController::isSqlite()`, `SpendingSummaryController`)"*
    with: *"Tests run on MySQL only, locally and in CI — `phpunit.xml` pins the connection, so a
    local `.env.testing` cannot select another driver. SQLite is not used anywhere in this repo's
    testing (removed entirely by Spec 18, 2026-12-10); `AnalyticsController` and
    `SpendingSummaryController` have one SQL path each, MySQL-only. Spec 17's contract-check step
    runs on the same shared MySQL `testing` schema as the full suite — never run it alongside
    another session's MySQL test run."*
  - Replace: *"`vendor/bin/sail artisan test` runs **SQLite** locally: Collision clears the `.env`
    variables, so the gitignored local `.env.testing` (`DB_CONNECTION=sqlite`) wins and the
    gitignored `testing` file in the repo root is used"* — this paragraph is deleted; it describes
    the behavior this spec removes.
  - Replace: *"Explicit MySQL and SQLite gates (call `vendor/bin/phpunit` directly...)"* with a
    single-gate description: `vendor/bin/sail artisan test` (or `vendor/bin/sail bin phpunit`
    directly) is now sufficient on its own.
  - Known Discrepancies table: close D5 with `*(Resolved by Spec 18: `phpunit.xml` now pins
    DB_CONNECTION=mysql; SQLite is no longer used anywhere in local or CI testing.)*`, following
    the existing convention for D2–D4/D6.

## Data Models

Not applicable. No schema, migration, or stored data shape changes.

## Security Considerations

Not applicable. `sail`/`password` committed to `phpunit.xml` are Sail's published, non-secret local
dev defaults, already present verbatim in this repo's own (gitignored) `.env`. No production,
staging, or CI credential is touched — CI's MySQL service container already sets its own
`DB_USERNAME`/`DB_PASSWORD` as GitHub Actions step env, which takes precedence the same way.

## Migration & Rollout

- No schema or deployed-infrastructure change; nothing to roll back in production.
- **Existing developer machines:** anyone with a gitignored `.env.testing` setting
  `DB_CONNECTION=sqlite` keeps that file — it simply stops being read for that key once
  `phpunit.xml` forces it. No developer action is required for tests to start running on MySQL; a
  developer who wants to delete the now-inert file may, but this spec does not require it (it is
  outside version control and not something this spec can touch for everyone).
- **Rollback:** reverting the `phpunit.xml` change alone (one file) restores the previous
  driver-selection behavior; the code/test deletions (components 2–9) would need their git history
  reverted too if SQLite support had to come back, which is why they land as separate, clearly
  described commits per the task list (easy to `git revert` individually if ever needed) — this is
  exactly what happened once already: components 2–3 were reverted (commit `2c75039`, reverting
  `780205e` and `b105827`) when final QA found they broke Spec 17's (then still SQLite-dependent)
  escape hatch, then re-implemented after Spec 17's design was corrected to no longer need SQLite
  at all (user decision, 2026-12-10). Any future rollback of components 2–3 alone would need to
  restore Spec 17's SQLite-based command too, or the controllers would have a SQLite branch nothing
  exercises.

## Error Handling

No new error paths. Removing a branch that only ever executed under a driver no local run can
select removes a code path, not a handled error case. The MySQL-only assertions this spec adds
(components 6–7) still fail loudly if MySQL's `lockForUpdate()` ever stops compiling to
`for update` — the behavior they protect is unchanged, only the irrelevant alternative branch is
gone.

## Testing Strategy

- **Task-level verification gate (every task):** run the narrowed test file(s) the task touched,
  then the full suite via `vendor/bin/sail artisan test` (now MySQL-backed) to prove nothing else
  regressed. Record the pass/total count per task, per this repo's existing `.claude/rules/testing.md`
  conventions.
- **Component 1 (`phpunit.xml`) proof — two directions, both required:**
  1. *Default changed:* with the developer's existing `.env.testing` left untouched
     (`DB_CONNECTION=sqlite` still in it), run `vendor/bin/sail artisan test --compact` and confirm
     the run connects to MySQL (a quick `DB::getDriverName()` assertion in one throwaway test,
     removed afterward, is the clearest proof if the suite's own output doesn't make the driver
     obvious).
  2. *Escape hatch preserved (historical, no longer applicable):* this step originally re-ran
     Spec 17's SQLite escape-hatch command here to prove this spec hadn't taken it away. That
     requirement (old 1.4) and Spec 17's SQLite-based command were both superseded on 2026-12-10 —
     SQLite is no longer used anywhere in testing, so there is nothing left to preserve. The new
     equivalent check is simply: run `vendor/bin/sail artisan test --compact tests/Feature/Contract`
     (now MySQL, per Spec 17's corrected design.md §4.10.2) and confirm it passes.
- **Components 2–3 (controllers) — timeline, for the record:** implemented → reverted (final QA,
  commit `2c75039`) → re-implemented, after the cross-spec blocker was removed rather than worked
  around. The original gate below (run these controllers' own MySQL feature/contract tests) was
  correct *once SQLite was no longer reachable at all* — the gap during the revert window was that
  these MySQL-only tests can never, by construction, catch a SQLite regression, so they were
  insufficient proof while Spec 17's SQLite escape hatch still existed. With that escape hatch gone
  (Spec 17 corrected, not this spec's controllers re-compromised), the original gate is now
  sufficient and was run as such:
  **Components 2–3 (controllers) — verified file names, there is no dedicated
  `AnalyticsControllerTest`:** `AnalyticsController` (route `GET /api/v1/reports/analytics`) is
  covered only by `tests/Feature/Contract/Kitchen/AnalyticsContractTest.php` (3 tests, fixture-based
  — skips if the local, gitignored contract-fixtures directory is absent, so this check must be
  run with it present). `SpendingSummaryController` is covered by both
  `tests/Feature/Portal/SpendingSummaryControllerTest.php` (15 ordinary feature tests, not
  fixture-dependent) and `tests/Feature/Contract/Portal/SpendingSummaryContractTest.php`. Run all
  of these and confirm they pass unchanged after the branch removal — this is the proof that the
  deleted branch was truly dead for the one driver that remains. **Result: 22/22 tests, 67
  assertions, all passing on MySQL.**
- **Components 4–5 (contract harness):** `AssertsApiContractTest` (the harness's own unit tests)
  must still pass after removing the two SQLite-specific cases; the remaining tests already cover
  record mode, compare mode, the missing-fixture failure, and the missing-directory skip, so
  coverage of the (now single) real path is unchanged.
- **Components 6–7 (locking tests):** `CheckoutActionTest::test_checkout_locks_its_inventory_rows_in_id_order_inside_the_transaction`
  and the two `InventoryStockServiceTest` cases must still pass, now asserting the lock
  unconditionally — this is the proof the simplification didn't silently stop checking anything.
- **No new test is required.** This spec removes dead branches and aligns configuration; it does
  not add behavior, so there is nothing new to prove beyond "the MySQL-only path still works,"
  which the existing (now-simplified) tests already assert.
