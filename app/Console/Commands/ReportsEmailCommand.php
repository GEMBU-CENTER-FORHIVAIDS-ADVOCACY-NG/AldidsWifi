<?php

namespace App\Console\Commands;

use App\Mail\DailySalesReportMail;
use App\Models\Team;
use App\Services\SalesReportService;
use App\Support\ActivityLogger;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Daily sales-summary email for tenants that enabled it
 * (team settings report_email_enabled + report_email_recipients).
 * Best-effort per tenant: mail failures are reported, never fatal
 * to the remaining tenants.
 */
class ReportsEmailCommand extends Command
{
    protected $signature = 'reports:email';

    protected $description = 'Email yesterday\'s sales summary to tenants with scheduled reports enabled';

    public function handle(SalesReportService $reports, TenantContext $context, ActivityLogger $activity): int
    {
        $teams = Team::query()->get();

        foreach ($teams as $team) {
            if (! (bool) $team->setting('report_email_enabled', false)) {
                continue;
            }

            $recipients = collect(explode(',', (string) $team->setting('report_email_recipients', '')))
                ->map(fn ($email) => trim($email))
                ->filter(fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
                ->values();

            if ($recipients->isEmpty()) {
                continue;
            }

            $context->run($team, function () use ($team, $reports, $activity, $recipients) {
                $from = now()->subDay()->startOfDay();
                $to = now()->subDay()->endOfDay();
                $summary = $reports->summary($team, $from, $to);
                $byMethod = $reports->byMethod($team, $from, $to);

                try {
                    Mail::to($recipients->all())->send(new DailySalesReportMail(
                        $team->name,
                        $team->currency,
                        $from->toDateString(),
                        $summary,
                        $byMethod,
                    ));

                    $activity->log('report.email_sent', $team, null, $team, [
                        'recipients' => $recipients->count(),
                        'date' => $from->toDateString(),
                    ]);
                    $this->info("{$team->slug}: summary emailed to ".$recipients->count().' recipient(s).');
                } catch (\Throwable $e) {
                    $this->warn("{$team->slug}: email failed — {$e->getMessage()}");
                }
            });
        }

        return self::SUCCESS;
    }
}
