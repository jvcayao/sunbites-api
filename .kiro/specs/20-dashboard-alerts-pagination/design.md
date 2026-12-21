# Design Document

## Overview

Ten endpoints across the Kitchen admin/POS app return an unbounded collection — every row matching a
branch-wide (or, in two cases, lifetime-wide) query, with no `paginate()` call. The fix is mechanical and
uniform: convert each one to the same `paginate()` + `Controller::paginationMeta()` pattern that already
backs the other ~25 list endpoints in this codebase (`SalesReportController`, `StudentReportController`,
`TransactionController`, etc.). No new package, no new architecture, no schema change — this is closing a gap
in an existing, well-established convention, applied to the places that were missed. One further endpoint is
genuinely new rather than a fix: Requirement 12 adds an unpaginated `options` lookup endpoint so that
paginating `/references/inventory` doesn't break three frontend pickers that depend on seeing every item.

Several things are genuinely new, not just "apply the existing pattern" — found by a second verification pass
that read the actual frontend consumers in `~/sunbites-pos`, not just the backend controllers:

1. **Requirement 1–3 (dashboard alerts)** don't get full pagination — they get a **fixed cap + total count**,
   because the dashboard is a summary view, not a list page. There is no "page 2" of the dashboard; instead,
   a "View all" link sends the user to the already-paginated Inventory or Students/Credits page.
2. **Requirement 6.4 (Inventory Report status filter)** adds a new `status` query parameter that does not
   exist today, because the filter currently runs client-side over the full array and that breaks once the
   backend only returns one page at a time.
3. **Requirement 12 (new inventory `options` endpoint)**: paginating `/references/inventory` (Requirement 5)
   would silently break three frontend pickers/dropdowns — the Menu Mgmt tab's ingredient mapping, the
   per-item history drawer's "Item" filter, and the Inventory Report's Log History "Item" filter — that all
   fetch this same endpoint today expecting the complete, unpaginated list. The fix is a new sibling endpoint
   those three keep using, not a change to how they consume data.
4. **Requirement 13 (new `category`/`search` params on `/pos/menu-items`)**: the Menu Mgmt tab filters by
   category pill and search box client-side over the full fetched array today. Paginating the endpoint
   (Requirement 11) breaks that unless the same filtering moves server-side.
5. **Requirement 14 (`discrepancy_page` param)**: the frontend fetches `logs` and `discrepancy` in one
   request (`reportApi.inventory(..., page, include_logs: true, include_discrepancy: true)`), both driven by
   one `page` param today (used only by `logs`). Paginating `discrepancy` too (Requirement 6.5) needs its own,
   separate page parameter, or paging one table would silently move the other.

Requirement 8 turned out to need no change at all — `~/sunbites-pos`'s Billing Report screen already renders
working pagination controls against the backend's existing `meta`. It is kept in requirements.md only as a
record of what was verified.

Everything else (Requirements 4, 5, 6.1–6.3, 6.5, 7, 9, 10, 11) is the same `paginate()` +
`Controller::paginationMeta()` conversion repeated at the remaining call sites.

## Architecture

No architectural change. This stays inside the existing layering: `routes/kitchen-api.php` →
`Http\Requests\Kitchen\*` (validation) → `Http\Controllers\Kitchen\*` (query + response) →
`Http\Resources\*` (shape). The only structural addition is a small number of new/extended Form Request
classes to validate `page`/`per_page` (and, for Requirement 6, `status`) query parameters — following the
exact shape every paginated list request in the app already uses (see `ListTransactionsRequest`,
`ListWalletReportRequest`, etc., all of which validate `per_page` as `['nullable', 'integer', 'min:1',
'max:100']`).

```mermaid
flowchart LR
    FE["Frontend table/list component"] -->|"GET ?page=N&per_page=25"| Route
    Route --> FormRequest["*Request::validated()"]
    FormRequest --> Controller
    Controller -->|"Model::query()->paginate($perPage)"| DB[(MySQL)]
    Controller -->|"{ data: Resource::collection(...), meta: paginationMeta($p) }"| FE
```

## Components and Interfaces

### Shared response shape (all of Requirements 4–11)

Every fixed endpoint returns the same envelope, matching the dominant convention already used by
`SalesReportController`, `TransactionController`, `CreditReportController`, and ~20 others:

