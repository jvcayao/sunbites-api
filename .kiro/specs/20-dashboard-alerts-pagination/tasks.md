# Implementation Plan

Backend tasks (1, 2, 4, 5, 6, 7, 8, 9, 10, 11, 13, 14) are implemented in this repo (`~/sunbites-api`). Tasks
3 and 12 are frontend work in `~/sunbites-pos` and are listed here for traceability only — they cannot be
executed from this repo and need that codebase open.

> **Process requirement for every backend task (1, 2, 4, 5, 6, 7, 8, 9, 10, 11):** apply the
> `laravel-best-practices` skill while writing or editing any backend code in this task list — it governs
> Eloquent query patterns, N+1 avoidance, validation, and the other Laravel-ecosystem conventions this spec's
> own design already follows (e.g. `paginationMeta()`, `Rule::enum()`, `whereContainsLiteral()`). This is in
> addition to, not instead of, running Pint and the tests each task already calls for.
>
> **After every backend task (1–11) is complete and its own tests pass**, before Task 13's final verification
> pass, run a review with the `laravel-simplifier` agent over everything changed in Tasks 1–11 (see Task 14
> below). Do not skip this even though Task 13 already runs Pint and the full suite — Pint is formatting
> only, and this spec's own earlier mistakes (an unvalidated `per_page`, a hardcoded enum list instead of
> `Rule::enum()`, a raw `LIKE` instead of `whereContainsLiteral()`) are exactly the kind of thing a
> Laravel-aware simplification pass is positioned to catch that tests and formatting won't.

> **Requirement 8 (Billing Report) needs no task.** Verified against both repos: `BillingReportController`
> already paginates correctly, and `~/sunbites-pos`'s `billing-report-screen.tsx` already renders working
> pagination controls wired to `meta`, resetting to page 1 on every filter change. There is nothing to
> implement here — it is kept in requirements.md only as a record of what was checked.

- [x] 1. Cap the Dashboard's Low Stock Alerts and add a total count
  - In `App\Http\Controllers\Kitchen\DashboardController::index`, replace the unbounded `low_stock` query
    with a cloned-query pair: one `count()` for `low_stock_total_count`, one capped
    `orderByRaw('quantity = 0 DESC')->orderByRaw('quantity / NULLIF(restock_threshold, 0) ASC')->limit(10)->get()`
    for `low_stock`, keeping the existing per-item mapping shape unchanged
  - Add both fields to the JSON response alongside the existing ones (additive — nothing removed/renamed)
  - Write feature tests in `tests/Feature/Reports/DashboardTest.php`: seed 15 low-stock items in one branch
    and assert exactly 10 come back ordered out-of-stock-first, with `low_stock_total_count === 15`; seed a
    second branch's low-stock items and assert they never appear; seed zero low-stock items and assert
    `low_stock === []` and `low_stock_total_count === 0` with a 200 response
  - _Requirements: 1.1, 1.2, 1.3, 1.4_

- [x] 2. Cap the Dashboard's Outstanding Credit Alerts and add a total count
  - In the same `DashboardController::index`, apply the identical clone-count/clone-cap pattern to
    `credit_alerts`: `orderByDesc('credit_balance')->limit(10)`, plus `credit_alerts_total_count`
  - Write feature tests in `tests/Feature/Reports/DashboardTest.php`: seed 15 students with
    `credit_balance > 0` and assert exactly 10 come back ordered by highest balance first, with
    `credit_alerts_total_count === 15`; seed zero and assert `credit_alerts === []` and
    `credit_alerts_total_count === 0` with a 200 response
  - _Requirements: 2.1, 2.2, 2.3_

