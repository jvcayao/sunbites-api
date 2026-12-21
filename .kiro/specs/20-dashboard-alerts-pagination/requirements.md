# Requirements Document

## Introduction

The Kitchen Dashboard's `GET /api/v1/dashboard` endpoint (`App\Http\Controllers\Kitchen\DashboardController::index`)
returns **every** matching row for `low_stock` (all inventory items at/under restock threshold) and
`credit_alerts` (all students with outstanding credit), with no limit. In a branch with a large number of
low-stock items, the frontend renders the full unbounded list inline in the "Low Stock Alerts" widget, which
balloons the whole dashboard page to an extreme height (observed: ~14,000px) and breaks normal page scrolling
for every other widget on the page.

The same defect — a controller method returning an entire branch's (or an entire item's lifetime of) rows
with no `paginate()` call — turned out not to be unique to the dashboard. A full, method-by-method read of
every controller in the app (see the Appendix) found it on seven more screens: the POS Inventory tab, the
admin Inventory management page, the Inventory Report's Stock Snapshot and Discrepancy Summary tables, the
Daily Summary's Items Sold table, a single inventory item's adjustment-history drawer, an announcement's
recipient list, and the Menu Mgmt tab. One further screen, the Billing Report, was believed to need frontend
pagination controls.

A second verification pass — reading the actual `~/sunbites-pos` frontend code these endpoints feed, not just
the backend controllers — found two more things requirements.md initially got wrong, corrected below:

- **The Billing Report already has working pagination controls.** `billing-report-screen.tsx` already renders
  `meta`-driven Prev/Next controls and resets to page 1 on every filter change. Requirement 8 needed no work on
  either side; it is kept below only as a record of what was verified, not as a task.
- **Three of these lists are not just tables — they are also fetched elsewhere as complete, unpaginated
  lookup lists** for pickers and filter dropdowns that must keep seeing every row, not just the current page:
  `/references/inventory`'s full item list feeds the ingredient-mapping picker on the Menu Mgmt tab and the
  "Item" filter dropdowns on both the per-item history drawer and the Inventory Report's Log History section;
  `/pos/menu-items`'s full list is also filtered client-side by category and search text on the same screen
  that renders it as a table. Paginating the display endpoint alone, with no other change, would silently
  break all of these. Requirements 12–14 below are the fix: a dedicated unpaginated lookup endpoint for
  inventory items, server-side category/search filtering for menu items, and an independent page parameter for
  the Inventory Report's Discrepancy Summary (which today shares one `page` parameter with its sibling Log
  History table in the same response, and would otherwise collide with it once both are paginated).

This spec is the complete, twice-verified fix for all of these gaps, not the dashboard alone.

## Requirements

### Requirement 1

**User Story:** As an admin/manager/supervisor, I want the Low Stock Alerts widget to show a small, capped
number of items, so that the dashboard page stays a normal, scrollable length no matter how much inventory is
low.

#### Acceptance Criteria

1. WHEN the dashboard is requested THEN the system SHALL return at most 10 low-stock items, ordered
   out-of-stock first, then by lowest `quantity` relative to `restock_threshold`.
2. WHEN the dashboard is requested THEN the system SHALL also return `low_stock_total_count`: the total number
   of low-stock items in the branch (not just the capped page).
3. IF the branch has zero low-stock items THEN the system SHALL return an empty `low_stock` array and
   `low_stock_total_count` of 0, with no error.
4. WHERE branch scoping applies THEN the low-stock query SHALL remain scoped to the active branch exactly as
   today.

### Requirement 2

**User Story:** As an admin/manager/supervisor, I want the Outstanding Credit Alerts widget to show a small,
capped number of items, so that a branch with many students in credit doesn't suffer the same unbounded-list
problem.

#### Acceptance Criteria

1. WHEN the dashboard is requested THEN the system SHALL return at most 10 credit alert items, ordered by
   highest `credit_balance` first.
