<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\SaleStatus;
use App\Models\DailySalesSummary;
use App\Models\Team;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds one day's pre-aggregated rows for a tenant from the raw
 * ledger, in three grains that long-range reports can read without
 * scanning sales:
 *  - channel grain (method null, plan null): gross/discounts/tax/qty
 *    straight from sales (summary totals);
 *  - method grain (plan null): gross/fees/qty from confirmed
 *    payments (byMethod);
 *  - plan grain (channel + plan_id): qty/revenue from sale_items
 *    (byPlan).
 * Reports use raw sales for drill-down and short ranges; summaries
 * serve long ranges when coverage is complete.
 */
class DailySalesSummaryService
{
    public function rebuild(Team $team, ?CarbonInterface $date = null): int
    {
        $day = ($date ?? now())->toDateString();

        return DB::transaction(function () use ($team, $day) {
            DailySalesSummary::query()
                ->withoutGlobalScope('tenant')
                ->where('team_id', $team->id)
                ->whereDate('date', $day)
                ->delete();

            $created = 0;

            // Channel grain (from sales).
            $channelRows = DB::table('sales')
                ->where('team_id', $team->id)
                ->where('status', SaleStatus::Paid->value)
                ->whereDate('created_at', $day)
                ->selectRaw(
                    'channel as channel,
                     COALESCE(SUM(total),0) as gross,
                     COALESCE(SUM(discount),0) as discounts,
                     COALESCE(SUM(tax),0) as tax,
                     COUNT(*) as qty'
                )
                ->groupBy('channel')
                ->get();

            foreach ($channelRows as $row) {
                DailySalesSummary::create([
                    'team_id' => $team->id,
                    'date' => $day,
                    'channel' => $row->channel,
                    'method' => null,
                    'plan_id' => null,
                    'qty' => (int) $row->qty,
                    'gross' => $row->gross,
                    'discounts' => $row->discounts,
                    'tax' => $row->tax,
                    'fees' => 0,
                    'net' => $row->gross,
                ]);
                $created++;
            }

            // Method grain (from confirmed payments on paid sales).
            $methodRows = DB::table('payments')
                ->join('sales', 'sales.id', '=', 'payments.sale_id')
                ->where('payments.team_id', $team->id)
                ->where('payments.status', PaymentStatus::Confirmed->value)
                ->where('sales.status', SaleStatus::Paid->value)
                ->whereDate('sales.created_at', $day)
                ->selectRaw(
                    'sales.channel as channel, payments.method as method,
                     COALESCE(SUM(payments.amount),0) as gross,
                     COALESCE(SUM(payments.fee),0) as fees,
                     COUNT(DISTINCT sales.id) as qty'
                )
                ->groupBy('sales.channel', 'payments.method')
                ->get();

            foreach ($methodRows as $row) {
                DailySalesSummary::create([
                    'team_id' => $team->id,
                    'date' => $day,
                    'channel' => $row->channel,
                    'method' => $row->method,
                    'plan_id' => null,
                    'qty' => (int) $row->qty,
                    'gross' => $row->gross,
                    'discounts' => 0,
                    'tax' => 0,
                    'fees' => $row->fees,
                    'net' => round(((float) $row->gross) - ((float) $row->fees), 2),
                ]);
                $created++;
            }

            // Plan grain (from sale_items on paid sales).
            $planRows = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sale_items.team_id', $team->id)
                ->where('sales.status', SaleStatus::Paid->value)
                ->whereDate('sales.created_at', $day)
                ->selectRaw(
                    'sales.channel as channel, sale_items.plan_id as plan_id,
                     COALESCE(SUM(sale_items.qty),0) as qty,
                     COALESCE(SUM(sale_items.line_total),0) as gross'
                )
                ->groupBy('sales.channel', 'sale_items.plan_id')
                ->get();

            foreach ($planRows as $row) {
                DailySalesSummary::create([
                    'team_id' => $team->id,
                    'date' => $day,
                    'channel' => $row->channel,
                    'method' => null,
                    'plan_id' => $row->plan_id !== null ? (int) $row->plan_id : null,
                    'qty' => (int) $row->qty,
                    'gross' => $row->gross,
                    'discounts' => 0,
                    'tax' => 0,
                    'fees' => 0,
                    'net' => $row->gross,
                ]);
                $created++;
            }

            return $created;
        });
    }
}