- [ ] 3. (sunbites-pos) Bound the dashboard alert widgets and add "View all" links
  - Give the Low Stock and Credit Alert widget containers a fixed `max-height` with `overflow-y-auto`
  - Render "View all ({{ total_count }})" under each widget when its `*_total_count` exceeds the returned
    array length, linking Low Stock to the Inventory page and Credit Alerts to the Students/Credits page
  - Write a component test asserting the widget never exceeds its fixed height regardless of list length, and
    that "View all" only renders when `total_count` exceeds the capped list
  - _Requirements: 3.1, 3.2, 3.3, 3.4_

- [x] 4. Paginate the POS Inventory list
  - Create `App\Http\Requests\Kitchen\ListInventoryRequest` (`authorize()` returns `true`;
    `per_page => ['nullable', 'integer', 'min:1', 'max:100']`)
  - Update `InventoryController::index` to type-hint `ListInventoryRequest`, call
    `InventoryItem::active()->with('menuItems')->orderBy('name')->paginate($perPage ?? 25)`, and return
    `['data' => InventoryItemResource::collection($items->items()), 'meta' => $this->paginationMeta($items)]`
  - Write feature tests in `tests/Feature/InventoryTest.php`: seed 30 active items, assert default page size
    is 25 and `meta.last_page === 2`; request `?per_page=10&page=2` and assert the correct slice and `meta`;
    assert an archived item is excluded (unchanged `active()` filter behavior) and a second branch's items
    never appear
  - **Update these existing tests in `tests/Feature/InventoryTest.php`, which assert the current bare-array
    shape of `GET /api/v1/pos/inventory` and will otherwise fail or silently mis-assert once the response
    becomes `{data, meta}`:**
    - `test_admin_can_view_inventory` (line 71): `assertJsonStructure([['id', ...]])` → wrap the expected
      shape as `['data' => [['id', ...]], 'meta' => [...]]`
    - `test_inventory_is_branch_scoped` (line 184): `array_column($response->json(), 'id')` →
      `array_column($response->json('data'), 'id')`
    - `test_archive_item_hides_from_active_list` (line 294) and `test_unarchive_item_shows_in_active_list`
      (line 308): same `array_column($response->json(), 'id')` → `array_column($response->json('data'), 'id')`
      fix
    - `test_pos_list_leaves_out_archived_items` (line 330): `array_column($response->json(), 'id')` →
      `array_column($response->json('data'), 'id')`
    - `test_another_branchs_archived_item_is_in_neither_list` (line 341, the `$pos` half only): the current
      `$this->assertSame([], $pos->assertOk()->json())` must become
      `$this->assertSame([], $pos->assertOk()->json('data'))` — the bare `[]` no longer matches the new
      top-level `{data: [], meta: {...}}` object
  - _Requirements: 4.1, 4.2, 4.3, 4.4_

- [x] 5. Paginate the References → Inventory management list and add an `is_archived` filter
  - Update `InventoryController::indexForManagement` to reuse `ListInventoryRequest` and the same
    `paginate()`/`paginationMeta()` pattern as Task 4, querying `InventoryItem::query()` (not `active()`, so
    archived items remain included when unfiltered)
  - Add `'is_archived' => ['nullable', 'boolean']` to `ListInventoryRequest::rules()` (shared with Task 4,
    which ignores it) and apply it via `->when(isset($validated['is_archived']), fn ($q) =>
    $q->where('is_archived', $validated['is_archived']))` before `->paginate(...)` — `isset()`, not
    `array_key_exists()`, matching the project's existing pattern for this exact kind of filter,
    `FeedbackController::index`'s `is_read` check
  - Found during frontend verification: `references-inventory-screen.tsx` derives its "Active Items" table,
    its "Archived Items (N)" collapsible section, and that section's count all from one fetch today. Without
    this filter, once the combined list is paginated, the Archived count would only reflect whatever archived
    rows happened to land on the current page, not the true total — this filter is what lets the frontend
    (Task 12) split that into two independently paginated, independently accurate requests
  - Write feature tests in `tests/Feature/InventoryTest.php`: seed 30 items including archived ones; assert
    an unfiltered request still returns both kinds mixed (today's behavior, preserved); assert
    `?is_archived=0` returns only non-archived items with `meta.total` equal to the non-archived count only;
    assert `?is_archived=1` returns only archived items with `meta.total` equal to the archived count only;
    assert paginating one filter's results doesn't change the other filter's `meta.total`. (Criterion 5.3,
    the frontend's two-separate-requests behavior, is Task 12's responsibility, not this one.)
  - **Update these existing tests in `tests/Feature/InventoryTest.php`, same shape-break as Task 4 but for
    `GET /api/v1/references/inventory`:**
    - `test_references_list_includes_the_branchs_archived_items` (line 319):
      `collect($response->json())->pluck('is_archived', 'id')->all()` →
      `collect($response->json('data'))->pluck('is_archived', 'id')->all()` — this test calls the endpoint
      with no `is_archived` param, so it keeps asserting on the unfiltered (both-kinds) response; no other
      change needed
    - `test_another_branchs_archived_item_is_in_neither_list` (line 340, the `$references` half):
      `$this->assertSame([], $references->assertOk()->json())` →
      `$this->assertSame([], $references->assertOk()->json('data'))`
  - _Requirements: 5.1, 5.2, 5.4_

