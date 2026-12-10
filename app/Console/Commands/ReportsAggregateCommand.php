<?php

namespace App\Console\Commands;

use App\Models\Team;
use App\Services\DailySalesSummaryService;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class ReportsAggregateCommand extends Command
{
    protected $signature = 'reports:aggregate {--date= : YYYY-MM-DD (default today)} {--days= : Rebuild the last N days including today}';

    protected $description = 'Rebuild daily_sales_summaries for all tenants';

    public function handle(DailySalesSummaryService $service, TenantContext $context): int
    {
        $days = $this->option('days') ? max(1, (int) $this->option('days')) : 1;
        $start = $this->option('date') ? Carbon::parse($this->option('date')) : now()->subDays($days - 1);

        Team::query()->each(function (Team $team) use ($service, $context, $start, $days) {
            $context->run($team, function () use ($service, $team, $start, $days) {
                for ($i = 0; $i < $days; $i++) {
                    $service->rebuild($team, $start->copy()->addDays($i));
                }
            });
        });

        return self::SUCCESS;
    }
}