```php
return response()->json([
    'data' => /* mapped items or an API Resource collection */,
    'meta' => $this->paginationMeta($paginator), // current_page, last_page, per_page, total, from, to
]);
```

`Controller::paginationMeta()` (already exists, `app/Http/Controllers/Controller.php`) is reused as-is — no
change to that helper. Two existing controllers (`StudentController::index`, `UserManagementController::index`)
use a different shape (`Resource::collection($paginator)->response()->getData(true)`, which nests
`links`/`meta` in Laravel's own default format). This spec does **not** adopt that second pattern anywhere —
`paginationMeta()` is the one being standardized on for all 11 fixes, since it is the more common of the two
existing conventions and is the one documented in the base controller.

### Requirement 1 & 2 — `DashboardController::index` (`GET /api/v1/dashboard`)

```php
$lowStock = InventoryItem::where('branch_id', $branchId)
    ->where(fn ($q) => $q->where('quantity', 0)->orWhereColumn('quantity', '<=', 'restock_threshold'));

$lowStockTotalCount = (clone $lowStock)->count();

$lowStockItems = (clone $lowStock)
    ->orderByRaw('quantity = 0 DESC') // out-of-stock first
    ->orderByRaw('quantity / NULLIF(restock_threshold, 0) ASC') // most-depleted next
    ->limit(10)
    ->get()
    ->map(/* unchanged mapping */);
```

Same shape for `credit_alerts`: `Student::where('branch_id', $branchId)->where('credit_balance', '>', 0')`,
cloned for `$creditAlertsTotalCount = (clone $q)->count()` and `$creditAlerts =
(clone $q)->orderByDesc('credit_balance')->limit(10)->get()->map(...)`.

Response gains two scalar fields, nothing is removed:

```json
{
  "low_stock": [ /* at most 10 items, same shape as today */ ],
  "low_stock_total_count": 195,
  "credit_alerts": [ /* at most 10 items, same shape as today */ ],
  "credit_alerts_total_count": 42,
  "...": "every other existing field unchanged"
}
```

This is additive — no existing field is removed or renamed — so it is not a breaking change for any
frontend code that only reads the fields it already knows about; code that assumed `low_stock` was the full
list needs to switch to reading `low_stock_total_count` for the count and treat `low_stock` as "the first 10."

### Requirement 3 — frontend widget behavior (dashboard)

Not implementable from this repo (it lives in `~/sunbites-pos`), specified here as the contract the frontend
must meet:
- The Low Stock and Credit Alert widget containers get a fixed `max-height` with `overflow-y-auto`, so a
  10-row list cannot be taller than the box, and the box never stretches the page.
- Below the list, when `*_total_count > <returned array length>`, render "View all ({{ total_count }})" linking
  to `/inventory` (Low Stock) or the existing Students/Credits screen (Credit Alerts) — both already exist and
  do not need new routes.

### Requirement 4 — `InventoryController::index` (`GET /api/v1/pos/inventory`)

```php
public function index(ListInventoryRequest $request): JsonResponse
{
    $perPage = $request->validated('per_page') ?? 25;

    $items = InventoryItem::active()
        ->with('menuItems')
        ->orderBy('name')
        ->paginate($perPage);

    return response()->json([
        'data' => InventoryItemResource::collection($items->items()),
        'meta' => $this->paginationMeta($items),
    ]);
}
```

New `App\Http\Requests\Kitchen\ListInventoryRequest` (`authorize()` returns `true`, matching every other list
request; `rules()`: `per_page => ['nullable', 'integer', 'min:1', 'max:100']`).

### Requirement 5 — `InventoryController::indexForManagement` (`GET /api/v1/references/inventory`)

Same pagination pattern as Requirement 4, plus an `is_archived` filter — found during frontend verification
that `references-inventory-screen.tsx` derives an "Active Items" table, an "Archived Items (N)" section, and
that section's count all from one fetch, which breaks once only one page is returned at a time (see
Requirement 5 criteria 2–4):