- [x] 6. Add the unpaginated inventory `options` lookup endpoint
  - Found during frontend verification: three screens in `~/sunbites-pos` fetch today's bare-array
    `/references/inventory` purely as a complete lookup list (an ingredient-mapping picker and two "Item"
    filter dropdowns) and would silently lose 125+ of 150 items once Task 5 paginates it
  - Add `InventoryController::options(): JsonResponse` returning
    `InventoryItem::query()->orderBy('name')->get()` (same scope as `indexForManagement` — includes archived
    items, branch-scoped via `HasBranch`) wrapped as `['data' => InventoryItemResource::collection($items)]`,
    with no `page`/`per_page` — deliberately unpaginated
  - Register `GET /api/v1/references/inventory/options` in `routes/kitchen-api.php`, under the same
    `role:admin|manager|supervisor` middleware as `/references/inventory`. Checked the route file directly:
    no existing GET route uses a bare `{item}` wildcard under `/references/inventory/` (only `PUT`, `DELETE`,
    and `PATCH .../archive`/`.../unarchive` do), so there's no actual ordering conflict to avoid — place it
    next to `/references/inventory/history` anyway, for the same readability reason that route's own comment
    gives
  - Write feature tests in `tests/Feature/InventoryTest.php`: assert the response is a bare, unpaginated
    array including archived items; assert branch scoping; assert the same role gate as `/references/inventory`
    (401 unauthenticated, 403 wrong role)
  - _Requirements: 12.1, 12.2, 12.3_