2. WHEN the dashboard is requested THEN the system SHALL also return `credit_alerts_total_count`: the total
   number of students in the branch with `credit_balance > 0`.
3. IF the branch has zero students with outstanding credit THEN the system SHALL return an empty
   `credit_alerts` array and `credit_alerts_total_count` of 0, with no error.

### Requirement 3

**User Story:** As a staff user viewing the dashboard, I want the Low Stock and Credit Alert widgets to scroll
within their own fixed-height box, so that a long alert list never stretches the rest of the page.

#### Acceptance Criteria

1. WHEN either widget's list is rendered THEN the frontend SHALL constrain it to a fixed max-height with its
   own internal `overflow-y` scroll, independent of the rest of the dashboard layout.
2. WHEN `low_stock_total_count` (or `credit_alerts_total_count`) is greater than the number of items returned
   THEN the frontend SHALL show a "View all (N)" affordance.
3. WHEN "View all" is used for Low Stock THEN the frontend SHALL navigate to the existing Inventory management
   page.
4. WHEN "View all" is used for Credit Alerts THEN the frontend SHALL navigate to the existing Students/Credits
   page.

### Requirement 4

**User Story:** As an admin/manager/supervisor/staff user, I want the POS Inventory list (`POS → Inventory`
tab) to be paginated, so that a branch with 100+ menu-linked inventory items doesn't render as one
giant unbounded table that breaks page scrolling, the same way the dashboard alerts did.

#### Acceptance Criteria

1. WHEN `GET /api/v1/pos/inventory` is requested THEN the system SHALL return a paginated response (25 items
   per page, matching the existing convention used by `InventoryController::history` and every other list
   endpoint in the app) instead of the full unbounded collection.
2. WHEN the response is paginated THEN the system SHALL include pagination `meta` via the existing
   `Controller::paginationMeta()` helper, matching the shape every other paginated endpoint already returns.
3. WHEN the frontend renders the Inventory tab THEN it SHALL show standard pagination controls (page
   numbers / next-prev, "x–y of n") instead of rendering every row at once, consistent with how other
   paginated tables in the app already behave.
4. WHERE branch scoping and the `active()` (non-archived) item filter apply today THEN they SHALL continue to
   apply unchanged — only the response shape (paginated vs. full collection) changes.

### Requirement 5

**User Story:** As an admin/manager, I want the admin "References → Inventory" management list
(`InventoryController::indexForManagement`) to be paginated too, so the same unbounded-collection defect
doesn't resurface there once staff have more archived/historical items than fit on one page.

#### Acceptance Criteria

1. WHEN `GET /api/v1/references/inventory` is requested THEN the system SHALL return a paginated response (25
   items per page) with `meta` via `Controller::paginationMeta()`, instead of the full unbounded collection —
   mirroring Requirement 4, with no `is_archived` param passed.
2. WHEN `GET /api/v1/references/inventory` is requested with `is_archived=0` or `is_archived=1` THEN the
   system SHALL filter the paginated results to only non-archived or only archived items respectively, each
   with its own accurate `meta.total` for that filtered set — this is a new filter param, required because
   `references-inventory-screen.tsx` renders two separate sections (an always-visible "Active Items" table and
   a collapsible "Archived Items (N)" section with its own count) from what was, until Requirement 4/5, one
   unfiltered fetch; once that fetch returns only one page at a time, deriving both sections' content and
   counts by filtering the current page client-side would make the Archived count reflect only whatever
   archived rows happened to land on the currently-loaded page, not the true total.
3. WHEN the frontend renders the References → Inventory management page THEN the "Active Items" table SHALL
   be driven by its own request with `is_archived=0` and its own page state, and the "Archived Items"
   collapsible section SHALL be driven by a separate request with `is_archived=1` and its own independent
   page state — each showing the same standard pagination controls as the POS Inventory tab, paging one
   section SHALL NOT change the other's page.
