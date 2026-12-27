<?php

namespace App\Http\Controllers\Kitchen;

use App\Enums\SchoolMonth;
use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\ShowAnalyticsRequest;
use App\Models\Student;
use App\Models\SystemConfiguration;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AnalyticsController extends Controller
{
    public function index(ShowAnalyticsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $branchId = app('active_branch')->id;
        $start = Carbon::create($validated['from_year'], SchoolMonth::from($validated['from_month'])->toMonthNumber(), 1)->startOfMonth();
        $end = Carbon::create($validated['to_year'], SchoolMonth::from($validated['to_month'])->toMonthNumber(), 1)->endOfMonth();
        $periods = $this->monthPeriods($start, $end);
        $studentIds = Student::withoutBranch()->where('branch_id', $branchId)->pluck('id');

        return response()->json([
            'period' => $this->buildPeriodMeta($validated, $periods),
            'sales' => $this->buildSales($branchId, $start, $end, $periods),
            'students' => $this->buildStudents($branchId, $start, $end, $periods, $studentIds),
            'billing' => $this->buildBilling($periods, $studentIds),
            'wallet' => $this->buildWallet($start, $end, $periods, $studentIds),
            'credits' => $this->buildCredits($branchId),
            'inventory' => $this->buildInventory($branchId, $start, $end, $periods),
            'profitability' => $this->buildProfitability($branchId, $start, $end, $periods),
        ], 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    private function yearMonthExpr(string $column): string
    {
        return "DATE_FORMAT({$column}, '%Y-%m')";
    }

    private function hourExpr(string $column): string
    {
        return "HOUR({$column})";
    }

    private function jsonExtract(string $column, string $path): string
    {
        return "JSON_UNQUOTE(JSON_EXTRACT({$column}, '{$path}'))";
    }

    private function collectionRate(float $paid, float $unpaid): float
    {
        $denominator = $paid + $unpaid;

        return $denominator > 0 ? round($paid / $denominator * 100, 1) : 0.0;
    }

    /** @return array<int, array{month: string, year: int, key: string, label: string}> */
    private function monthPeriods(Carbon $start, Carbon $end): array
    {
        $periods = [];
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            $month = SchoolMonth::fromMonthNumber($cursor->month);
            if ($month !== null) {
                $periods[] = [
                    'month' => $month->value,
                    'year' => (int) $cursor->year,
                    'key' => \sprintf('%04d-%02d', $cursor->year, $cursor->month),
                    'label' => $month->label().' '.$cursor->year,
                ];
            }
            $cursor->addMonth();
        }

        return $periods;
    }

    private function buildPeriodMeta(array $validated, array $periods): array
    {
        return [
            'from_month' => $validated['from_month'],
            'from_year' => (int) $validated['from_year'],
            'to_month' => $validated['to_month'],
            'to_year' => (int) $validated['to_year'],
            'months' => array_column($periods, 'label'),
        ];
    }

    private function buildSales(int $branchId, Carbon $start, Carbon $end, array $periods): array
    {
        $kpis = $this->completedOrders($branchId, $start, $end)
            ->selectRaw('
                COALESCE(SUM(total), 0)                AS total_revenue,
                COUNT(*)                               AS total_orders,
                COALESCE(AVG(total), 0)                AS avg_order_value,
                COALESCE(SUM(discount_amount), 0)      AS total_discounts,
                COUNT(DISTINCT DATE(created_at))       AS active_days
            ')
            ->first();

        $totalRevenue = round((float) ($kpis->total_revenue ?? 0), 2);
        $totalDiscounts = round((float) ($kpis->total_discounts ?? 0), 2);
        $dayCount = max(1, (int) ($kpis->active_days ?? 1));

        $ym = $this->yearMonthExpr('created_at');

        $trendRaw = $this->completedOrders($branchId, $start, $end)
            ->selectRaw("{$ym} AS month_key, SUM(total) AS revenue, COUNT(*) AS cnt")
            ->groupBy('month_key')
            ->get()
            ->keyBy('month_key');

        $revenueTrend = array_map(fn ($p) => [
            'label' => $p['label'],
            'revenue' => round((float) ($trendRaw->get($p['key'])?->revenue ?? 0), 2),
            'orders' => (int) ($trendRaw->get($p['key'])?->cnt ?? 0),
        ], $periods);

        $methods = $this->completedOrders($branchId, $start, $end)
            ->selectRaw('payment_method AS method, COUNT(*) AS cnt, SUM(total) AS amount')
            ->groupBy('payment_method')
            ->get()
            ->map(fn ($r) => ['method' => $r->method, 'count' => (int) $r->cnt, 'amount' => round((float) $r->amount, 2)])
            ->values()
            ->toArray();

        $topItems = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.branch_id', $branchId)
            ->where('orders.status', 'completed')
            ->whereBetween('orders.created_at', [$start, $end])
            ->selectRaw('order_items.name, SUM(order_items.quantity) AS quantity')
            ->groupBy('order_items.name')
            ->orderByDesc('quantity')
            ->limit(10)
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'quantity' => (int) $r->quantity])
            ->toArray();

        $hr = $this->hourExpr('created_at');

        $hourlyRaw = $this->completedOrders($branchId, $start, $end)
            ->whereRaw("{$hr} BETWEEN 6 AND 12")
            ->selectRaw("{$hr} AS hr, COUNT(*) AS cnt")
            ->groupBy('hr')
            ->pluck('cnt', 'hr')
            ->toArray();

        $hourLabels = [6 => '6am', 7 => '7am', 8 => '8am', 9 => '9am', 10 => '10am', 11 => '11am', 12 => '12pm'];
        $peakHours = array_map(
            fn ($h, $lbl) => ['hour' => $lbl, 'avg_orders' => round((int) ($hourlyRaw[$h] ?? 0) / $dayCount, 1)],
            array_keys($hourLabels),
            $hourLabels,
        );

        return [
            'kpis' => [
                'total_revenue' => $totalRevenue,
                'total_orders' => (int) ($kpis->total_orders ?? 0),
                'avg_order_value' => round((float) ($kpis->avg_order_value ?? 0), 2),
                'total_discounts' => $totalDiscounts,
                'net_revenue' => round($totalRevenue - $totalDiscounts, 2),
            ],
            'revenue_trend' => $revenueTrend,
            'payment_methods' => $methods,
            'top_items' => $topItems,
            'peak_hours' => $peakHours,
        ];
    }

    private function completedOrders(int $branchId, Carbon $start, Carbon $end): Builder
    {
        return DB::table('orders')
            ->where('branch_id', $branchId)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$start, $end]);
    }

    private function buildStudents(int $branchId, Carbon $start, Carbon $end, array $periods, mixed $studentIds): array
    {
        $counts = Student::withoutBranch()
            ->where('branch_id', $branchId)
            ->selectRaw(
                "COUNT(*) AS total,
                SUM(CASE WHEN enrollment_status = 'enrolled' THEN 1 ELSE 0 END) AS enrolled,
                SUM(CASE WHEN student_type = 'subscription' THEN 1 ELSE 0 END) AS subscription_count,
                SUM(CASE WHEN student_type = 'non_subscription' THEN 1 ELSE 0 END) AS non_subscription_count,
                SUM(CASE WHEN created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS new_enrollments",
                [$start, $end]
            )
            ->first();

        $oldType = $this->jsonExtract('attribute_changes', '$.old.student_type');
        $newType = $this->jsonExtract('attribute_changes', '$.attributes.student_type');
        $ym = $this->yearMonthExpr('created_at');

        $switchRows = DB::table('activity_log')
            ->where('subject_type', Student::class)
            ->whereIn('subject_id', $studentIds)
            ->whereRaw("{$oldType} IS NOT NULL")
            ->whereRaw("{$newType} IS NOT NULL")
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw("
                {$ym} AS month_key,
                SUM(CASE WHEN {$oldType} = 'non_subscription' AND {$newType} = 'subscription'   THEN 1 ELSE 0 END) AS upgrades,
                SUM(CASE WHEN {$oldType} = 'subscription'     AND {$newType} = 'non_subscription' THEN 1 ELSE 0 END) AS downgrades
            ")
            ->groupBy('month_key')
            ->get()
            ->keyBy('month_key');

        $totalUpgrades = $switchRows->sum('upgrades');
        $totalDowngrades = $switchRows->sum('downgrades');

        $switchTrend = array_map(fn ($p) => [
            'label' => $p['label'],
            'upgrades' => (int) ($switchRows->get($p['key'])?->upgrades ?? 0),
            'downgrades' => (int) ($switchRows->get($p['key'])?->downgrades ?? 0),
        ], $periods);

        $byGrade = Student::withoutBranch()
            ->where('branch_id', $branchId)
            ->where('enrollment_status', 'enrolled')
            ->selectRaw('grade_level, COUNT(*) AS enrolled')
            ->groupBy('grade_level')
            ->orderBy('grade_level')
            ->get()
            ->map(fn ($r) => ['grade_level' => $r->grade_level, 'enrolled' => (int) $r->enrolled])
            ->toArray();

        return [
            'kpis' => [
                'total_students' => (int) ($counts->total ?? 0),
                'enrolled' => (int) ($counts->enrolled ?? 0),
                'subscription_count' => (int) ($counts->subscription_count ?? 0),
                'non_subscription_count' => (int) ($counts->non_subscription_count ?? 0),
                'new_enrollments' => (int) ($counts->new_enrollments ?? 0),
                'subscription_upgrades' => (int) $totalUpgrades,
                'subscription_downgrades' => (int) $totalDowngrades,
            ],
            'by_grade' => $byGrade,
            'switch_trend' => $switchTrend,
        ];
    }

    private function buildBilling(array $periods, mixed $studentIds): array
    {
        $base = DB::table('student_monthly_payments')
            ->whereIn('student_id', $studentIds)
            ->where(function ($q) use ($periods) {
                foreach ($periods as $p) {
                    $q->orWhere(fn ($sub) => $sub->where('school_month', $p['month'])->where('year', $p['year']));
                }
            });

        $kpiRaw = (clone $base)
            ->selectRaw("
                SUM(CASE WHEN status = 'paid'   THEN amount ELSE 0 END) AS paid_amount,
                SUM(CASE WHEN status = 'unpaid' THEN amount ELSE 0 END) AS unpaid_amount,
                SUM(CASE WHEN status = 'voided' THEN amount ELSE 0 END) AS void_amount,
                COUNT(DISTINCT student_id)                               AS total_subscribers
            ")
            ->first();

        $paidAmount = (float) ($kpiRaw->paid_amount ?? 0);
        $unpaidAmount = (float) ($kpiRaw->unpaid_amount ?? 0);
        $voidAmount = (float) ($kpiRaw->void_amount ?? 0);

        $discrepancyCount = (clone $base)
            ->where('status', 'unpaid')
            ->distinct()
            ->count('student_id');

        $fullyPaidSubquery = (clone $base)
            ->select('student_id')
            ->groupBy('student_id')
            ->havingRaw("SUM(CASE WHEN status != 'paid' THEN 1 ELSE 0 END) = 0");

        $fullyPaidCount = DB::query()->fromSub($fullyPaidSubquery, 'fully_paid')->count();

        $trendRaw = (clone $base)
            ->selectRaw("
                school_month, year,
                SUM(CASE WHEN status = 'paid'   THEN 1 ELSE 0 END) AS paid_count,
                SUM(CASE WHEN status = 'unpaid' THEN 1 ELSE 0 END) AS unpaid_count,
                SUM(CASE WHEN status = 'voided' THEN 1 ELSE 0 END) AS void_count,
                SUM(CASE WHEN status = 'paid'   THEN amount ELSE 0 END) AS paid_amount,
                SUM(CASE WHEN status = 'unpaid' THEN amount ELSE 0 END) AS unpaid_amount,
                SUM(CASE WHEN status = 'voided' THEN amount ELSE 0 END) AS void_amount
            ")
            ->groupBy('school_month', 'year')
            ->get()
            ->keyBy(fn ($r) => $r->school_month.'_'.$r->year);

        $monthlyTrend = array_map(function ($p) use ($trendRaw) {
            $r = $trendRaw->get($p['month'].'_'.$p['year']);
            $pa = (float) ($r?->paid_amount ?? 0);
            $ua = (float) ($r?->unpaid_amount ?? 0);

            return [
                'label' => $p['label'],
                'paid_count' => (int) ($r?->paid_count ?? 0),
                'unpaid_count' => (int) ($r?->unpaid_count ?? 0),
                'void_count' => (int) ($r?->void_count ?? 0),
                'paid_amount' => round($pa, 2),
                'unpaid_amount' => round($ua, 2),
                'void_amount' => round((float) ($r?->void_amount ?? 0), 2),
                'collection_rate' => $this->collectionRate($pa, $ua),
            ];
        }, $periods);

        $byGradeRaw = (clone $base)
            ->join('students', 'students.id', '=', 'student_monthly_payments.student_id')
            ->selectRaw("
                students.grade_level,
                SUM(CASE WHEN student_monthly_payments.status = 'paid'   THEN 1 ELSE 0 END) AS paid,
                SUM(CASE WHEN student_monthly_payments.status = 'unpaid' THEN 1 ELSE 0 END) AS unpaid,
                SUM(CASE WHEN student_monthly_payments.status = 'voided' THEN 1 ELSE 0 END) AS void
            ")
            ->groupBy('students.grade_level')
            ->orderBy('students.grade_level')
            ->get()
            ->map(fn ($r) => [
                'grade_level' => $r->grade_level,
                'paid' => (int) $r->paid,
                'unpaid' => (int) $r->unpaid,
                'void' => (int) $r->void,
            ])
            ->toArray();

        return [
            'kpis' => [
                'total_collected' => round($paidAmount, 2),
                'total_outstanding' => round($unpaidAmount, 2),
                'total_void' => round($voidAmount, 2),
                'total_subscribers' => (int) ($kpiRaw->total_subscribers ?? 0),
                'collection_rate' => $this->collectionRate($paidAmount, $unpaidAmount),
                'discrepancy_count' => $discrepancyCount,
                'fully_paid_count' => $fullyPaidCount,
            ],
            'monthly_trend' => $monthlyTrend,
            'by_grade' => $byGradeRaw,
        ];
    }

    private function buildWallet(Carbon $start, Carbon $end, array $periods, mixed $studentIds): array
    {
        $walletIds = DB::table('wallets')
            ->where('holder_type', Student::class)
            ->whereIn('holder_id', $studentIds)
            ->pluck('id');

        $transactions = DB::table('transactions')
            ->whereIn('wallet_id', $walletIds)
            ->where('confirmed', 1)
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$start, $end]);

        $kpiRaw = (clone $transactions)
            ->selectRaw("
                SUM(CASE WHEN type = 'deposit'  THEN ABS(amount) ELSE 0 END) / 100.0 AS total_credits,
                SUM(CASE WHEN type = 'withdraw' THEN ABS(amount) ELSE 0 END) / 100.0 AS total_debits
            ")
            ->first();

        $totalCredits = round((float) ($kpiRaw->total_credits ?? 0), 2);
        $totalDebits = round((float) ($kpiRaw->total_debits ?? 0), 2);

        $lowBalanceCount = DB::table('wallets')
            ->where('holder_type', Student::class)
            ->whereIn('holder_id', $studentIds)
            ->whereNull('deleted_at')
            ->whereRaw('(balance / 100.0) < 100')
            ->count();

        $ym = $this->yearMonthExpr('created_at');

        $trendRaw = (clone $transactions)
            ->selectRaw("
                {$ym} AS month_key,
                SUM(CASE WHEN type = 'deposit'  THEN ABS(amount) ELSE 0 END) / 100.0 AS credits,
                SUM(CASE WHEN type = 'withdraw' THEN ABS(amount) ELSE 0 END) / 100.0 AS debits
            ")
            ->groupBy('month_key')
            ->get()
            ->keyBy('month_key');

        $monthlyTrend = array_map(function ($p) use ($trendRaw) {
            $r = $trendRaw->get($p['key']);
            $credits = round((float) ($r?->credits ?? 0), 2);
            $debits = round((float) ($r?->debits ?? 0), 2);

            return ['label' => $p['label'], 'credits' => $credits, 'debits' => $debits, 'net' => round($credits - $debits, 2)];
        }, $periods);

        return [
            'kpis' => [
                'total_credits' => $totalCredits,
                'total_debits' => $totalDebits,
                'net_flow' => round($totalCredits - $totalDebits, 2),
                'low_balance_count' => $lowBalanceCount,
            ],
            'monthly_trend' => $monthlyTrend,
        ];
    }

    private function buildCredits(int $branchId): array
    {
        $base = Student::withoutBranch()->where('branch_id', $branchId)->where('credit_balance', '>', 0);

        $aggregates = (clone $base)->selectRaw('COUNT(*) AS cnt, COALESCE(SUM(credit_balance), 0) AS total')->first();
        $studentsOnCredit = (int) ($aggregates->cnt ?? 0);
        $totalCreditBalance = round((float) ($aggregates->total ?? 0), 2);
        $avgCredit = $studentsOnCredit > 0 ? round($totalCreditBalance / $studentsOnCredit, 2) : 0.0;
        $creditLimit = (float) SystemConfiguration::getValue('credit_limit', config('sunbites.credit_limit', 300));
        $nearLimitCount = (clone $base)->where('credit_balance', '>=', $creditLimit - 50)->count();

        $distribution = [
            ['range' => '₱1–₱100',   'count' => (clone $base)->where('credit_balance', '<=', 100)->count()],
            ['range' => '₱101–₱200', 'count' => (clone $base)->whereBetween('credit_balance', [100.01, 200])->count()],
            ['range' => '₱201–₱300', 'count' => (clone $base)->where('credit_balance', '>', 200)->count()],
        ];

        return [
            'kpis' => [
                'total_credit_balance' => $totalCreditBalance,
                'students_on_credit' => $studentsOnCredit,
                'avg_credit_per_student' => $avgCredit,
                'near_limit_count' => $nearLimitCount,
            ],
            'distribution' => $distribution,
        ];
    }

    private function buildInventory(int $branchId, Carbon $start, Carbon $end, array $periods): array
    {
        $items = DB::table('inventory_items')->where('branch_id', $branchId)->where('is_archived', 0);

        $stockCounts = (clone $items)
            ->selectRaw('
                COUNT(*) AS total,
                SUM(CASE WHEN quantity > 0 AND quantity <= restock_threshold THEN 1 ELSE 0 END) AS low,
                SUM(CASE WHEN quantity <= 0 THEN 1 ELSE 0 END) AS out_of_stock
            ')
            ->first();

        $mostRestocked = DB::table('inventory_logs')
            ->where('branch_id', $branchId)
            ->where('type', 'restock')
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('item_name_snapshot, COUNT(*) AS restock_count')
            ->groupBy('item_name_snapshot')
            ->orderByDesc('restock_count')
            ->first();

        $topConsumed = DB::table('inventory_logs')
            ->join('inventory_items', 'inventory_items.id', '=', 'inventory_logs.inventory_item_id')
            ->where('inventory_logs.branch_id', $branchId)
            ->where('inventory_logs.type', 'sale')
            ->whereBetween('inventory_logs.created_at', [$start, $end])
            ->selectRaw('inventory_items.name, inventory_items.unit, SUM(ABS(inventory_logs.quantity_change)) AS quantity')
            ->groupBy('inventory_items.id', 'inventory_items.name', 'inventory_items.unit')
            ->orderByDesc('quantity')
            ->limit(10)
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'quantity' => round((float) $r->quantity, 2), 'unit' => $r->unit])
            ->toArray();

        $ym = $this->yearMonthExpr('inventory_logs.created_at');

        $lowEventsRaw = DB::table('inventory_logs')
            ->join('inventory_items', 'inventory_items.id', '=', 'inventory_logs.inventory_item_id')
            ->where('inventory_logs.branch_id', $branchId)
            ->whereBetween('inventory_logs.created_at', [$start, $end])
            ->whereRaw('inventory_logs.stock_after > 0 AND inventory_logs.stock_after <= inventory_items.restock_threshold')
            ->selectRaw("{$ym} AS month_key, COUNT(DISTINCT inventory_logs.inventory_item_id) AS low_events")
            ->groupBy('month_key')
            ->pluck('low_events', 'month_key')
            ->toArray();

        $outEventsRaw = DB::table('inventory_logs')
            ->where('branch_id', $branchId)
            ->whereBetween('created_at', [$start, $end])
            ->where('stock_after', '<=', 0)
            ->selectRaw("{$ym} AS month_key, COUNT(DISTINCT inventory_item_id) AS out_events")
            ->groupBy('month_key')
            ->pluck('out_events', 'month_key')
            ->toArray();

        $stockEvents = array_map(fn ($p) => [
            'label' => $p['label'],
            'low_events' => (int) ($lowEventsRaw[$p['key']] ?? 0),
            'out_events' => (int) ($outEventsRaw[$p['key']] ?? 0),
        ], $periods);

        return [
            'kpis' => [
                'total_items' => (int) ($stockCounts->total ?? 0),
                'low_stock_count' => (int) ($stockCounts->low ?? 0),
                'out_of_stock_count' => (int) ($stockCounts->out_of_stock ?? 0),
                'most_restocked_item' => $mostRestocked?->item_name_snapshot,
                'most_restocked_count' => (int) ($mostRestocked?->restock_count ?? 0),
            ],
            'top_consumed' => $topConsumed,
            'stock_events' => $stockEvents,
        ];
    }

    private function buildProfitability(int $branchId, Carbon $start, Carbon $end, array $periods): array
    {
        $totalRevenue = round((float) $this->completedOrders($branchId, $start, $end)->sum('total'), 2);

        $totalCogs = round((float) DB::table('inventory_logs as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('l.branch_id', $branchId)
            ->where('l.type', 'sale')
            ->where('o.status', 'completed')
            ->whereNotNull('i.cost_per_unit')
            ->whereBetween('l.created_at', [$start, $end])
            ->sum(DB::raw('ABS(l.quantity_change) * i.cost_per_unit')), 2);

        $grossProfit = round($totalRevenue - $totalCogs, 2);
        $grossMarginPct = $totalRevenue > 0 ? round($grossProfit / $totalRevenue * 100, 1) : 0.0;

        $totalWasteCost = round((float) DB::table('inventory_logs as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
            ->where('l.branch_id', $branchId)
            ->where('l.type', 'waste')
            ->whereBetween('l.created_at', [$start, $end])
            ->sum(DB::raw('ABS(l.quantity_change) * COALESCE(i.cost_per_unit, 0)')), 2);

        $totalRestockCost = round((float) DB::table('inventory_logs as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
            ->where('l.branch_id', $branchId)
            ->where('l.type', 'restock')
            ->where('l.quantity_change', '>', 0)
            ->where('l.reason', '!=', 'Initial stock')
            ->where('l.reason', 'not like', 'Void:%')
            ->whereBetween('l.created_at', [$start, $end])
            ->sum(DB::raw('l.quantity_change * COALESCE(i.cost_per_unit, 0)')), 2);

        $corrections = round((float) DB::table('inventory_logs as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
            ->where('l.branch_id', $branchId)
            ->whereIn('l.type', ['manual', 'restock'])
            ->where('l.quantity_change', '<', 0)
            ->where('l.reason', 'not like', 'Void:%')
            ->whereBetween('l.created_at', [$start, $end])
            ->sum(DB::raw('ABS(l.quantity_change) * COALESCE(i.cost_per_unit, 0)')), 2);

        $shrinkageTotal = round($totalWasteCost + $corrections, 2);

        $itemsMissingCost = DB::table('inventory_items as i')
            ->join('inventory_logs as l', 'l.inventory_item_id', '=', 'i.id')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('i.branch_id', $branchId)
            ->where('i.is_archived', false)
            ->whereNull('i.cost_per_unit')
            ->where('l.type', 'sale')
            ->where('o.status', 'completed')
            ->whereBetween('l.created_at', [$start, $end])
            ->select('i.id', 'i.name')
            ->distinct()
            ->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name])
            ->values()
            ->toArray();

        $ym = $this->yearMonthExpr('created_at');
        $revenueByMonth = $this->completedOrders($branchId, $start, $end)
            ->selectRaw("{$ym} AS month_key, SUM(total) AS revenue")
            ->groupBy('month_key')
            ->pluck('revenue', 'month_key');

        $ymLog = $this->yearMonthExpr('l.created_at');
        $cogsByMonth = DB::table('inventory_logs as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('l.branch_id', $branchId)
            ->where('l.type', 'sale')
            ->where('o.status', 'completed')
            ->whereNotNull('i.cost_per_unit')
            ->whereBetween('l.created_at', [$start, $end])
            ->selectRaw("{$ymLog} AS month_key, SUM(ABS(l.quantity_change) * i.cost_per_unit) AS cogs")
            ->groupBy('month_key')
            ->pluck('cogs', 'month_key');

        $wasteByMonth = DB::table('inventory_logs as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
            ->where('l.branch_id', $branchId)
            ->where('l.type', 'waste')
            ->whereBetween('l.created_at', [$start, $end])
            ->selectRaw("{$ymLog} AS month_key, SUM(ABS(l.quantity_change) * COALESCE(i.cost_per_unit, 0)) AS waste_cost")
            ->groupBy('month_key')
            ->pluck('waste_cost', 'month_key');

        $restockByMonth = DB::table('inventory_logs as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
            ->where('l.branch_id', $branchId)
            ->where('l.type', 'restock')
            ->where('l.quantity_change', '>', 0)
            ->where('l.reason', '!=', 'Initial stock')
            ->where('l.reason', 'not like', 'Void:%')
            ->whereBetween('l.created_at', [$start, $end])
            ->selectRaw("{$ymLog} AS month_key, SUM(l.quantity_change * COALESCE(i.cost_per_unit, 0)) AS restock_cost")
            ->groupBy('month_key')
            ->pluck('restock_cost', 'month_key');

        $monthlyTrend = array_map(function ($p) use ($revenueByMonth, $cogsByMonth, $wasteByMonth, $restockByMonth) {
            $monthRevenue = round((float) ($revenueByMonth[$p['key']] ?? 0), 2);
            $monthCogs = round((float) ($cogsByMonth[$p['key']] ?? 0), 2);
            $monthGrossProfit = round($monthRevenue - $monthCogs, 2);
            $monthMarginPct = $monthRevenue > 0 ? round($monthGrossProfit / $monthRevenue * 100, 1) : 0.0;

            return [
                'label' => $p['label'],
                'revenue' => $monthRevenue,
                'cogs' => $monthCogs,
                'gross_profit' => $monthGrossProfit,
                'margin_pct' => $monthMarginPct,
                'waste_cost' => round((float) ($wasteByMonth[$p['key']] ?? 0), 2),
                'restock_cost' => round((float) ($restockByMonth[$p['key']] ?? 0), 2),
            ];
        }, $periods);

        $revenueByItem = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('pos_menu_items as m', 'm.id', '=', 'oi.pos_menu_item_id')
            ->where('o.branch_id', $branchId)
            ->where('o.status', 'completed')
            ->whereBetween('o.created_at', [$start, $end])
            ->selectRaw('oi.pos_menu_item_id, m.name, SUM(oi.line_total) AS revenue, SUM(oi.quantity) AS qty_sold')
            ->groupBy('oi.pos_menu_item_id', 'm.name')
            ->get();

        $costPerItem = DB::table('pos_menu_item_inventory as pmi')
            ->join('inventory_items as i', 'i.id', '=', 'pmi.inventory_item_id')
            ->whereIn('pmi.pos_menu_item_id', $revenueByItem->pluck('pos_menu_item_id'))
            ->selectRaw('pmi.pos_menu_item_id,
                SUM(pmi.quantity_used * i.cost_per_unit) AS cost_per_unit_sold,
                SUM(CASE WHEN i.cost_per_unit IS NULL THEN 1 ELSE 0 END) AS null_cost_rows')
            ->groupBy('pmi.pos_menu_item_id')
            ->get()
            ->keyBy('pos_menu_item_id');

        $marginItems = [];
        foreach ($revenueByItem as $row) {
            $costRow = $costPerItem->get($row->pos_menu_item_id);
            if ($costRow === null || (int) $costRow->null_cost_rows > 0) {
                continue;
            }

            $itemRevenue = round((float) $row->revenue, 2);
            $itemCogs = round((float) $row->qty_sold * (float) $costRow->cost_per_unit_sold, 2);
            $itemMarginPct = $itemRevenue > 0 ? round((1 - $itemCogs / $itemRevenue) * 100, 1) : 0.0;

            $marginItems[] = [
                'name' => $row->name,
                'revenue' => $itemRevenue,
                'cogs' => $itemCogs,
                'margin_pct' => $itemMarginPct,
            ];
        }

        $topMarginItems = collect($marginItems)->sortByDesc('margin_pct')->take(10)->values()->toArray();
        $lowestMarginItems = collect($marginItems)->sortBy('margin_pct')->take(10)->values()->toArray();

        return [
            'kpis' => [
                'total_revenue' => $totalRevenue,
                'total_cogs' => $totalCogs,
                'gross_profit' => $grossProfit,
                'gross_margin_pct' => $grossMarginPct,
                'total_waste_cost' => $totalWasteCost,
                'total_restock_cost' => $totalRestockCost,
                'shrinkage_total' => $shrinkageTotal,
                'items_missing_cost_count' => count($itemsMissingCost),
            ],
            'shrinkage_breakdown' => [
                'waste' => $totalWasteCost,
                'corrections' => $corrections,
            ],
            'items_missing_cost' => $itemsMissingCost,
            'monthly_trend' => $monthlyTrend,
            'top_margin_items' => $topMarginItems,
            'lowest_margin_items' => $lowestMarginItems,
        ];
    }
}
