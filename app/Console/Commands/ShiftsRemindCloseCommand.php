<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\CashShift;
use App\Support\ActivityLogger;
use Illuminate\Console\Command;

/**
 * Reminds cashiers (via the audit trail) about shifts left open
 * longer than the threshold. Idempotent per shift per day: a
 * shift.reminder_sent entry for today suppresses duplicates.
 */
class ShiftsRemindCloseCommand extends Command
{
    protected $signature = 'shifts:remind-close {--hours=12 : Remind when a shift has been open longer than this}';

    protected $description = 'Record a reminder for shifts left open too long';

    public function handle(ActivityLogger $activity): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $cutoff = now()->subHours($hours);
        $count = 0;

        $shifts = CashShift::query()
            ->withoutGlobalScope('tenant')
            ->whereNull('closed_at')
            ->where('opened_at', '<=', $cutoff)
            ->with(['cashier', 'tenant'])
            ->orderBy('opened_at')
            ->get();

        foreach ($shifts as $shift) {
            $alreadyToday = ActivityLog::query()
                ->withoutGlobalScope('tenant')
                ->where('team_id', $shift->team_id)
                ->where('action', 'shift.reminder_sent')
                ->where('subject_type', CashShift::class)
                ->where('subject_id', $shift->id)
                ->whereDate('created_at', today())
                ->exists();

            if ($alreadyToday) {
                continue;
            }

            $activity->log('shift.reminder_sent', $shift->tenant, $shift->cashier, $shift, [
                'opened_at' => $shift->opened_at->toDateTimeString(),
                'hours_open' => round($shift->opened_at->diffInMinutes(now()) / 60, 1),
                'threshold_hours' => $hours,
            ]);
            $count++;
        }

        $this->info("Sent {$count} open-shift reminder(s) for shifts open over {$hours}h.");

        return self::SUCCESS;
    }
}
