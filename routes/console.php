<?php

use App\Models\TeamInvitation;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    TeamInvitation::query()
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();
})->daily()->description('Delete expired team invitations');

// Tenant-aware jobs (each loops over tenants with explicit context).
Schedule::command('router:health-check')->everyMinute()->withoutOverlapping();
Schedule::command('router:sync-sessions')->everyTwoMinutes()->withoutOverlapping();
Schedule::command('router:detect-drift')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('sales:reconcile-pending')->everyMinute()->withoutOverlapping();
Schedule::command('vouchers:expire')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('reports:aggregate')->dailyAt('00:30')->withoutOverlapping();
Schedule::command('reports:aggregate --days=90')->weeklyOn(1, '03:00')->withoutOverlapping();
Schedule::command('backup:router-export')->dailyAt('01:00')->withoutOverlapping();
Schedule::command('db:backup')->dailyAt('01:30')->withoutOverlapping();
Schedule::command('logs:prune')->weeklyOn(0, '02:00')->withoutOverlapping();
Schedule::command('shifts:remind-close')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('reports:email')->dailyAt('07:00')->withoutOverlapping();