4. WHERE the management list's "include archived items" behavior applies today THEN it SHALL continue to be
   available (an unfiltered request with no `is_archived` param still returns every item, as today) — only
   the default frontend usage changes to the two filtered, independently paginated requests in criterion 3.

### Requirement 6

**User Story:** As an admin/manager/supervisor, I want the Inventory Report's "Stock Snapshot" table
(`Reports → Inventory`) to be paginated, so a branch with 195+ items doesn't render as one unbounded table,
the same defect as Requirements 4 and 5.

#### Acceptance Criteria

1. WHEN `GET /api/v1/reports/inventory` is requested THEN the system SHALL return the `items` list (Stock
   Snapshot) paginated (25 per page by default, optionally overridden by a validated `per_page` param clamped
   `[1, 100]` like every other list in this spec) with `meta` via `Controller::paginationMeta()`, instead of
   the full unbounded collection — mirroring Requirements 4 and 5.
2. WHEN the response is paginated THEN the summary counts (`out_of_stock`, `below_threshold`, `over_stock`,
   `total_items`) SHALL still reflect **all** of the branch's active items, not just the current page — these
   are computed independently of the paginated slice today and SHALL continue to be.
3. WHEN the frontend renders the Stock Snapshot table THEN it SHALL show the same standard pagination controls
   as Requirements 4 and 5, separate from the already-paginated Log History table beneath it.
4. WHEN the "All Status" dropdown is set to `out`/`low`/`over` THEN the request SHALL pass a `status` query
   param and the system SHALL filter the paginated Stock Snapshot results server-side — today this dropdown
   filters client-side over the full fetched array, which breaks once only one page is fetched at a time, so
   this is a new backend filter param, not a behavior that "continues unchanged" from today. Selecting a status
   SHALL reset to page 1.
5. WHEN the same `GET /api/v1/reports/inventory` response's "Discrepancy Summary" section
   (`InventoryReportController::buildDiscrepancySection`) is built THEN it SHALL also be paginated (25 per
   page, same `meta` shape) instead of returning every item with a manual adjustment in the period unbounded —
   this is a second unbounded list on the same endpoint and page as the Stock Snapshot table above, not a
   separate screen.

### Requirement 7

**User Story:** As an admin/manager/supervisor, I want the Daily Summary's "Items Sold" table
(`Reports → Daily Summary`) to be paginated, so a busy day with many distinct menu items sold doesn't grow
into the same unbounded table as Requirements 4–6, even though today's sample day only shows 10 rows.

#### Acceptance Criteria

1. WHEN `GET /api/v1/reports/daily-summary` is requested THEN the system SHALL return `items_sold` paginated
   (25 per page) with `meta` via `Controller::paginationMeta()`, ordered by `quantity_sold` descending as today,
   instead of the full unbounded collection.
2. WHEN the frontend renders the Items Sold table THEN it SHALL show the same standard pagination controls as
   Requirements 4–6.
3. WHERE `total_orders`, `payment_breakdown`, `total_discounts`, `total_revenue`, `cashier_breakdown`, and
   `credit_collections` apply today THEN they SHALL remain unchanged — these are not reported as unbounded
   lists (payment methods and same-day cashiers are naturally small sets) and are out of scope for this
   requirement.

### Requirement 8 (verified already complete — no implementation needed)

**User Story:** As an admin/manager/supervisor, I want the Billing Report (`Reports → Billing`) table to show
pagination controls, so I can page through a full-year or "All Months" result set instead of only ever seeing
the first page.

#### Verification