```php
public function indexForManagement(ListInventoryRequest $request): JsonResponse
{
    $validated = $request->validated();

    $items = InventoryItem::query()
        ->with('menuItems')
        ->when(isset($validated['is_archived']), fn ($q) => $q->where('is_archived', $validated['is_archived']))
        ->orderBy('name')
        ->paginate($validated['per_page'] ?? 25);

    return response()->json([
        'data' => InventoryItemResource::collection($items->items()),
        'meta' => $this->paginationMeta($items),
    ]);
}
```

`ListInventoryRequest::rules()` gains `'is_archived' => ['nullable', 'boolean']` (used by both Requirement 4
and 5's request class, but Requirement 4's `index()` ignores it — that route is always active-only via
`InventoryItem::active()`, unaffected). `isset($validated['is_archived'])` — not `array_key_exists()` — is
deliberate: it matches the project's own existing pattern for this exact kind of three-state (true/false/
absent) boolean filter, `FeedbackController::index`'s `is_read`
(`if (isset($validated['is_read'])) { $query->where('is_read', $validated['is_read']); }`), checked directly
rather than assumed. The raw, uncast `$validated['is_archived']` value (a query-string `"0"`/`"1"`, not a PHP
bool) passed straight into `where()` is also the same pattern that controller already uses in production —
MySQL compares it against the `is_archived` column correctly without an explicit cast. No `is_archived`
param: unfiltered, every item (today's behavior,
preserved per criterion 4). `is_archived=0`: only non-archived — this is what the Active Items table now
requests. `is_archived=1`: only archived — this is what the Archived Items section now requests, as its own
independently-paginated query with its own page state and `meta.total` (see Integration Points).

### Requirement 12 — new `InventoryController::options` (`GET /api/v1/references/inventory/options`)

```php
public function options(): JsonResponse
{
    $items = InventoryItem::query()->orderBy('name')->get();

    return response()->json([
        'data' => InventoryItemResource::collection($items),
    ]);
}
```

Same scope as `indexForManagement` today (includes archived items, branch-scoped via `HasBranch`), same
`role:admin|manager|supervisor` middleware, no `per_page`/`page` — deliberately unpaginated, since its only
purpose is to feed the three full-list pickers in Requirement 12.4. Checked `routes/kitchen-api.php` directly:
there is no existing GET route using a bare `{item}` wildcard under `/references/inventory/`, only `PUT`,
`DELETE`, `PATCH .../archive`, `PATCH .../unarchive`, and the two-segment `GET .../{item}/logs` — so a new
literal `GET /references/inventory/options` route cannot actually collide with any of them regardless of
registration order (Laravel matches by HTTP method first). Register it next to `/references/inventory/history`
anyway, for the same readability reason that route's own comment gives
(`// NOTE: /history must be defined before /{item} to avoid route conflict`) — grouping the literal,
non-wildcard sub-paths together, not because of an actual routing bug here.

### Requirement 6 — `InventoryReportController::index` (`GET /api/v1/reports/inventory`)

Three independent fixes on the same method:

**6.1–6.3 (Stock Snapshot pagination):**

```php
$itemsQuery = InventoryItem::active()->where('branch_id', $branchId)->orderBy('name');

// Summary counts computed from the UNFILTERED, UNPAGINATED set — see 6.2 below.
$outOfStock = (clone $itemsQuery)->where('quantity', 0)->count();
$belowThreshold = (clone $itemsQuery)->where('quantity', '>', 0)->whereColumn('quantity', '<=', 'restock_threshold')->count();
$overStock = (clone $itemsQuery)->whereNotNull('overstock_threshold')->whereColumn('quantity', '>', 'overstock_threshold')->count();
$totalItems = (clone $itemsQuery)->count();

$items = $itemsQuery
    ->when($validated['status'] ?? null, fn ($q, $status) => match ($status) {
        'out' => $q->where('quantity', 0),
        'low' => $q->where('quantity', '>', 0)->whereColumn('quantity', '<=', 'restock_threshold'),
        'over' => $q->whereNotNull('overstock_threshold')->whereColumn('quantity', '>', 'overstock_threshold'),
        default => $q,
    })
    ->paginate($validated['per_page'] ?? 25);
```

(The current implementation computes `$outOfStock`/`$belowThreshold`/`$overStock` with `$items->filter()` on
an in-memory collection; moving these to `count()` queries is required once `$items` is paginated, since the
in-memory collection would otherwise only reflect one page.)

