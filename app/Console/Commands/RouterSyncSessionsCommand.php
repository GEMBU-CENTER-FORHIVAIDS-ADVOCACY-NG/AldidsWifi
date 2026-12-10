<?php

namespace App\Console\Commands;

use App\Models\Router;
use App\Services\RouterSessionSyncService;
use App\Support\TenantContext;
use Illuminate\Console\Command;

class RouterSyncSessionsCommand extends Command
{
    protected $signature = 'router:sync-sessions {--tenant= : Only this tenant slug}';

    protected $description = 'Pull active hotspot/Userman sessions into voucher states (per tenant)';

    public function handle(RouterSessionSyncService $sync, TenantContext $context): int
    {
        $routers = Router::query()->withoutGlobalScope('tenant')->whereNull('disconnected_at')->with('tenant')
            ->when($this->option('tenant'), fn ($q, $slug) => $q->whereHas('tenant', fn ($t) => $t->where('slug', $slug)))
            ->orderBy('team_id')
            ->get();

        // Stagger: rotate the starting router by the current minute
        // so fleets spread connect bursts across minutes.
        if ($routers->count() > 1) {
            $offset = ((int) now()->format('i')) % $routers->count();
            $routers = $routers->slice($offset)->values()->merge($routers->take($offset)->values());
        }

        foreach ($routers as $router) {
            $context->run($router->tenant, function () use ($sync, $router) {
                try {
                    $counts = $sync->sync($router);
                    $this->info("{$router->host}: checked {$counts['checked']}, activated {$counts['activated']}, disabled {$counts['disabled']}");
                } catch (\Throwable $e) {
                    $this->warn("{$router->host}: sync failed — {$e->getMessage()}");
                }
            });
        }

        return self::SUCCESS;
    }
}