`BillingReportController::index` already paginates (`per_page`, default 50) and already returns `meta` via
`Controller::paginationMeta()`. Reading `app/(kitchen)/reports/billing/_components/billing-report-screen.tsx`
in `~/sunbites-pos` confirms the frontend already renders `meta`-driven Prev/Next pagination controls
(`Page {meta.current_page} of {meta.last_page} ({meta.total} records)`) and already resets `page` to 1 in the
`onChange`/`onClick` handler of every filter (year, month pills, status, grade level, search, recorded-date
range). All three acceptance criteria that were originally written here are already true today. This
requirement needed no backend or frontend change and has no corresponding task.

### Requirement 9

**User Story:** As an admin/manager/supervisor, I want a single inventory item's adjustment history view
(the per-item "logs" drawer on the Inventory page) to be paginated, so an item that has been restocked or
adjusted hundreds of times over its lifetime doesn't render an unbounded list.

#### Acceptance Criteria

1. WHEN `GET /api/v1/references/inventory/{item}/logs` is requested THEN the system SHALL return the item's
   adjustment logs paginated (25 per page) with `meta` via `Controller::paginationMeta()` — today
   `InventoryController::logs` fetches the item's entire history with no limit, the same defect as
   Requirements 4–6 but scoped to one item over its whole lifetime rather than one branch's current snapshot.
2. WHEN the frontend renders this item's history drawer THEN it SHALL show the same standard pagination
   controls as the other requirements in this spec.

### Requirement 10

**User Story:** As an admin/manager, I want an announcement's recipient/read-receipt list to be paginated, so
an announcement sent to an entire branch or "all parents" doesn't render every recipient at once.

#### Acceptance Criteria

1. WHEN `GET /api/v1/announcements/{announcement}` is requested THEN the system SHALL return the
   `recipients` list paginated (25 per page) with `meta` via `Controller::paginationMeta()` — today
   `AnnouncementController::show` fetches every notification/recipient row for the announcement with no limit,
   which can be hundreds of rows for a branch-wide or all-parents announcement.
2. WHEN the frontend renders the announcement detail page's recipient list THEN it SHALL show the same
   standard pagination controls as the other requirements in this spec.
3. WHERE the announcement's own index list (`AnnouncementController::index`) already paginates at 15 per page
   THEN it SHALL remain unchanged — this requirement is only about the per-announcement recipient list.

### Requirement 11

**User Story:** As an admin/manager, I want the "Menu Mgmt" tab on the POS screen to be paginated, so a branch
with 150+ menu items doesn't render as one unbounded table, the same defect as the Inventory tab beside it.

#### Acceptance Criteria

1. WHEN `GET /api/v1/pos/menu-items` is requested THEN the system SHALL return a paginated response
   (25 items per page) with `meta` via `Controller::paginationMeta()`, instead of the full unbounded
   collection — today `PosMenuItemController::index` fetches every menu item in one `get()` call with no
   limit, ordered by `sort_order` then `name`.
2. WHEN the frontend renders the Menu Mgmt tab THEN it SHALL show the same standard pagination controls as
   Requirements 4–6, 9, and 10.
3. WHERE the `sort_order` then `name` ordering and the `with('inventoryItems')` eager load apply today THEN
   they SHALL continue to apply unchanged — only the response shape changes.

### Requirement 12

**User Story:** As a staff user mapping ingredients to a menu item or filtering an item's adjustment history,
I want a complete, unpaginated list of inventory items to pick from, so that paginating the main Inventory
list (Requirement 5) doesn't hide 125 of a branch's 150 items from the dropdowns that need to show all of
them.

#### Acceptance Criteria

