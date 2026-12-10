<?php

namespace App\Console\Commands;

use App\Models\Router;
use App\Services\RouterScanner;
use App\Support\TenantContext;
use Illuminate\Console\Command;

class RouterDetectDriftCommand extends Command
{
    protected $signature = 'router:detect-drift {--tenant= : Only this tenant slug}';

    protected $description = 'Scan router config for drift (per tenant); results feed the dashboard health banner';

    public function handle(RouterScanner $scanner, TenantContext $context): int
    {
        $routers = Router::query()->withoutGlobalScope('tenant')->whereNull('disconnected_at')->with('tenant')
            ->when($this->option('tenant'), fn ($q, $slug) => $q->whereHas('tenant', fn ($t) => $t->where('slug', $slug)))
            ->orderBy('team_id')
            ->get();

        // Stagger: rotate the starting router by the current minute
        // (drift runs every 15 minutes; the 15-minute bucket spreads
        // cohorts across the interval).
        if ($routers->count() > 1) {
            $offset = ((int) floor(((int) now()->format('i')) / 15)) % $routers->count();
            $routers = $routers->slice($offset)->values()->merge($routers->take($offset)->values());
        }

        foreach ($routers as $router) {
            $context->run($router->tenant, function () use ($scanner, $router) {
                try {
                    $run = $scanner->scan($router, null);
                    $problems = collect($run->diff ?? [])
                        ->filter(fn ($c) => ($c['status'] ?? 'ok') !== 'ok')
                        ->count();
                    $this->info("{$router->host}: drift scan complete, {$problems} component(s) not ok");
                } catch (\Throwable $e) {
                    $this->warn("{$router->host}: drift scan failed — {$e->getMessage()}");
                }
            });
        }

        return self::SUCCESS;
    }
}