**6.4 (new `status` filter, plus the `per_page` rule 6.1–6.3 needs):** `ShowInventoryReportRequest::rules()`,
which today only validates `from`/`to`/`type`/`item_id`, gains two entries:
`'status' => ['nullable', Rule::in(['out', 'low', 'over'])]` and
`'per_page' => ['nullable', 'integer', 'min:1', 'max:100']` — without the second rule,
`$validated['per_page']` in the 6.1–6.3 code above would silently be unvalidated and unclamped, since
`FormRequest::validated()` only returns keys that have a rule.

**6.5 (Discrepancy Summary pagination) + Requirement 14 (independent page param):** `buildDiscrepancySection()`
currently ends with `->get()->sortByDesc(fn ($row) => abs((float) $row->net_change))->values()->map(...)->all()`
— the "largest absolute change first" ordering happens in PHP, after fetching every row. Paginating at the
database level means that sort has to move into the query itself, or only the current page's rows would be
sorted relative to each other while the ordering across pages was undefined:

```php
$discrepancy = $query
    ->orderByRaw('ABS(net_change) DESC') // was the in-PHP sortByDesc(abs(net_change)) above
    ->paginate(25, ['*'], 'discrepancy_page')
    ->through(fn ($row) => [
        'inventory_item_id' => $row->inventory_item_id,
        'item_name' => $row->item_name_snapshot,
        'adjustment_count' => (int) $row->adjustment_count,
        'net_change' => (float) $row->net_change,
        'last_adjusted_at' => $row->last_adjusted_at,
    ]);
```

`ORDER BY ABS(net_change) DESC` is valid here because MySQL allows `ORDER BY` to reference a `SELECT`-list
alias (`net_change` is already aliased via `DB::raw('SUM(inventory_logs.quantity_change) as net_change')`),
the same way `ORDER BY quantity` already works elsewhere in this codebase without repeating the expression.
`buildDiscrepancySection()`'s return type changes from `array` to the paginator itself (or its `{data, meta}`
shape built inline), since the caller now needs `meta`, not a plain mapped array. No `discrepancy_per_page`
is introduced — like `logs`, this uses a fixed page size of 25 with only the page **number** configurable via
Laravel's `paginate($perPage, $columns, $pageName)` signature, which reads `discrepancy_page` from the request
automatically with no manual parsing needed; `page` keeps meaning only "the `logs` page," unchanged:

```json
{
  "summary": { "...": "unchanged, computed from the full set" },
  "items": { "data": [...], "meta": {...} },
  "logs": { "data": [...], "meta": {...} },
  "discrepancy": { "data": [...], "meta": {...} }
}
```

This is a breaking shape change for `items` and `discrepancy` (from a bare array to `{data, meta}`) — called
out explicitly under Migration & Rollout below.

### Requirement 7 — `DailySummaryController::index` (`GET /api/v1/reports/daily-summary`)

```php
$itemsSold = Order::withoutBranch()
    ->join('order_items', 'order_items.order_id', '=', 'orders.id')
    ->where('orders.branch_id', $branchId)
    ->where('orders.status', OrderStatus::Completed)
    ->whereDate('orders.created_at', $date)
    ->selectRaw('order_items.name, SUM(order_items.quantity) as quantity')
    ->groupBy('order_items.name')
    ->orderByDesc('quantity')
    ->paginate($validated['per_page'] ?? 25);

// response: 'items_sold' => ['data' => ..., 'meta' => $this->paginationMeta($itemsSold)]
```

`ShowDailySummaryRequest` gains `'per_page' => ['nullable', 'integer', 'min:1', 'max:100']`.

### Requirement 8 — Billing Report (verified already complete, no change)

No backend change, and no frontend change either. `BillingReportController::index` already returns
`{data, meta, summary}` correctly, and `billing-report-screen.tsx` already wires `meta.current_page`/
`meta.last_page` into working Prev/Next pagination controls that reset to page 1 on every filter change.
Nothing to implement.

### Requirement 9 — `InventoryController::logs` (`GET /api/v1/references/inventory/{item}/logs`)