- [x] 7. Paginate the Inventory Report's Stock Snapshot table, add server-side status filtering, and
      paginate the Discrepancy Summary with its own page parameter
  - [x] 7.1 Move the summary counts off the in-memory collection and onto independent `count()` queries
    - In `InventoryReportController::index`, replace `$items->filter(...)->count()` for `out_of_stock`,
      `below_threshold`, `over_stock`, and `total_items` with four cloned-query `count()` calls over the
      unfiltered, unpaginated item set, so they stay correct once `$items` itself is paginated
    - Write a feature test in `tests/Feature/Reports/InventoryReportTest.php` asserting the summary counts
      match the full branch total even when `items` is requested with `per_page=1`
    - _Requirements: 6.2_
  - [x] 7.2 Paginate the `items` list and add the `status` filter
    - Add `'status' => ['nullable', Rule::in(['out', 'low', 'over'])]` **and**
      `'per_page' => ['nullable', 'integer', 'min:1', 'max:100']` to `ShowInventoryReportRequest::rules()`,
      which today validates only `from`/`to`/`type`/`item_id` — without the second rule,
      `$validated['per_page']` would silently be unvalidated and unclamped (`FormRequest::validated()` only
      returns keys that have a rule), reopening exactly the unbounded-request-size problem this spec exists
      to close
    - In `InventoryReportController::index`, apply the `status` filter via the three conditions in the design
      (`out` → `quantity = 0`; `low` → `quantity > 0 AND quantity <= restock_threshold`; `over` →
      `overstock_threshold IS NOT NULL AND quantity > overstock_threshold`), then
      `->paginate($validated['per_page'] ?? 25)`, returning `items` as `{data, meta}`
    - Write feature tests in `tests/Feature/Reports/InventoryReportTest.php`: pagination shape and default
      per-page (mirroring Task 4's tests); `?status=low` returns only matching items; an invalid `status`
      value returns 422; an out-of-range `?per_page=99999` returns 422 (the gap this bullet exists to close)
    - _Requirements: 6.1, 6.4_
  - [x] 7.3 Paginate the Discrepancy Summary section with its own `discrepancy_page` parameter
    - `buildDiscrepancySection()` currently ends `->get()->sortByDesc(fn ($row) => abs((float)
      $row->net_change))->values()->map(...)->all()` — move that sort into the query itself before
      paginating, since paginating first would only sort each page relative to itself, not the full set:
      add `->orderByRaw('ABS(net_change) DESC')` (valid because MySQL allows `ORDER BY` to reference the
      `net_change` `SELECT`-alias already defined via `DB::raw('SUM(inventory_logs.quantity_change) as
      net_change')`), then `->paginate(25, ['*'], 'discrepancy_page')->through(fn ($row) => [...existing
      per-row mapping...])`, changing the method's return type from `array` to the paginator/its `{data,
      meta}` shape
    - Laravel's `paginate($perPage, $columns, $pageName)` signature reads the page number from whatever
      query-string key `$pageName` names — passing `'discrepancy_page'` there means it's read automatically,
      with **no** manual `$request->integer(...)` parsing needed and **no** separate `discrepancy_per_page`;
      like `logs`, this uses a fixed page size of 25, only the page number is configurable, and it has no
      upper-bound clamp (unlike `per_page`, a page **number** isn't a request-size risk) — distinct from the
      existing `page` parameter which continues to drive only the `logs` pagination, found during frontend
      verification that `logs` and `discrepancy` are fetched in one request (`reportApi.inventory(..., page,
      include_logs: true, include_discrepancy: true)`), so sharing one `page` param would make paging one
      table silently move the
      other
    - Write a feature test in `tests/Feature/Reports/InventoryReportTest.php` seeding manual adjustments on
      30 distinct items and asserting `discrepancy` paginates independently of `items` and `logs` — explicitly
      assert that changing `page` does not change `discrepancy.meta.current_page` and that changing
      `discrepancy_page` does not change `logs.meta.current_page`
    - **Update these existing tests in `tests/Feature/Reports/InventoryReportTest.php`, which index
      `discrepancy` as today's bare array and will otherwise fail or silently mis-assert:**
      - `test_discrepancy_section_groups_manual_logs_by_item_with_correct_net_change` (lines 166–176):
        `$discrepancy = $response->json('discrepancy'); ... $discrepancy[0]['item_name']` →
        `$response->json('discrepancy.data')` and index into that instead
      - `test_discrepancy_section_is_empty_when_no_manual_logs_in_range` (line 187):
        `assertEmpty($response->json('discrepancy'))` → `assertEmpty($response->json('discrepancy.data'))` —
        the unmodified assertion would now check an object with `data`/`meta` keys, which is never "empty"
        even when there are zero discrepancy rows, so this test would start passing for the wrong reason
        (or fail) without the fix
    - _Requirements: 6.5, 14.1, 14.2_

- [x] 8. Paginate the Daily Summary's Items Sold table
  - Add `'per_page' => ['nullable', 'integer', 'min:1', 'max:100']` to `ShowDailySummaryRequest::rules()`
  - In `DailySummaryController::index`, change the `items_sold` query to
    `->paginate($validated['per_page'] ?? 25)`, returning it as `{data, meta}`; leave `total_orders`,
    `payment_breakdown`, `total_discounts`, `total_revenue`, `cashier_breakdown`, and `credit_collections`
    unchanged
  - Create `tests/Feature/Reports/DailySummaryTest.php` (no feature test exists for this controller yet):
    seed 30 distinct items sold in one day, assert default page size 25 and correct `meta`; assert the other
    top-level fields are unaffected by `items_sold` pagination; note `GET /reports/daily-summary` is
    `role:admin|manager` only (no supervisor, unlike most reports in this spec) — the wrong-role-403 test for
    this route must use a `supervisor` user specifically, not a generic non-admin/manager role, or it would
    pass without actually proving the narrower gate
  - _Requirements: 7.1, 7.2, 7.3_

- [x] 9. Paginate a single inventory item's adjustment-history log
  - Create `App\Http\Requests\Kitchen\ListInventoryLogsRequest` (same `per_page` rule as
    `ListInventoryRequest`; a separate class since it validates a different route)
  - Update `InventoryController::logs` to type-hint `ListInventoryLogsRequest` and
    `$item->logs()->with('adjustedBy:id,first_name,last_name')->latest('created_at')->paginate($perPage ?? 25)`,
    returning `{data, meta}`
  - Write feature tests in `tests/Feature/InventoryTest.php`: seed 30 logs on one item, assert pagination
    shape and default per-page; request logs for another branch's item id and assert the existing 404
    behavior is unchanged
  - _Requirements: 9.1, 9.2_

- [x] 10. Paginate an announcement's recipient/read-receipt list
  - In `AnnouncementController::show`, paginate the `notifications` lookup
    (`$request->integer('per_page', 25)` clamped to `[1, 100]`, no new Form Request needed for one optional
    integer on a route with no other input), resolve `notifiables` from only the current page's rows, and
    nest `recipients` as `{data, meta}` under the existing `data` object
  - Write feature tests in `tests/Feature/Kitchen/AnnouncementTest.php`: seed an announcement with 30
    recipients, assert `recipients` paginates with default 25 and correct `meta`; assert
    `AnnouncementController::index`'s own 15-per-page pagination is unaffected
  - **Update these existing tests, which assert the current bare-array shape of `data.recipients` and will
    otherwise fail or silently mis-assert:**
    - `tests/Feature/Kitchen/AnnouncementReadCountTest.php::test_detail_lists_each_recipient_of_the_announcement_with_their_read_state`
      (line 76): `collect($response->json('data.recipients'))` →
      `collect($response->json('data.recipients.data'))` — unfixed, this would iterate over the `{data,
      meta}` object's two keys instead of the recipient rows and throw when it tries to read `['name']` off
      the `meta` sub-array
    - `tests/Feature/Kitchen/AnnouncementQueryCountTest.php::test_detail_runs_the_same_number_of_queries_for_one_or_five_recipients`
      (line 61): `assertJsonCount(5, 'data.recipients')` → `assertJsonCount(5, 'data.recipients.data')`.
      This file's whole point is pinning a **fixed query count regardless of recipient count** — `paginate()`
      adds one extra `COUNT(*)` query compared to today's plain `get()`, but that extra query is itself fixed
      (same for 1 recipient or 5), so `$queriesForOne === $queriesForFive` must still hold; if implementing
      this task makes the two counts diverge, that is a real N+1 regression to fix, not a number to shrug off
      by updating the assertion
  - _Requirements: 10.1, 10.2, 10.3_

- [x] 11. Paginate the POS Menu Mgmt list and add server-side category/search filtering
  - Create `App\Http\Requests\Kitchen\ListPosMenuItemsRequest` with `per_page` (same rule as the other new
    requests), plus `'category' => ['nullable', Rule::enum(MenuCategory::class)]` and
    `'search' => ['nullable', 'string', 'max:255']` — `Rule::enum()`, not a hardcoded `['meal', 'snack',
    'drink', 'extra']` list, matching `SavePosMenuItemRequest::rules()`'s existing validation of the same
    `category` column (checked directly: that's the project's own established pattern here)
  - Found during frontend verification: `MenuMgmtTab` filters its category pills and search box client-side
    over the full fetched array today — that breaks once only one page is fetched at a time, so this task
    adds the same filters server-side rather than only adding pagination
  - Update `PosMenuItemController::index` to type-hint `ListPosMenuItemsRequest`, apply
    `->when($category, fn ($q, $c) => $q->where('category', $c))` and
    `->when($search, fn ($q, $s) => $q->whereContainsLiteral('lower(name)', mb_strtolower($s)))` — **not**
    `->where('name', 'like', "%{$s}%")`, which would let a user-typed `%` or `_` act as a SQL wildcard
    instead of matching that literal character; `whereContainsLiteral` is the app's own existing search
    macro (`app/Providers/AppServiceProvider.php`), already used this exact way (lowercase column +
    pre-lowered term) by `ParentController`, `FeedbackController`, and others — before
    `->orderBy('sort_order')->orderBy('name')->paginate($perPage ?? 25)`, returning
    `['data' => PosMenuItemResource::collection($items->items()), 'meta' => $this->paginationMeta($items)]`
  - Write feature tests in `tests/Feature/PosMenuItemTest.php`: seed 30 menu items across varying
    `sort_order` values, assert pagination shape, default per-page, and that `sort_order` then `name`
    ordering is preserved across pages; assert `?category=snack` and `?search=rice` each filter server-side;
    assert `?search=` containing a literal `%` or `_` character matches only items whose name contains that
    literal character, not an unintended wildcard match; assert an invalid `category` value 422s; note that
    `GET /pos/menu-items` has no `role:` middleware (any authenticated staff member can call it) — a
    wrong-role-403 test does not apply here, only unauthenticated-401 does
  - **Update these existing tests in `tests/Feature/PosMenuItemTest.php`, which assert the current bare-array
    shape of `GET /api/v1/pos/menu-items` and will otherwise fail or silently mis-assert:**
    - `test_admin_can_view_menu_items` (line 65): `assertJsonStructure([['id', ...]])` → wrap as
      `['data' => [['id', ...]], 'meta' => [...]]`
    - `test_menu_items_are_branch_scoped` (line 153): `array_column($response->json(), 'id')` →
      `array_column($response->json('data'), 'id')`
    - `tests/Feature/InventoryIngredientTest.php::test_has_inventory_mapping_reflects_correct_state` (lines
      165–173, a different test file for the same route): `collect($before->json())->firstWhere('id', ...)`
      and the matching `$after` line → `collect($before->json('data'))->firstWhere('id', ...)`
  - _Requirements: 11.1, 11.2, 11.3, 13.1, 13.2, 13.3, 13.4_

- [ ] 12. (sunbites-pos) Wire pagination into the affected screens, switch the three pickers to the new
       options endpoint, and move Menu Mgmt's filters server-side
  - No shared pagination-controls component exists today (verified directly in `~/sunbites-pos`): each
    affected screen adds its own Prev/Next block matching the nearest existing in-repo example on the same
    page (e.g. the new Discrepancy Summary block should copy `LogHistorySection`'s existing one) rather than
    inventing a new pattern
  - Update the typed response interfaces and `lib/api/*.ts` service calls for: POS Inventory tab,
    Inventory Report's Stock Snapshot table, Daily Summary's Items Sold table, the inventory item history
    drawer, and the Menu Mgmt tab — each now receives `{data, meta}` instead of a bare array
  - `references-inventory-screen.tsx` needs more than a response-shape update: it currently makes **one**
    `inventoryQueries.list()` call and derives the Active Items table, the Archived Items section, and that
    section's count all from it. Split this into two separate, independently paginated queries, each with its
    own page state: one with `is_archived=0` driving the Active Items table, one with `is_archived=1` driving
    the Archived Items section and its count — paging one must not change the other's page or count
  - Add the Discrepancy Summary's own page state (`discrepancyPage`), separate from `histPage`, passed as
    `discrepancy_page` in `reportApi.inventory(...)`, with its own Prev/Next controls in
    `DiscrepancySummarySection` (currently takes only `discrepancy`/`isLoading` — needs new `meta`/`page`/
    `setPage` props)
  - Add the `status` filter control to the Inventory Report's "All Status" dropdown, now wired to the new
    server-side `status` query param (and resetting to page 1) instead of filtering client-side over
    `filteredRows` in `inventory-report-screen.tsx`
  - Switch these three full-list consumers of `/references/inventory` to the new `/references/inventory/options`
    endpoint instead of the now-paginated list endpoint, with no other change to how they build their dropdown:
    `components/pos/menu-mgmt-tab.tsx` (ingredient picker, currently `inventoryQueries.list()`),
    `app/(kitchen)/references/inventory/_components/history-section.tsx` ("Item" filter dropdown), and
    `app/(kitchen)/reports/inventory/_components/log-history-section.tsx` ("Item" filter dropdown)
  - Move `MenuMgmtTab`'s category pills and search box from client-side `.filter()` over the full fetched
    array to sending `category`/`search` query params and resetting to page 1, matching the new server-side
    filtering from Task 11
  - Write/update component tests (and MSW fixtures) for each screen to match the new `{data, meta}` response
    shape, for the three switched picker/dropdown consumers continuing to see the complete list via the
    options endpoint, and for Menu Mgmt's category/search filters now being sent as request params instead of
    applied in-memory
  - _Requirements: 4.3, 5.3, 6.3, 6.4, 7.2, 9.2, 11.2, 12.4, 12.5, 13.3, 14.3_

- [x] 13. Review all backend changes (Tasks 1–11) with the `laravel-simplifier` agent
  - Only after every backend task (1, 2, 4, 5, 6, 7, 8, 9, 10, 11) is implemented and its own tests pass
  - Run the `laravel:laravel-simplifier` agent over the full set of backend files touched by those tasks:
    `DashboardController`, `InventoryController` (+ new `options()`), `InventoryReportController`,
    `DailySummaryController`, `AnnouncementController`, `PosMenuItemController`, and every new/extended Form
    Request (`ListInventoryRequest`, `ListInventoryLogsRequest`, `ListPosMenuItemsRequest`,
    `ShowInventoryReportRequest`, `ShowDailySummaryRequest`)
  - Apply its findings, then re-run the specific tests for any file it changed (per the project's Pint rule:
    a formatting-only tool touching a file is still cause to re-run that file's tests)
  - Run `vendor/bin/sail bin pint --dirty --format agent` again after applying any simplifier changes, since
    its edits are not guaranteed to already match Pint's `laravel` preset
  - _Requirements: all_

- [x] 14. Final verification pass (backend)
  - Run `vendor/bin/sail bin pint --dirty --format agent` and include any formatting fixes
  - Run `vendor/bin/sail artisan test --compact` for every test file touched in Tasks 1, 2, 4, 5, 6, 7, 8, 9,
    10, 11, plus the existing Contract tests for the affected controllers
    (`DashboardContractTest`, `InventoryContractTest`, `InventoryReportContractTest`,
    `DailySummaryContractTest`, `AnnouncementContractTest`, `PosMenuItemContractTest`); the six whose response
    shape changed (Inventory, InventoryReport, DailySummary, Announcement, PosMenuItem — Dashboard is
    additive-only) will fail against their stale local fixtures — check with the user before regenerating any
    fixture with `CONTRACT_RECORD=1`, since the harness reserves that for a dedicated contract-freeze PR, not
    routine feature work
  - Run the full suite (`vendor/bin/sail artisan test --compact`) once to confirm no unrelated regression
  - _Requirements: all_
