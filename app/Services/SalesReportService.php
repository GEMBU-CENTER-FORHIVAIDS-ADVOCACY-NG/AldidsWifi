<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\SaleStatus;
use App\Models\ActivityLog;
use App\Models\CashShift;
use App\Models\Team;
use App\Models\Voucher;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Reports read from the unified sales ledger (sales + payments +
 * sale_items). Totals reconcile across the grouped views because
 * every view sums the same Paid-sales base.
 *
 * Money is summed in minor units and returned as decimal strings.
 */
class SalesReportService
{
    /**
     * @param  array{channel?: string|null, method?: string|null, plan_id?: int|null, cashier_id?: int|null, status?: string|null, reseller_id?: int|null}  $filters
     * @return array{gross: string, discounts: string, tax: string, fees: string, net: string, count: int, average_ticket: string}
     */
    public function summary(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters = []): array
    {
        if ($this->summariesCover($team, $from, $to) && $this->summaryFiltersCompatible($filters)) {
            $base = DB::table('daily_sales_summaries')
                ->where('team_id', $team->id)
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                ->when($filters['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v));

            $methodTotals = (clone $base)->whereNotNull('method')
                ->selectRaw('COALESCE(SUM(gross),0) as gross, COALESCE(SUM(fees),0) as fees')
                ->first();
            $channelTotals = (clone $base)->whereNull('method')->whereNull('plan_id')
                ->selectRaw('COALESCE(SUM(discounts),0) as discounts, COALESCE(SUM(tax),0) as tax, COALESCE(SUM(qty),0) as cnt')
                ->first();

            $gross = (float) ($methodTotals->gross ?? 0);
            $fees = (float) ($methodTotals->fees ?? 0);
            $count = (int) ($channelTotals->cnt ?? 0);

            return [
                'gross' => $this->money($gross),
                'discounts' => $this->money((float) ($channelTotals->discounts ?? 0)),
                'tax' => $this->money((float) ($channelTotals->tax ?? 0)),
                'fees' => $this->money($fees),
                'net' => $this->money($gross - $fees),
                'count' => $count,
                'average_ticket' => $count > 0 ? $this->money($gross / $count) : '0.00',
            ];
        }

        $query = $this->baseQuery($team, $from, $to, $filters, SaleStatus::Paid);

        $row = (clone $query)->selectRaw(
            'COUNT(*) as cnt,
             COALESCE(SUM(total), 0) as gross,
             COALESCE(SUM(discount), 0) as discounts,
             COALESCE(SUM(tax), 0) as tax'
        )->first();

        $fees = $this->feesQuery($team, $from, $to, $filters);

        $gross = (float) ($row->gross ?? 0);
        $count = (int) ($row->cnt ?? 0);

        return [
            'gross' => $this->money($gross),
            'discounts' => $this->money((float) ($row->discounts ?? 0)),
            'tax' => $this->money((float) ($row->tax ?? 0)),
            'fees' => $this->money($fees),
            'net' => $this->money($gross - $fees),
            'count' => $count,
            'average_ticket' => $count > 0 ? $this->money($gross / $count) : '0.00',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array{method: string, amount: string, fee: string, net: string, count: int}>
     */
    public function byMethod(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters = []): array
    {
        if ($this->summariesCover($team, $from, $to) && $this->summaryFiltersCompatible($filters, allowMethod: true)) {
            return DB::table('daily_sales_summaries')
                ->where('team_id', $team->id)
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                ->whereNotNull('method')
                ->when($filters['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v))
                ->when($filters['method'] ?? null, fn ($q, $v) => $q->where('method', $v))
                ->selectRaw('method, COALESCE(SUM(gross),0) as amount, COALESCE(SUM(fees),0) as fee, COALESCE(SUM(qty),0) as cnt')
                ->groupBy('method')
                ->orderByDesc('amount')
                ->get()
                ->map(fn ($row) => [
                    'method' => $row->method,
                    'amount' => $this->money((float) $row->amount),
                    'fee' => $this->money((float) $row->fee),
                    'net' => $this->money(((float) $row->amount) - ((float) $row->fee)),
                    'count' => (int) $row->cnt,
                ])
                ->all();
        }

        $query = DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('payments.team_id', $team->id)
            ->where('payments.status', PaymentStatus::Confirmed->value)
            ->where('sales.status', SaleStatus::Paid->value);

        $this->applyDate($query, 'sales.created_at', $from, $to);
        $this->applySaleFilters($query, $filters, 'sales');

        if (! empty($filters['method'] ?? null)) {
            $query->where('payments.method', $filters['method']);
        }

        return $query->selectRaw(
            'payments.method as method,
             COALESCE(SUM(payments.amount),0) as amount,
             COALESCE(SUM(payments.fee),0) as fee,
             COUNT(*) as cnt'
        )
            ->groupBy('payments.method')
            ->orderByDesc('amount')
            ->get()
            ->map(fn ($row) => [
                'method' => $row->method,
                'amount' => $this->money((float) $row->amount),
                'fee' => $this->money((float) $row->fee),
                'net' => $this->money(((float) $row->amount) - ((float) $row->fee)),
                'count' => (int) $row->cnt,
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array{plan_id: int|null, plan_name: string|null, qty: int, revenue: string}>
     */
    public function byPlan(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters = []): array
    {
        if ($this->summariesCover($team, $from, $to) && $this->summaryFiltersCompatible($filters, allowPlan: true)) {
            return DB::table('daily_sales_summaries')
                ->where('daily_sales_summaries.team_id', $team->id)
                ->whereBetween('daily_sales_summaries.date', [$from->toDateString(), $to->toDateString()])
                ->whereNotNull('plan_id')
                ->leftJoin('plans', 'plans.id', '=', 'daily_sales_summaries.plan_id')
                ->when($filters['channel'] ?? null, fn ($q, $v) => $q->where('daily_sales_summaries.channel', $v))
                ->when($filters['plan_id'] ?? null, fn ($q, $v) => $q->where('daily_sales_summaries.plan_id', $v))
                ->selectRaw('daily_sales_summaries.plan_id as plan_id, plans.name as plan_name, COALESCE(SUM(daily_sales_summaries.qty),0) as qty, COALESCE(SUM(daily_sales_summaries.gross),0) as revenue')
                ->groupBy('daily_sales_summaries.plan_id', 'plans.name')
                ->orderByDesc('revenue')
                ->get()
                ->map(fn ($row) => [
                    'plan_id' => $row->plan_id !== null ? (int) $row->plan_id : null,
                    'plan_name' => $row->plan_name,
                    'qty' => (int) $row->qty,
                    'revenue' => $this->money((float) $row->revenue),
                ])
                ->all();
        }

        $query = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->leftJoin('plans', 'plans.id', '=', 'sale_items.plan_id')
            ->where('sale_items.team_id', $team->id)
            ->where('sales.status', SaleStatus::Paid->value);

        $this->applyDate($query, 'sales.created_at', $from, $to);
        $this->applySaleFilters($query, $filters, 'sales');

        if (! empty($filters['plan_id'] ?? null)) {
            $query->where('sale_items.plan_id', $filters['plan_id']);
        }

        return $query->selectRaw(
            'sale_items.plan_id as plan_id, plans.name as plan_name,
             COALESCE(SUM(sale_items.qty),0) as qty,
             COALESCE(SUM(sale_items.line_total),0) as revenue'
        )
            ->groupBy('sale_items.plan_id', 'plans.name')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($row) => [
                'plan_id' => $row->plan_id !== null ? (int) $row->plan_id : null,
                'plan_name' => $row->plan_name,
                'qty' => (int) $row->qty,
                'revenue' => $this->money((float) $row->revenue),
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array{cashier_id: int|null, cashier_name: string|null, total: string, count: int}>
     */
    public function byCashier(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters = []): array
    {
        $query = $this->baseQuery($team, $from, $to, $filters, SaleStatus::Paid)
            ->leftJoin('users', 'users.id', '=', 'sales.cashier_id');

        return $query->selectRaw(
            'sales.cashier_id as cashier_id, users.name as cashier_name,
             COALESCE(SUM(sales.total),0) as total, COUNT(*) as cnt'
        )
            ->groupBy('sales.cashier_id', 'users.name')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'cashier_id' => $row->cashier_id !== null ? (int) $row->cashier_id : null,
                'cashier_name' => $row->cashier_name,
                'total' => $this->money((float) $row->total),
                'count' => (int) $row->cnt,
            ])
            ->all();
    }

    /**
     * Daily paid-sales totals for charting (missing days filled with 0).
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array{date: string, gross: string, count: int}>
     */
    public function dailyTotals(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters = []): array
    {
        $from ??= now()->subDays(13);
        $to ??= now();

        if ($this->summariesCover($team, $from, $to) && $this->summaryFiltersCompatible($filters)) {
            $rows = DB::table('daily_sales_summaries')
                ->where('team_id', $team->id)
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                ->whereNull('method')
                ->whereNull('plan_id')
                ->when($filters['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v))
                ->selectRaw('date as day, COALESCE(SUM(gross),0) as gross, COALESCE(SUM(qty),0) as cnt')
                ->groupBy('date')
                ->orderBy('date')
                ->get()
                ->mapWithKeys(fn ($row) => [(string) $row->day => [
                    'gross' => $this->money((float) $row->gross),
                    'count' => (int) $row->cnt,
                ]]);

            $result = [];
            $cursor = $from->copy()->startOfDay();

            while ($cursor->lte($to)) {
                $key = $cursor->toDateString();
                $result[] = [
                    'date' => $key,
                    'gross' => $rows[$key]['gross'] ?? '0.00',
                    'count' => $rows[$key]['count'] ?? 0,
                ];
                $cursor = $cursor->addDay();
            }

            return $result;
        }

        $rows = $this->baseQuery($team, $from, $to, $filters, SaleStatus::Paid)
            ->selectRaw('DATE(sales.created_at) as day, COALESCE(SUM(sales.total),0) as gross, COUNT(*) as cnt')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->day => [
                'gross' => $this->money((float) $row->gross),
                'count' => (int) $row->cnt,
            ]]);

        $result = [];
        $cursor = $from->copy()->startOfDay();

        while ($cursor->lte($to)) {
            $key = $cursor->toDateString();
            $result[] = [
                'date' => $key,
                'gross' => $rows[$key]['gross'] ?? '0.00',
                'count' => $rows[$key]['count'] ?? 0,
            ];
            $cursor = $cursor->addDay();
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array{channel: string, total: string, count: int}>
     */
    public function byChannel(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters = []): array
    {
        if ($this->summariesCover($team, $from, $to) && $this->summaryFiltersCompatible($filters)) {
            return DB::table('daily_sales_summaries')
                ->where('team_id', $team->id)
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                ->whereNull('method')
                ->whereNull('plan_id')
                ->selectRaw('channel, COALESCE(SUM(gross),0) as total, COALESCE(SUM(qty),0) as cnt')
                ->groupBy('channel')
                ->orderByDesc('total')
                ->get()
                ->map(fn ($row) => [
                    'channel' => $row->channel,
                    'total' => $this->money((float) $row->total),
                    'count' => (int) $row->cnt,
                ])
                ->all();
        }

        return $this->baseQuery($team, $from, $to, $filters, SaleStatus::Paid)
            ->selectRaw('sales.channel as channel, COALESCE(SUM(sales.total),0) as total, COUNT(*) as cnt')
            ->groupBy('sales.channel')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'channel' => $row->channel,
                'total' => $this->money((float) $row->total),
                'count' => (int) $row->cnt,
            ])
            ->all();
    }

    /**
     * Voided/refunded sales with who/why.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function voidedSales(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters = []): array
    {
        $query = DB::table('sales')
            ->leftJoin('users', 'users.id', '=', 'sales.voided_by')
            ->where('sales.team_id', $team->id)
            ->whereIn('sales.status', [SaleStatus::Void->value, SaleStatus::Refunded->value]);

        $this->applyDate($query, 'sales.created_at', $from, $to);
        $this->applySaleFilters($query, $filters, 'sales');

        return $query->select(
            'sales.receipt_no', 'sales.created_at', 'sales.status', 'sales.total',
            'sales.discount', 'users.name as voided_by_name', 'sales.voided_at', 'sales.void_reason'
        )
            ->orderByDesc('sales.created_at')
            ->limit(500)
            ->get()
            ->map(fn ($r) => [
                'receipt_no' => $r->receipt_no,
                'created_at' => $r->created_at,
                'status' => $r->status,
                'total' => $this->money((float) $r->total),
                'discount' => $this->money((float) $r->discount),
                'voided_by' => $r->voided_by_name,
                'voided_at' => $r->voided_at,
                'reason' => $r->void_reason,
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function shiftReconciliation(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters = []): array
    {
        $query = CashShift::query()
            ->where('team_id', $team->id)
            ->with('cashier')
            ->withCount(['sales as paid_sales_count' => fn ($q) => $q->where('status', SaleStatus::Paid->value)]);

        if ($from) {
            $query->where('opened_at', '>=', $from->startOfDay());
        }
        if ($to) {
            $query->where('opened_at', '<=', $to->endOfDay());
        }

        return $query->orderByDesc('opened_at')->limit(100)->get()
            ->map(fn (CashShift $s) => [
                'shift' => '#'.$s->id,
                'cashier' => $s->cashier->name ?? '—',
                'opened_at' => $s->opened_at->toDateTimeString(),
                'closed_at' => $s->closed_at?->toDateTimeString() ?? 'open',
                'opening_float' => $this->money((float) $s->opening_float),
                'expected' => $s->expected_cash !== null ? $this->money((float) $s->expected_cash) : '—',
                'counted' => $s->counted_cash !== null ? $this->money((float) $s->counted_cash) : '—',
                'variance' => $s->variance !== null ? $this->money((float) $s->variance) : '—',
                'sales_count' => (int) $s->paid_sales_count,
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function topCustomers(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, int $limit = 10): array
    {
        $query = DB::table('customers')
            ->join('sales', 'sales.customer_id', '=', 'customers.id')
            ->where('customers.team_id', $team->id)
            ->where('sales.status', SaleStatus::Paid->value);

        $this->applyDate($query, 'sales.created_at', $from, $to);

        return $query->select(
            'customers.name', 'customers.phone',
            DB::raw('COUNT(sales.id) as purchases'),
            DB::raw('COALESCE(SUM(sales.total),0) as spent')
        )
            ->groupBy('customers.id', 'customers.name', 'customers.phone')
            ->orderByDesc('spent')
            ->limit($limit)
            ->get()
            ->map(fn ($r) => [
                'name' => $r->name ?: '—',
                'phone' => $r->phone ?: '—',
                'purchases' => (int) $r->purchases,
                'spent' => $this->money((float) $r->spent),
            ])
            ->all();
    }

    /**
     * Top vouchers by synced usage (Userman download+upload / uptime).
     *
     * @return array<int, array<string, mixed>>
     */
    public function usageTop(Team $team, int $limit = 10): array
    {
        return Voucher::query()
            ->where('team_id', $team->id)
            ->where('data_used_bytes', '>', 0)
            ->with('plan')
            ->orderByDesc('data_used_bytes')
            ->limit($limit)
            ->get()
            ->map(fn (Voucher $v) => [
                'code' => $v->code,
                'plan' => $v->plan->name ?? '—',
                'status' => $v->status->value,
                'data_used' => $this->money(((float) $v->data_used_bytes) / 1048576).' MB',
                'time_used' => round(((float) $v->uptime_used_seconds) / 3600, 2).' h',
                'mac' => $v->mac_address ?? '—',
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function taxByMonth(Team $team, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        $query = DB::table('sales')
            ->where('team_id', $team->id)
            ->where('status', SaleStatus::Paid->value);

        $this->applyDate($query, 'created_at', $from, $to);

        return $query->selectRaw(
            'substr(created_at, 1, 7) as period, COUNT(*) as cnt, COALESCE(SUM(total),0) as gross, COALESCE(SUM(tax),0) as tax'
        )
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->map(fn ($r) => [
                'period' => $r->period,
                'count' => (int) $r->cnt,
                'gross' => $this->money((float) $r->gross),
                'tax' => $this->money((float) $r->tax),
                'net_excl_tax' => $this->money(((float) $r->gross) - ((float) $r->tax)),
            ])
            ->all();
    }

    /**
     * Profit = paid gross − gateway fees − expenses in range.
     *
     * @param  array<string, mixed>  $filters
     * @return array{rows: array<int, array<string, mixed>>, expenses_by_category: array<int, array<string, mixed>>}
     */
    public function profit(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters = []): array
    {
        $summary = $this->summary($team, $from, $to, $filters);

        $expenseQuery = DB::table('expenses')->where('team_id', $team->id);
        $expenseQuery->when($from, fn ($q) => $q->where('date', '>=', $from->startOfDay()->toDateTimeString()));
        $expenseQuery->when($to, fn ($q) => $q->where('date', '<=', $to->endOfDay()->toDateTimeString()));

        $expensesTotal = (float) (clone $expenseQuery)->sum('amount');
        $byCategory = (clone $expenseQuery)
            ->selectRaw('category, COALESCE(SUM(amount),0) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($r) => ['category' => $r->category, 'amount' => $this->money((float) $r->total)])
            ->all();

        $profit = ((float) $summary['gross']) - ((float) $summary['fees']) - $expensesTotal;

        return [
            'rows' => [
                ['item' => 'Gross sales', 'amount' => $summary['gross']],
                ['item' => 'Gateway fees', 'amount' => '-'.$summary['fees']],
                ['item' => 'Expenses', 'amount' => '-'.$this->money($expensesTotal)],
                ['item' => 'Profit', 'amount' => $this->money($profit)],
            ],
            'expenses_by_category' => $byCategory,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function auditRecent(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, int $limit = 50): array
    {
        $query = ActivityLog::query()
            ->withoutGlobalScope('tenant')
            ->where('team_id', $team->id)
            ->with('user');

        if ($from) {
            $query->where('created_at', '>=', $from->startOfDay());
        }
        if ($to) {
            $query->where('created_at', '<=', $to->endOfDay());
        }

        return $query->orderByDesc('created_at')->limit($limit)->get()
            ->map(fn (ActivityLog $log) => [
                'at' => $log->created_at?->toDateTimeString(),
                'action' => $log->action,
                'user' => $log->user_id ? $log->user->name : 'system',
                'subject' => $log->subject_type ? class_basename($log->subject_type).'#'.$log->subject_id : '—',
                'meta' => $log->meta ? substr((string) json_encode($log->meta), 0, 120) : '—',
            ])
            ->all();
    }

    /**
     * Long ranges (>31 days) read daily_sales_summaries when every
     * day in the range has been aggregated; otherwise raw ledger.
     */
    protected function summariesCover(Team $team, ?CarbonInterface $from, ?CarbonInterface $to): bool
    {
        if ($from === null || $to === null) {
            return false;
        }

        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;

        if ($days <= 31) {
            return false;
        }

        // Days without sales legitimately have no summary rows, so
        // coverage means the aggregation spans the whole range
        // (earliest summary on/before $from, latest on/after the
        // day before $to) rather than a row for every single day.
        $bounds = DB::table('daily_sales_summaries')
            ->where('team_id', $team->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('MIN(date) as min_date, MAX(date) as max_date')
            ->first();

        return $bounds !== null
            && $bounds->min_date !== null
            && (string) $bounds->min_date <= $from->toDateString()
            && (string) $bounds->max_date >= $to->copy()->subDay()->toDateString();
    }

    /**
     * Filters the pre-aggregated grains can honour. Cashier/reseller/
     * status are never in summaries; method/plan only where the
     * grain carries them. Anything else falls back to raw sales.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function summaryFiltersCompatible(array $filters, bool $allowMethod = false, bool $allowPlan = false): bool
    {
        if (! empty($filters['cashier_id'] ?? null) || ! empty($filters['reseller_id'] ?? null) || ! empty($filters['status'] ?? null)) {
            return false;
        }

        if (! $allowMethod && ! empty($filters['method'] ?? null)) {
            return false;
        }

        if (! $allowPlan && ! empty($filters['plan_id'] ?? null)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function feesQuery(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters): float
    {
        $query = DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('payments.team_id', $team->id)
            ->where('payments.status', PaymentStatus::Confirmed->value)
            ->where('sales.status', SaleStatus::Paid->value);

        $this->applyDate($query, 'sales.created_at', $from, $to);
        $this->applySaleFilters($query, $filters, 'sales');

        if (! empty($filters['method'] ?? null)) {
            $query->where('payments.method', $filters['method']);
        }

        return (float) $query->sum('payments.fee');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function baseQuery(Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters, SaleStatus|string $status): Builder
    {
        $query = DB::table('sales')
            ->where('sales.team_id', $team->id)
            ->where('sales.status', $status instanceof SaleStatus ? $status->value : $status);

        $this->applyDate($query, 'sales.created_at', $from, $to);
        $this->applySaleFilters($query, $filters, 'sales');

        if (($filters['method'] ?? null) !== null) {
            $query->whereExists(function ($sub) use ($filters) {
                $sub->select(DB::raw(1))
                    ->from('payments')
                    ->whereColumn('payments.sale_id', 'sales.id')
                    ->where('payments.method', $filters['method'])
                    ->where('payments.status', PaymentStatus::Confirmed->value);
            });
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function applySaleFilters(Builder $query, array $filters, string $prefix): void
    {
        if (! empty($filters['channel'] ?? null)) {
            $query->where("{$prefix}.channel", $filters['channel']);
        }
        if (! empty($filters['cashier_id'] ?? null)) {
            $query->where("{$prefix}.cashier_id", $filters['cashier_id']);
        }
        if (! empty($filters['reseller_id'] ?? null)) {
            $query->where("{$prefix}.reseller_id", $filters['reseller_id']);
        }
        if (! empty($filters['status'] ?? null)) {
            $query->where("{$prefix}.status", $filters['status']);
        }
    }

    protected function applyDate(Builder $query, string $column, ?CarbonInterface $from, ?CarbonInterface $to): void
    {
        if ($from) {
            $query->where($column, '>=', $from->startOfDay());
        }
        if ($to) {
            $query->where($column, '<=', $to->endOfDay());
        }
    }

    protected function money(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
