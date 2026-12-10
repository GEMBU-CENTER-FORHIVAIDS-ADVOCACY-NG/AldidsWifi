<?php

namespace App\Services;

use App\Models\Router;
use App\Models\RouterMetricSample;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use Throwable;

/**
 * Records one load sample per health check: CPU load and memory
 * from /system/resource plus summed ethernet counters from
 * /interface/ethernet. Samples older than 7 days are pruned.
 * Best-effort: any failure returns null and never breaks the
 * health check itself.
 */
class RouterMetricSampler
{
    public function __construct(
        protected RouterClientFactory $factory,
    ) {}

    public function sample(Router $router, ?RouterClient $client = null): ?RouterMetricSample
    {
        try {
            $client ??= $this->factory->make($router);

            $resource = $client->get('/system/resource');
            if (! is_array($resource)) {
                return null;
            }

            $total = isset($resource['total-memory']) && is_numeric($resource['total-memory']) ? (int) $resource['total-memory'] : null;
            $free = isset($resource['free-memory']) && is_numeric($resource['free-memory']) ? (int) $resource['free-memory'] : null;
            $memoryUsedPct = $total !== null && $free !== null && $total > 0
                ? round(($total - $free) / $total * 100, 2)
                : null;

            [$rx, $tx] = $this->ethernetTotals($client);

            $sample = RouterMetricSample::create([
                'team_id' => $router->team_id,
                'router_id' => $router->id,
                'cpu_load' => isset($resource['cpu-load']) && is_numeric($resource['cpu-load']) ? (int) $resource['cpu-load'] : null,
                'memory_used_pct' => $memoryUsedPct,
                'memory_total' => $total,
                'memory_free' => $free,
                'rx_bytes' => $rx,
                'tx_bytes' => $tx,
                'sampled_at' => now(),
            ]);

            RouterMetricSample::query()
                ->where('router_id', $router->id)
                ->where('sampled_at', '<', now()->subDays(7))
                ->delete();

            return $sample;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{0: ?int, 1: ?int}
     */
    protected function ethernetTotals(RouterClient $client): array
    {
        try {
            $rows = $client->get('/interface/ethernet');
        } catch (Throwable) {
            return [null, null];
        }

        if (! is_array($rows)) {
            return [null, null];
        }

        $rx = 0;
        $tx = 0;
        $seen = false;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $seen = true;
            $rx += is_numeric($row['rx-byte'] ?? null) ? (int) $row['rx-byte'] : 0;
            $tx += is_numeric($row['tx-byte'] ?? null) ? (int) $row['tx-byte'] : 0;
        }

        return $seen ? [$rx, $tx] : [null, null];
    }
}