```php
public function logs(ListInventoryLogsRequest $request, InventoryItem $item): JsonResponse
{
    $logs = $item->logs()
        ->with('adjustedBy:id,first_name,last_name')
        ->latest('created_at')
        ->paginate($request->validated('per_page') ?? 25);

    return response()->json([
        'data' => InventoryLogResource::collection($logs->items()),
        'meta' => $this->paginationMeta($logs),
    ]);
}
```

New `App\Http\Requests\Kitchen\ListInventoryLogsRequest` (same `per_page` rule as Requirement 4's request;
kept separate because it validates a different route and has no other filters today).

### Requirement 10 — `AnnouncementController::show` (`GET /api/v1/announcements/{announcement}`)

```php
$notifications = DB::table('notifications')
    ->whereRaw("JSON_EXTRACT(data, '$.announcement_id') = ?", [$announcement->id])
    ->paginate($perPage);

$notifiables = $model::whereIn('id', collect($notifications->items())->pluck('notifiable_id'))
    ->get()->keyBy('id');

$recipients = collect($notifications->items())->map(/* unchanged mapping */);

// response: 'data' => [...existing top-level fields..., 'recipients' => ['data' => $recipients, 'meta' => $this->paginationMeta($notifications)]]
```

`per_page` becomes a new query parameter on this route; no existing Form Request guards it today (the method
takes a plain route-model-bound `Announcement`), so a minimal inline validation (`$request->integer('per_page', 25)`
clamped to `[1, 100]`) is enough — this route has no other input to validate, so a full Form Request class
would be boilerplate for one optional integer.

### Requirement 11 — `PosMenuItemController::index` (`GET /api/v1/pos/menu-items`)

```php
public function index(ListPosMenuItemsRequest $request): JsonResponse
{
    $items = PosMenuItem::with('inventoryItems')
        ->orderBy('sort_order')
        ->orderBy('name')
        ->paginate($request->validated('per_page') ?? 25);

    return response()->json([
        'data' => PosMenuItemResource::collection($items->items()),
        'meta' => $this->paginationMeta($items),
    ]);
}
```

New `App\Http\Requests\Kitchen\ListPosMenuItemsRequest` (same shape as the other new per-page-only requests),
extended for Requirement 13 below instead of a second request class.

### Requirement 13 — `category`/`search` filters on `PosMenuItemController::index`

```php
public function index(ListPosMenuItemsRequest $request): JsonResponse
{
    $validated = $request->validated();

    $items = PosMenuItem::with('inventoryItems')
        ->when($validated['category'] ?? null, fn ($q, $category) => $q->where('category', $category))
        ->when($validated['search'] ?? null, fn ($q, $search) => $q->whereContainsLiteral('lower(name)', mb_strtolower($search)))
        ->orderBy('sort_order')
        ->orderBy('name')
        ->paginate($validated['per_page'] ?? 25);

    return response()->json([
        'data' => PosMenuItemResource::collection($items->items()),
        'meta' => $this->paginationMeta($items),
    ]);
}
```

`ListPosMenuItemsRequest::rules()` gains `'category' => ['nullable', Rule::enum(MenuCategory::class)]` and
`'search' => ['nullable', 'string', 'max:255']`, alongside the existing `per_page` rule. `category` is cast
to the `App\Enums\MenuCategory` backed enum on the `PosMenuItem` model, and `Rule::enum()` — not a hardcoded
`Rule::in(['meal', 'snack', 'drink', 'extra'])` list — is the project's own existing convention for validating
it: `SavePosMenuItemRequest::rules()` already validates the same column with
`'category' => ['required', Rule::enum(MenuCategory::class)]`. Using `Rule::enum()` here also means this
validation can't drift from the model's cast if `MenuCategory`'s cases ever change.

`whereContainsLiteral()` (not a raw `LIKE "%...%"`) is the app's own existing search macro, registered in
`AppServiceProvider::registerSearchMacros()` and already used this exact way by `ParentController`,
`FeedbackController`, `ActivityLogController`, `CreditReportController`, `SubscriptionReportController`,
`StudentReportController`, and `UserManagementController`: it escapes `%`, `_`, and `!` in the search term
(`ESCAPE '!'`) so a user typing `%` or `_` searches for that literal character instead of it being
interpreted as a SQL wildcard, and the established convention wraps the column in `lower(...)` with the
search term pre-lowered via `mb_strtolower()` for collation-independent case-insensitive matching — a plain
`->where('name', 'like', "%{$search}%")` would be a real behavioral deviation from how every other free-text
search in this app already works, not just a style choice.

