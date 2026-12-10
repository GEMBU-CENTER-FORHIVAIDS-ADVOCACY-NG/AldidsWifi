<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use Illuminate\Console\Command;

class LogsPruneCommand extends Command
{
    protected $signature = 'logs:prune {--days=90 : Delete activity logs and rotated log files older than N days}';

    protected $description = 'Prune old activity_logs rows and rotated Laravel log files';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $cutoff = now()->subDays($days);

        $deleted = ActivityLog::query()->withoutGlobalScope('tenant')
            ->where('created_at', '<', $cutoff)
            ->delete();

        $files = 0;
        foreach (glob(storage_path('logs/*.log')) ?: [] as $file) {
            if (str_ends_with($file, 'laravel.log')) {
                continue; // keep the active log
            }
            if (filemtime($file) < $cutoff->timestamp) {
                unlink($file);
                $files++;
            }
        }

        $this->info("Pruned {$deleted} activity log(s) and {$files} old log file(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