1. WHEN Requirement 5 paginates `GET /api/v1/references/inventory` THEN the system SHALL add a new endpoint,
   `GET /api/v1/references/inventory/options`, that returns every inventory item for the active branch
   (including archived items, matching today's `indexForManagement` scope) as a plain, unpaginated array in
   the same item shape the existing endpoint returns today — this is the same data Requirement 5's endpoint
   used to return before it was paginated, kept available under a new path for consumers that need the whole
   list.
2. WHERE branch scoping applies THEN the options endpoint SHALL be scoped to the active branch exactly like
   Requirement 5.
3. WHERE the existing `role:admin|manager|supervisor` read permission applies to `/references/inventory`
   THEN it SHALL apply identically to `/references/inventory/options`.
4. WHEN the frontend's three existing full-list consumers of inventory items — the ingredient-mapping picker
   on the Menu Mgmt tab (`components/pos/menu-mgmt-tab.tsx`), the "Item" filter dropdown in the per-item
   history drawer (`app/(kitchen)/references/inventory/_components/history-section.tsx`), and the "Item"
   filter dropdown in the Inventory Report's Log History section
   (`app/(kitchen)/reports/inventory/_components/log-history-section.tsx`) — are updated THEN each SHALL call
   the new options endpoint instead of the now-paginated list endpoint, with no other change to how they
   render the dropdown.
5. WHERE the References → Inventory management table itself (`references-inventory-screen.tsx`) continues to
   call the paginated list endpoint from Requirement 5 THEN it SHALL NOT be changed to use the options
   endpoint — only the three picker/dropdown consumers in 12.4 switch.

### Requirement 13

**User Story:** As a staff user on the Menu Mgmt tab, I want the existing category and search filters to keep
working across the whole menu, not just the items on the current page, once Requirement 11 paginates the menu
items list.

#### Acceptance Criteria

1. WHEN Requirement 11 paginates `GET /api/v1/pos/menu-items` THEN the system SHALL accept an optional
   `category` query param (one of `meal`, `snack`, `drink`, `extra`) and filter the paginated results
   server-side — today `MenuMgmtTab` filters its category pills client-side over the full fetched array, which
   breaks once only one page is fetched at a time.
2. WHEN Requirement 11 paginates `GET /api/v1/pos/menu-items` THEN the system SHALL accept an optional
   `search` query param and filter paginated results server-side by case-insensitive literal-substring match
   on `name`, using the app's existing `whereContainsLiteral` query macro (`app/Providers/AppServiceProvider.php`)
   the same way `ParentController`, `FeedbackController`, and others already search free text — not a raw
   `LIKE "%...%"`, which would treat a `%` or `_` typed by the user as a wildcard instead of a literal
   character — today `MenuMgmtTab` filters its search box client-side, with the same underlying problem this
   requirement fixes by moving server-side.
3. WHEN the frontend's category pills or search box change THEN the request SHALL pass the corresponding
   `category`/`search` query param and reset to page 1, instead of filtering the already-fetched page
   in-memory.
4. WHERE the `sort_order` then `name` ordering and the `with('inventoryItems')` eager load apply today THEN
   they SHALL continue to apply unchanged, applied before the new filters and pagination.

### Requirement 14

**User Story:** As an admin/manager/supervisor viewing the Inventory Report, I want paging through the Log
History table to never change which page of the Discrepancy Summary table I'm looking at, so the two tables on
the same screen don't interfere with each other once both are paginated.

#### Acceptance Criteria

1. WHERE `GET /api/v1/reports/inventory`'s existing `page` query param already drives the Log History
   table's pagination (the `logs` key) THEN it SHALL continue to do so unchanged.
2. WHEN Requirement 6 (criterion 5) paginates the Discrepancy Summary (`discrepancy` key) in the same
   response THEN the system SHALL accept and use a separate `discrepancy_page` query param for it, distinct
   from `page` — because the frontend's `inventoryHistory()` call fetches `logs` and `discrepancy` in one
   request today, a shared `page` param would make paging one table silently change the other.
   `discrepancy_page` governs only the page **number** (no upper bound — a given period can have arbitrarily
   many pages of adjustments) and SHALL use a fixed page size of 25, matching how `logs` is already paginated
   today with no caller-configurable `per_page`; it does not need its own `discrepancy_per_page` param.
3. WHEN the frontend renders the Discrepancy Summary table THEN it SHALL track its own page state, separate
   from the Log History table's `histPage`, and show its own standard pagination controls mirroring
   `LogHistorySection`'s existing Prev/Next pattern.

## Cross-Cutting Requirements

- **Security/authorization**: unchanged — dashboard stays behind `auth:sanctum` + `admin|manager|supervisor`,
  per existing route middleware.
- **Data isolation (branch scoping)**: both capped queries must stay scoped to `app('active_branch')`, matching
  current behavior.
- **Performance**: this is the primary driver — capping the query avoids fetching/serializing hundreds of rows
  for a dashboard summary.
- **Error handling**: no new error states; zero-result branches must return cleanly (see 1.3, 2.3).
- **Observability**: N/A — no new logging needed, this is a read-only summary endpoint.

## Out of Scope

- Redesigning the full Students/Credits list page.
- Any change to the other dashboard widgets (stat cards, Today's Transactions, Top Items, Staff Roster).
- Changing the 10-item cap already in place for `recent_orders` or the 5-item cap for `top_items`.

## Appendix: Full Controller Audit

Every controller in `app/Http/Controllers/Kitchen/`, `app/Http/Controllers/Portal/`, and
`app/Http/Controllers/Public/` — all 55 files — was opened and read in full, method by method, to confirm
this spec's 11 requirements are the complete list of pagination gaps in the app, and that every other
list-returning endpoint is either already paginated or genuinely bounded by the data it represents (not just
"probably fine"). Nothing below is inferred; every verdict reflects the method's actual query and the real
upper bound on its row count.

### Kitchen controllers

| Controller / Method | Verdict | Why |
|---|---|---|
| `ActivityLogController::index` | Already paginated | `paginate(25)` + `paginationMeta()`. |
| `AnalyticsController::index` (all sub-builders) | Bounded | Every list is grouped by month-period (at most ~12 rows for a school year) or already `limit(10)`/`limit(5)`. |
| `AnnouncementController::index` | Already paginated | `paginate(15)` + `paginationMeta()`. |
| `AnnouncementController::show` | **Needs fix — Requirement 10** | `recipients` built from every `notifications` row for the announcement, no limit; can be hundreds for a branch-wide send. |
| `AuthController::login/user` (`userData()`) | Bounded | `branches` is the handful of physical branches a staff member is assigned to. |
| `BillingReportController::index` | Already fully correct — Requirement 8 verified | Backend already `paginate($perPage, default 50)` + `paginationMeta()`; frontend (`billing-report-screen.tsx`) already renders working pagination controls wired to `meta`. No fix needed on either side. |
| `BillingReportController::export` | Out of scope | Excel export — deliberately dumps the full filtered set; not a page render. |
| `BranchController::index` | Bounded | All of the organization's physical branches — a handful, not a per-student/per-order list. |
| `BranchMonthlyAmountController::index` | Bounded | Exactly one row per `SchoolMonth` enum case (10–12 fixed months). |
| `CheckoutController::store` | N/A | Single order creation, not a list. |
| `CreditController::settle/waive` | N/A | Single-student actions, not a list. |
| `CreditReportController::index` | Already paginated | `paginate($perPage, default 25)` + `paginationMeta()`. |
| `DailySummaryController::index` — `items_sold` | **Needs fix — Requirement 7** | Every distinct item name sold that day, grouped and ordered, no limit. |
| `DailySummaryController::index` — `payment_breakdown`, `cashier_breakdown`, `credit_collections` | Bounded | Grouped by payment method (≤4 values) or by cashiers who worked that one day (small). |
| `DashboardController::index` — `low_stock`, `credit_alerts` | **Needs fix — Requirements 1–2** | Every matching inventory/student row branch-wide, no limit. |
| `DashboardController::index` — `recent_orders`, `top_items`, `staff_roster` | Already bounded | `take(10)`, `limit(5)`, and the branch's own staff list (small), respectively. |
| `EnrollmentController::index` | Bounded | `branches` (org-wide, small), `grade_levels`/`school_month_defaults` (fixed config lists). |
| `FeedbackController::index` (Kitchen) | Already paginated | `paginate($perPage, default 25)` + `paginationMeta()`. |
| `InlineReloadController::store` | N/A | Single-student wallet action, not a list. |
| `InventoryController::index` (`/pos/inventory`) | **Needs fix — Requirement 4** | Every active item in the branch, no limit. |
| `InventoryController::indexForManagement` (`/references/inventory`) | **Needs fix — Requirements 5 and 12** | Every item in the branch including archived, no limit; also needs a new unpaginated `options` sibling endpoint (Requirement 12) because three frontend pickers/dropdowns depend on seeing the full list. |
| `InventoryController::logs` (per-item) | **Needs fix — Requirement 9** | Every adjustment log for one item over its entire lifetime, no limit. |
| `InventoryController::history` | Already paginated | `paginate(25)`. |
| `InventoryIngredientController::index/attach` | Bounded | A menu item's own recipe ingredients — a handful per item, never more. |
| `InventoryReportController::index` — `items` (Stock Snapshot) | **Needs fix — Requirement 6** | Every active item in the branch, no limit. |
| `InventoryReportController::index` — `logs` | Already paginated | `paginate(25)`. |
| `InventoryReportController::index` — `discrepancy` (`buildDiscrepancySection`) | **Needs fix — Requirement 6 (criterion 5) and Requirement 14** | Every distinct item with a manual adjustment in the period, no limit — a second unbounded list on the same screen; also needs its own `discrepancy_page` param (Requirement 14) since it shares one request and one `page` param with the `logs` key today. |
| `InventoryReportController::export` | Out of scope | Excel export — deliberately dumps the full filtered set. |
| `MealPlannerController::show/update/reset` (Kitchen) | Bounded | Fixed 5-day week grid. |
| `ParentController::index` | Already paginated | `paginate($perPage, default 25)` + `paginationMeta()`. |
| `ParentController::show` | Bounded | `students` is the children linked to that one parent — never more than a handful. |
| `PaymentController::index` | Bounded | One student's own monthly payment records — at most ~24 rows for a 2-year subscription span. |
| `PosMenuItemController::index` (Menu Mgmt tab) | **Needs fix — Requirements 11 and 13** | Every menu item in the branch, no limit — the same defect as the Inventory tab beside it; also needs server-side `category`/`search` filters (Requirement 13) because the same screen filters those client-side over the full list today. |
| `PreRegistrationController::index` | Already paginated | `paginate($perPage, default 15)` + `paginationMeta()`. |
| `PreRegistrationController::show` | N/A | Single record. |
| `ReminderController::eligibleParents` | Already paginated | Manual in-memory `forPage()` pagination with real `meta`. |
| `ReminderController::show` | Bounded | One parent's own subscription children — a handful. |
| `SalesReportController::index` | Already paginated | `paginate($perPage, default 25)` + `paginationMeta()`. |
| `SalesReportController::export` | Out of scope | Excel export. |
| `StaffNotificationController::index` | Already paginated | `paginate(20)` + `paginationMeta()`. |
| `StudentContactController::index` | Bounded | A student's own contacts — the app enforces a hard cap of 3 (`StoreStudentContactRequest`/controller check). |
| `StudentController::index` (Kitchen) | Already paginated | `paginate(20)`. |
| `StudentController::show` — `activity_logs` | Already bounded | `take(50)`. |
| `StudentLedgerController::index` (Kitchen) | Already paginated | Via `ResolvesStudentLedger` trait — `paginationMeta()`. |
| `StudentLookupController::lookupBySearch` | Already bounded | `limit(8)`. |
| `StudentLookupController::lookupByQr/show` | N/A | Single student. |
| `StudentReportController::index` | Already paginated | `paginate($perPage, default 25)` + `paginationMeta()`. |
| `StudentReportController::export` | Out of scope | Excel export. |
| `SubscriptionConfigController::show/update` | N/A | Single config record per branch. |
| `SubscriptionDowngradeController::preview` | Bounded | One student's own monthly payment records — same bound as `PaymentController::index`. |
| `SubscriptionReportController::index` — paginated student list | Already paginated | `paginate(20)` + `paginationMeta()`. |
| `SubscriptionReportController::index` — `historical` | Bounded | Only non-subscription students who paid in that one specific month — a small subset, not the whole branch. |
| `SystemConfigurationController::index` | Bounded | A fixed, small set of named system settings (not a growing table). |
| `TransactionController::index` | Already paginated | `paginate($perPage, default 25)` + `paginationMeta()`. |
| `UserManagementController::index` | Already paginated | `paginate(20)`. |
| `WalletController::topUp/voidTopUp` (Kitchen) | N/A | Single-student wallet actions, not a list. |
| `WalletHistoryController::index` (purchases/credit/topups, all 3 branches) | Already paginated | Each branch is its own `paginate($perPage, default 15)` + `paginationMeta()`. |
| `WalletReportController::index` | Already paginated | `paginate($perPage, default 25)` + `paginationMeta()`. |
| `WalletReportController::export` | Out of scope | Excel export. |

### Portal controllers

| Controller / Method | Verdict | Why |
|---|---|---|
| `ActivityController::index` | Already paginated | `paginate($perPage, default 20)` + `paginationMeta()`. |
| `AuthController` (Portal) | N/A | Single-parent auth actions, not a list. |
| `DashboardController::index` (Portal) — `students` | Bounded | A parent's own linked children — never more than a handful. |
| `DashboardController::index` (Portal) — `recent_orders` | Already bounded | `take(10)`. |
| `FeedbackController::index` (Portal) | Already paginated | `paginate(20)` + `paginationMeta()`. |
| `MealPlannerController::show` (Portal) | Bounded | Fixed 5-day week grid, same as the Kitchen equivalent. |
| `NotificationController::index` (Portal) | Already paginated | `paginate(20)` + `paginationMeta()`. |
| `ProfileController` | N/A | Single-parent record, not a list. |
| `SpendingSummaryController::show` — `monthly` | Bounded | Exactly `months` entries (default 6), one per calendar month. |
| `SpendingSummaryController::show` — `top_items` | Already bounded | `limit(5)`. |
| `StudentController::index` (Portal) | Bounded | A parent's own linked children — never more than a handful. |
| `StudentLedgerController::index` (Portal) | Already paginated | Via `ResolvesStudentLedger` trait — `paginationMeta()`. |
| `StudentPaymentHistoryController::index` | Bounded | One student's own monthly payment records — same bound as the Kitchen `PaymentController`. |
| `StudentPhotoController::show/store` | N/A | Single photo file, not a list. |
| `WalletController::index` (Portal) | Already paginated | `paginate($perPage, default 20)` + `paginationMeta()`. |

### Public controllers

| Controller / Method | Verdict | Why |
|---|---|---|
| `BranchController::index` (Public) | Bounded | All active branches org-wide — a handful, same as the Kitchen equivalent. |
| `KioskLookupController::lookup` — `last_orders` | Already bounded | `limit(5)`. |
| `PreRegistrationController::store` (Public) | N/A | Single-record creation, not a list. |

**Conclusion of the audit:** the 14 requirements in this document are the complete set of pagination fixes
needed across the application. No other controller method returns an unbounded, branch-wide or
lifetime-unbounded list. (Requirement 8 is listed as already complete, needing no work; Requirements 12–14
were added after a second pass that read the actual frontend consumers of these endpoints in
`~/sunbites-pos`, not just the backend controllers, and found three places where paginating the display
endpoint alone would have broken an unrelated picker, filter, or sibling table.)