## Integration Points

- **Consumer:** `~/sunbites-pos` (Next.js). Every endpoint above is called from `lib/api/*.ts` service
  modules and rendered by a Client Component table under `app/(kitchen)/.../_components/`. This spec changes
  those endpoints' response shape; the frontend's typed response interfaces and table components must be
  updated in the same release (see Migration & Rollout).
- **No shared pagination-controls component exists today — verified, not assumed.** Checked
  `~/sunbites-pos` directly: `app/(kitchen)/students/_components/pagination.tsx` is a page-numbered component,
  but it is used only by the Students screen; Billing Report and the Inventory Report's Log History section
  each hand-roll their own, slightly different, inline Prev/Next block. Each affected screen in this spec adds
  its own Prev/Next block matching the style of the nearest existing example on the same page (e.g. the new
  Discrepancy Summary pagination should copy `LogHistorySection`'s existing block, since they sit on the same
  screen) rather than inventing a fourth pattern or forcing a consolidation this spec doesn't otherwise need.
- **Three endpoints are also consumed as complete, unpaginated lookup lists — verified, not assumed.**
  `/references/inventory`'s full array is re-fetched by `components/pos/menu-mgmt-tab.tsx` (ingredient
  picker), `app/(kitchen)/references/inventory/_components/history-section.tsx` (item filter dropdown), and
  `app/(kitchen)/reports/inventory/_components/log-history-section.tsx` (item filter dropdown; the fetch
  itself lives in the parent `inventory-report-screen.tsx` — `log-history-section.tsx` only receives
  `inventoryItems` as a prop). All three must switch to the new Requirement 12 `options` endpoint in the same
  release that Requirement 5 ships, or their dropdowns silently shrink to one page's worth of items.
- **`references-inventory-screen.tsx` needs three queries after Requirement 5, not one — verified, not
  assumed.** Today it makes one `inventoryQueries.list()` call and derives the Active Items table, the
  Archived Items section + its count, and (indirectly, via the `activeItems` it passes down) the History
  tab's item picker, all from that single fetch. After Requirement 5 it needs: (1) a paginated fetch with
  `is_archived=0` for the Active Items table, with its own page state; (2) a **separate** paginated fetch with
  `is_archived=1` for the Archived Items section, with its own independent page state, so paging one never
  moves the other; (3) the new Requirement 12 `options` endpoint (unpaginated, full list) for the History
  tab's item picker, same as the other two picker consumers above.
- **No new external services, no new Composer packages** — `Controller::paginationMeta()`, Eloquent's
  `paginate()`, and existing Form Request/Resource classes are the complete toolset.

## Data Models

No migrations, no schema changes. Every requirement reads existing columns on `inventory_items`,
`inventory_logs`, `students`, `pos_menu_items`, `order_items`/`orders`, and the `notifications` table. The
only "new data" is computed response fields (`low_stock_total_count`, `credit_alerts_total_count`) and the
query-string shape (`page`, `per_page`, `status` for Requirement 6, `is_archived` for Requirement 5,
`category`/`search` for Requirement 13, and `discrepancy_page` for Requirement 14), none of which are
persisted.

## Security Considerations

- **Authorization unchanged, verified per-route rather than assumed as one blanket rule.** Checked
  `routes/kitchen-api.php` directly rather than generalizing: `/pos/inventory`, `/references/inventory`,
  `/references/inventory/options` (new), `/references/inventory/{item}/logs`, `/reports/inventory`, and
  `/announcements/{announcement}` are all `role:admin|manager|supervisor`. `/reports/daily-summary` is
  `role:admin|manager` — no supervisor. `GET /pos/menu-items` has **no role middleware at all** — the route
  comment says "GET available to all staff" — so Requirement 11/13 add pagination and filters to an endpoint
  any authenticated staff member can call, not just admin/manager/supervisor. No endpoint in this spec moves
  to a different role gate than the one it already has today; see Testing Strategy for why this matters for
  the planned 401/403 regression tests.
