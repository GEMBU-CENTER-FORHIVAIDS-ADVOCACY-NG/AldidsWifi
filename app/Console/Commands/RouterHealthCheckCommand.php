<?php

namespace App\Console\Commands;

use App\Enums\RouterStatus;
use App\Mail\RouterOfflineMail;
use App\Models\Router;
use App\Router\RouterClientFactory;
use App\Services\RouterMetricSampler;
use App\Support\ActivityLogger;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class RouterHealthCheckCommand extends Command
{
    protected $signature = 'router:health-check {--tenant= : Only this tenant slug}';

    protected $description = 'Check every tenant router (1 min schedule) and update status';

    public function handle(RouterClientFactory $factory, TenantContext $context, RouterMetricSampler $sampler, ActivityLogger $activity): int
    {
        $routers = Router::query()->withoutGlobalScope('tenant')->whereNull('disconnected_at')->with('tenant')
            ->when($this->option('tenant'), fn ($q, $slug) => $q->whereHas('tenant', fn ($t) => $t->where('slug', $slug)))
            ->orderBy('id')
            ->get();

        // Stagger: rotate the starting router by the current minute
        // so fleets spread their connect bursts across minutes
        // instead of all hitting routers in the same second.
        if ($routers->count() > 1) {
            $offset = ((int) now()->format('i')) % $routers->count();
            $routers = $routers->slice($offset)->values()->merge($routers->take($offset)->values());
        }

        foreach ($routers as $router) {
            $wasOnline = $router->status === RouterStatus::Online;

            $context->run($router->tenant, function () use ($router, $factory, $sampler, $wasOnline, $activity) {
                try {
                    $client = $factory->make($router);
                    $info = $client->systemInfo();
                    $router->update([
                        'status' => RouterStatus::Online,
                        'last_seen_at' => now(),
                        'version' => $info['version'] ?? $router->version,
                        'identity' => $info['identity'] ?? $router->identity,
                    ]);
                    $sampler->sample($router, $client);
                    $this->info("{$router->host}: online ({$router->identity})");
                } catch (\Throwable $e) {
                    $router->update(['status' => RouterStatus::Offline]);
                    $this->warn("{$router->host}: offline — {$e->getMessage()}");

                    if ($wasOnline) {
                        $this->notifyRouterOffline($router, $e->getMessage(), $activity);
                    }
                }
            });
        }

        return self::SUCCESS;
    }

    protected function notifyRouterOffline(Router $router, string $error, ActivityLogger $activity): void
    {
        $team = $router->tenant;
        if (! $team) {
            return;
        }

        $recipients = collect(explode(',', (string) $team->setting('report_email_recipients', '')))
            ->map(fn ($email) => trim($email))
            ->filter(fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        try {
            Mail::to($recipients->all())->send(new RouterOfflineMail(
                $team->name,
                $router->host,
                $router->identity,
                $error,
            ));
            $activity->log('router.offline_alert_sent', $team, null, $router, [
                'recipients' => $recipients->count(),
                'error' => $error,
            ]);
        } catch (\Throwable $e) {
            $this->warn("{$router->host}: offline alert email failed — {$e->getMessage()}");
        }
    }
}