- **Branch scoping unchanged.** Every query already scopes to `app('active_branch')` (directly, or via
  `InventoryItem`'s `HasBranch`/`BranchScope`); pagination doesn't touch the `WHERE branch_id = ...` clause,
  it only adds `LIMIT`/`OFFSET`. Requirement 9 (`InventoryController::logs`) is scoped by the route-bound
  `InventoryItem`, which is itself branch-scoped by `BranchScope` — an id for another branch's item 404s
  before the logs query runs, same as today.
- **No new PII exposure.** Requirement 10 paginates a list that was already being returned in full; fewer
  rows per response, not new fields.
- **Input validation.** Every new/extended `per_page` parameter is clamped `['integer', 'min:1', 'max:100']`
  to prevent a client from requesting an effectively-unbounded page **size** and recreating the original
  performance problem through the back door. Requirement 6's new `status` parameter is a strict enum
  (`Rule::in(['out', 'low', 'over'])`), not a free-text filter. Requirement 13's new `category` parameter uses
  `Rule::enum(MenuCategory::class)`, matching the project's existing convention for the same column; its new
  `search` parameter uses the app's existing `whereContainsLiteral` macro on `name` (escapes `%`/`_`/`!` so a
  user-typed wildcard character is matched literally, not interpreted as SQL — the same macro
  `ParentController`/`FeedbackController`/others already use for free-text search), not a raw
  `LIKE "%...%"`. Requirement 5's new `is_archived`
  parameter is `['nullable', 'boolean']`. Requirement 14's `discrepancy_page` is a page **number**, not a page
  size — it has no upper-bound clamp (a long enough adjustment history legitimately has many pages), and
  Laravel's own `paginate()` already validates it's resolvable to a positive integer, falling back to page 1
  otherwise, the same as the existing unvalidated `page` param every other paginated endpoint in the app
  already relies on.
- **Requirement 12's new `options` endpoint deliberately stays unpaginated**, which looks like reintroducing
  the exact defect this spec fixes elsewhere — but `InventoryItem` rows are a bounded branch catalog (tens to
  a few hundred rows, added rarely), not an unbounded or growing-over-time collection like logs or orders, so
  returning the full set here is a deliberate, scoped exception for picker/dropdown consumers, not an
  oversight. It keeps the same `role:admin|manager|supervisor` gate and branch scope as every other inventory
  read in this spec.

## Migration & Rollout

- **No database migration.** This is a response-shape and query change only.
- **Breaking response-shape changes — must deploy backend and frontend together:**
  - Requirement 4 & 5: `InventoryItemResource::collection(...)` (a bare JSON array) becomes
    `{data: [...], meta: {...}}`. Requirement 5 additionally changes how the frontend must call the endpoint
    (two separate `is_archived`-filtered requests instead of one unfiltered fetch) — this is a frontend
    behavior change layered on top of the response-shape change, not a second shape change.
  - Requirement 6: `items` and the `discrepancy` section change from bare arrays to `{data, meta}`; `logs`
    keeps its existing already-paginated shape.
  - Requirement 7: `items_sold` becomes `{data, meta}` instead of a bare array.
  - Requirement 9: `logs()`'s response becomes `{data, meta}` instead of a bare `InventoryLogResource::collection`.
  - Requirement 10: `recipients` nests under `{data, meta}` instead of being a bare array.
  - Requirement 11: same as 4/5.
  - Requirement 6.5/14: `discrepancy` changes from a bare array to `{data, meta}`, keyed to a new
    `discrepancy_page` param.
  - Requirement 1–3 are **additive only** (new fields, nothing removed/renamed) and are safe to deploy
    independently if needed.
  - Requirement 12 is **additive only** (a brand-new route); it can ship ahead of or alongside Requirement 5,
    but the three frontend consumers switching to it must land no later than Requirement 5's breaking change,
    or they'd be reading a now-paginated `/references/inventory` as if it were still a bare array.
  - Requirement 13 adds optional `category`/`search` params to the same response-shape change already
    required by Requirement 11 — no separate rollout step.
- **Rollout order:** merge and deploy the `sunbites-api` changes and the corresponding `sunbites-pos` changes
  in the same release window. A frontend still expecting a bare array would render `undefined`/break on the
  new `{data, meta}` shape for Requirements 4–7 and 9–11; there is no versioned API, so there is no way to
  run old-frontend-against-new-backend safely for those requirements. (Requirements 1–3 and 12 have no such
  constraint since they're additive; Requirement 8 needs no deploy at all.)
- **Rollback plan:** each requirement is an independent, small controller change; reverting any one commit
  restores the previous bare-array/unbounded response for that single endpoint without affecting the others.

## Error Handling

- **Out-of-range `page`:** Laravel's `paginate()` returns an empty `data` array with `meta.current_page` set
  to the requested page and `meta.total` reflecting the real total — no error, consistent with how every
  existing paginated endpoint in the app already behaves (e.g. `TransactionController`).
- **Invalid `per_page`/`status`:** the Form Request returns the app's standard 422
  `{"message":"Validation failed.","errors":{...}}` (per `tech.md`'s documented exception rendering) —
  identical to every other validated endpoint.
- **Zero-result branch (Requirements 1–2):** returns `[]` and `0` for the count fields, not an error — this
  is the existing behavior for an empty collection today, unchanged by capping it.
- **Requirement 9/10 route-model binding:** an `InventoryItem`/`Announcement` id outside the active branch (or
  nonexistent) continues to 404 before the paginated sub-query ever runs — no new failure mode.

## Testing Strategy

Each requirement gets Feature tests in its existing test file/class under `tests/Feature/Kitchen/` (per the
project's existing per-controller test organization), not a new top-level test file:

- **Pagination shape:** request with `?per_page=2` against a branch seeded with 5+ matching rows; assert
  `meta.last_page === 3`, `meta.total === 5`, and `count($response['data']) === 2`.
- **Default per_page:** request with no `per_page`; assert the documented default (25, or 10 for
  Requirements 1–2) is applied.
- **Branch isolation:** seed a second branch with its own rows; assert they never appear regardless of page.
- **Requirement 1–2 specific:** seed 15 low-stock items and 15 credit-balance students; assert exactly 10
  come back plus the correct `*_total_count`; seed zero of each and assert `[]`/`0` with a 200, not an error.
- **Requirement 5 specific:** assert `?is_archived=0` and `?is_archived=1` each return only matching items
  with an accurate `meta.total` for that filter, and that an unfiltered request still returns both (today's
  behavior, preserved); assert paginating the `is_archived=0` request never changes the count or content of
  an `is_archived=1` request for the same branch, and vice versa.
- **Requirement 6 specific:** assert `summary.out_of_stock` (etc.) still counts all matching items when
  `items` itself only returns page 1; assert `?status=out` filters `items.data` server-side and that an
  invalid `status` value 422s; assert an unvalidated `?per_page=99999` is rejected 422, not silently applied
  (the gap this task exists to close — see Security Considerations).
- **Requirement 6.5/14 specific:** assert `discrepancy` is `{data, meta}` and that paging it via
  `discrepancy_page` does not change `logs`' `meta.current_page` (and vice versa via `page`) — the exact
  collision Requirement 14 exists to prevent.
- **Requirement 8:** no new backend test needed (no backend or frontend change); confirm the existing
  `BillingReportController` Feature test still passes unmodified.
- **Requirement 12 specific:** assert `/references/inventory/options` returns a bare, unpaginated array
  including archived items, scoped to the active branch, under the same role gate as `/references/inventory`.
- **Requirement 13 specific:** assert `?category=snack` and `?search=rice` each filter `PosMenuItem::index`'s
  paginated results server-side, and that an invalid `category` value 422s.
- **Role/auth regression:** for each changed route, one unauthenticated-401 test always applies. A
  wrong-role-403 test applies to every route in this spec **except** `GET /pos/menu-items`
  (Requirements 11/13), which has no `role:` middleware at all — any authenticated staff member gets 200, so
  there is no "wrong role" to test there, only "no auth." For `GET /reports/daily-summary` (Requirement 7),
  the 403 test must use a `supervisor` user, not just any non-admin/manager role, since that route's gate is
  `admin|manager` specifically (no supervisor) — a test that only tries a `staff`-role user would pass without
  actually proving the narrower gate. Reuse the existing Contract test pattern
  (`tests/Feature/Contract/Kitchen/`) if the route is already covered there — a shape change must not silently
  break `RouteCoverageTest` or `RoleAuthorizationMatrixTest`.
