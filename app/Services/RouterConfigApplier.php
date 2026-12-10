<?php

namespace App\Services;

use App\Enums\ConfigRunType;
use App\Models\ConfigRun;
use App\Models\Plan;
use App\Models\Router;
use App\Models\RouterSnapshot;
use App\Models\User;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Router\RouterException;
use App\Support\ActivityLogger;
use App\Support\RateLimitBuilder;
use Illuminate\Support\Facades\Cache;

/**
 * Idempotent applier for the core, app-managed components.
 * Safety rails: snapshot (/export) before writes, dry-run diff,
 * only app-managed objects (comment=managed-by:aldidswifi or the
 * well-known names below), dependency order pool → profiles → garden.
 */
class RouterConfigApplier
{
    /** Component keys the applier can write, in dependency order. */
    public const COMPONENTS = [
        'bridge',
        'bridge-ports',
        'lan-address',
        'ip-pool',
        'dhcp-server',
        'dhcp-network',
        'dns',
        'nat',
        'hotspot-server-profile',
        'hotspot-server',
        'hotspot-user-profiles',
        'walled-garden',
    ];

    /**
     * @return array<int, string>
     */
    public static function supportedComponents(): array
    {
        return self::COMPONENTS;
    }

    public function __construct(
        protected RouterClientFactory $factory,
        protected RouterScanner $scanner,
        protected ActivityLogger $activity,
        protected RateLimitBuilder $rateLimits,
    ) {}

    /**
     * @param  array<string, mixed>  $inputs  wan_interface, lan_interface, lan_subnet,
     *                                        dhcp_range, hotspot_dns, app_server_ip
     * @param  array<int, string>  $onlyComponents  restrict to these components (repair mode)
     * @return array{run: ConfigRun, dry_run: bool, diff: array<string, mixed>, applied: array<int, string>, steps: array<int, array<string, mixed>>, failed: int, verification: array{status: string, detail: string}}
     */
    public function apply(Router $router, User $actor, array $inputs = [], bool $dryRun = false, ?RouterClient $client = null, array $onlyComponents = []): array
    {
        // Serialise writes per router: provisioning jobs and applies
        // must never write to the same device concurrently.
        return Cache::lock($router->lockKey(), 180)->block(30, fn () => $this->applyLocked($router, $actor, $inputs, $dryRun, $client, $onlyComponents));
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @param  array<int, string>  $onlyComponents
     * @return array{run: ConfigRun, dry_run: bool, diff: array<string, mixed>, applied: array<int, string>, steps: array<int, array<string, mixed>>, failed: int, verification: array{status: string, detail: string}}
     */
    protected function applyLocked(Router $router, User $actor, array $inputs = [], bool $dryRun = false, ?RouterClient $client = null, array $onlyComponents = []): array
    {
        $client ??= $this->factory->make($router);

        $unknown = array_diff($onlyComponents, self::COMPONENTS);
        if ($unknown !== []) {
            throw new RouterException('Unsupported component(s): '.implode(', ', $unknown).'. Supported: '.implode(', ', self::COMPONENTS));
        }

        if ($router->isDisconnected()) {
            throw new RouterException('Router is disconnected. Reconnect it before applying config.');
        }

        // Lockout pre-flight: never start a write sequence against a
        // router we cannot currently reach.
        if (! $dryRun) {
            try {
                $client->systemInfo();
            } catch (\Throwable $e) {
                throw new RouterException(
                    "Pre-flight check failed: router at {$router->host}:{$router->port} is unreachable ({$e->getMessage()}). No changes were made.",
                    previous: $e,
                );
            }
        }

        // Safety rail: snapshot before any write.
        $export = $client->export();
        $router->snapshots()->create([
            'team_id' => $router->team_id,
            'type' => 'export',
            'payload' => $export,
            'taken_at' => now(),
        ]);

        $desired = $this->desiredState($router, $inputs);

        if ($onlyComponents !== []) {
            $desired = array_intersect_key($desired, array_flip($onlyComponents));
        }

        // Pre-fetch every component's current rows, and (for real
        // applies) persist them as a rollback state snapshot before
        // writing anything.
        $existingByComponent = $this->captureState($client, array_keys($desired));

        $stateSnapshot = null;

        if (! $dryRun) {
            $stateSnapshot = $router->snapshots()->create([
                'team_id' => $router->team_id,
                'type' => 'state',
                'payload' => (string) json_encode([
                    'captured_at' => now()->toISOString(),
                    'components' => $existingByComponent,
                ]),
                'taken_at' => now(),
            ]);
        }

        $diff = [];
        $applied = [];
        $steps = [];
        $failed = 0;

        foreach ($desired as $key => $entries) {
            $path = $this->pathFor($key);
            $existingRows = $existingByComponent[$key] ?? [];
            $componentDiff = [];

            $managedComponent = in_array($key, [
                'bridge', 'bridge-ports', 'lan-address', 'ip-pool', 'dhcp-server',
                'dhcp-network', 'nat', 'hotspot-server-profile', 'hotspot-server',
                'hotspot-user-profiles', 'walled-garden',
            ], true);

            foreach ($entries as $entry) {
                // NAT: any existing masquerade rule already satisfies
                // this router (avoid duplicate NAT rules on adopted routers).
                if ($key === 'nat' && collect($existingRows)->contains(
                    fn ($row) => str_contains((string) ($row['action'] ?? ''), 'masquerade')
                ) && ! collect($existingRows)->contains(
                    fn ($row) => ($row['name'] ?? null) === ($entry['name'] ?? null)
                )) {
                    continue;
                }

                $match = $this->findMatch($key, $existingRows, $entry);

                if ($match === null) {
                    $componentDiff[] = ['action' => 'create', 'name' => $entry['name'] ?? $entry['interface'] ?? $entry['address'] ?? null, 'desired' => $entry];
                } elseif (! $this->matches($match, $entry, $this->matchKey($entry))) {
                    // Never overwrite an existing unmanaged object (e.g. a
                    // pre-existing hotspot profile on an adopted router):
                    // surface it as a conflict for the admin instead.
                    $isManaged = ($match['comment'] ?? null) === 'managed-by:aldidswifi';

                    if ($managedComponent && ! $isManaged) {
                        $componentDiff[] = ['action' => 'conflict', 'name' => $entry['name'] ?? $entry['interface'] ?? $entry['address'] ?? null, 'id' => $match['.id'] ?? null, 'desired' => $entry, 'existing' => $match];
                    } else {
                        $componentDiff[] = ['action' => 'update', 'name' => $entry['name'] ?? $entry['interface'] ?? $entry['address'] ?? null, 'id' => $match['.id'] ?? null, 'desired' => $entry];
                    }
                }
            }

            if (! $dryRun) {
                foreach ($componentDiff as $index => $change) {
                    if ($change['action'] === 'conflict') {
                        $steps[] = [
                            'component' => $key, 'action' => 'conflict', 'name' => $change['name'],
                            'status' => 'conflict', 'error' => 'Unmanaged object exists — left untouched.',
                        ];
                        $componentDiff[$index]['status'] = 'conflict';

                        continue;
                    }

                    $entry = $change['desired'];

                    try {
                        if ($change['action'] === 'create') {
                            $client->post($path, $entry);
                        } elseif (! empty($change['id'])) {
                            $client->put($path.'/'.$change['id'], $entry);
                        } else {
                            $client->put($path, $entry);
                        }

                        $applied[] = "{$key}:{$change['action']}:{$change['name']}";
                        $steps[] = [
                            'component' => $key, 'action' => $change['action'], 'name' => $change['name'],
                            'status' => 'ok', 'error' => null,
                        ];
                        $componentDiff[$index]['status'] = 'ok';
                    } catch (\Throwable $e) {
                        // Partial failure: record the step (with the raw
                        // RouterOS error) and keep applying the rest.
                        $failed++;
                        $steps[] = [
                            'component' => $key, 'action' => $change['action'], 'name' => $change['name'],
                            'status' => 'failed', 'error' => $e->getMessage(),
                        ];
                        $componentDiff[$index]['status'] = 'failed';
                        $componentDiff[$index]['error'] = $e->getMessage();
                    }
                }
            }

            $diff[$key] = $componentDiff;
        }

        $isRepair = $onlyComponents !== [];

        // Commit-confirm verification: reconnect fresh and prove the
        // management path survived. On failure, auto-roll back to the
        // pre-apply state snapshot (best effort).
        $verification = ['status' => 'ok', 'detail' => 'Dry run — verification skipped.'];

        if (! $dryRun) {
            $verification = $this->verifyAfterApply($router, $actor, $client, $stateSnapshot, $steps);
        }

        $verificationSuffix = match ($verification['status']) {
            'ok' => ' Verification: '.$verification['detail'],
            'warning' => ' Verification warning: '.$verification['detail'],
            'rolled-back' => ' VERIFICATION FAILED — '.$verification['detail'],
            'lockout-suspected' => ' LOCKOUT SUSPECTED — '.$verification['detail'],
            default => '',
        };

        $run = ConfigRun::create([
            'team_id' => $router->team_id,
            'router_id' => $router->id,
            'type' => $isRepair ? ConfigRunType::Repair : ConfigRunType::Apply,
            'dry_run' => $dryRun,
            'diff' => $diff,
            'result' => $dryRun
                ? 'Dry run — no changes applied.'
                : 'Applied: '.implode(', ', $applied ?: ['none']).($failed > 0 ? " ({$failed} step(s) failed — see diff)" : '').$verificationSuffix,
            'user_id' => $actor->id,
        ]);

        $this->activity->log($dryRun ? 'router.config.dry-run' : ($isRepair ? 'router.config.repaired' : 'router.config.applied'), $router->tenant, $actor, $router, [
            'applied' => $applied,
            'failed' => $failed,
            'steps' => $steps,
            'components' => array_values($onlyComponents),
            'verification' => $verification['status'],
        ]);

        if (! $dryRun) {
            $this->scanner->scan($router, $actor, $client);
        }

        return ['run' => $run, 'dry_run' => $dryRun, 'diff' => $diff, 'applied' => $applied, 'steps' => $steps, 'failed' => $failed, 'verification' => $verification];
    }

    /**
     * Post-apply verification (commit-confirm): open a FRESH
     * connection and prove the management path still works, then
     * (best effort) ping the app server from the router. If the
     * management connection is gone, auto-roll back to the
     * pre-apply state snapshot; if even that is unreachable, report
     * a suspected lockout with the snapshot id for manual recovery.
     * RouterOS safe mode is not exposed over the API, so this
     * scoped verification + auto-rollback is the lockout guard;
     * the applier also never touches /ip/service or firewall rules.
     *
     * @param  array<int, array<string, mixed>>  $steps  appended by reference
     * @return array{status: string, detail: string}
     */
    protected function verifyAfterApply(Router $router, User $actor, RouterClient $client, ?RouterSnapshot $stateSnapshot, array &$steps): array
    {
        $fresh = null;
        $mgmtError = null;

        try {
            $fresh = $this->factory->make($router);
            $fresh->systemInfo();
        } catch (\Throwable $e) {
            $mgmtError = $e->getMessage();
            $fresh = $client;
        }

        if ($mgmtError !== null) {
            $steps[] = [
                'component' => 'verification', 'action' => 'verify', 'name' => 'management-connection',
                'status' => 'failed', 'error' => "Fresh connection failed: {$mgmtError}",
            ];

            if ($stateSnapshot) {
                try {
                    $rollback = $this->rollbackLocked($router, $actor, $stateSnapshot, $client);
                    $steps[] = [
                        'component' => 'verification', 'action' => 'auto-rollback', 'name' => 'snapshot-'.$stateSnapshot->id,
                        'status' => 'ok', 'error' => null,
                    ];

                    return [
                        'status' => 'rolled-back',
                        'detail' => "management connection lost after apply ({$mgmtError}); automatically rolled back to pre-apply snapshot #{$stateSnapshot->id} (".count($rollback['actions']).' action(s)). Review the change before re-applying.',
                    ];
                } catch (\Throwable) {
                    // fall through to lockout-suspected below
                }
            }

            return [
                'status' => 'lockout-suspected',
                'detail' => "router unreachable after apply ({$mgmtError}); automatic rollback was impossible. Recover via the local console or WebFig on the LAN, then review snapshot #".($stateSnapshot ? $stateSnapshot->id : '—').' in AldidsWifi before re-applying.',
            ];
        }

        $steps[] = [
            'component' => 'verification', 'action' => 'verify', 'name' => 'management-connection',
            'status' => 'ok', 'error' => null,
        ];

        $appIp = $this->appServerIp($router);

        if ($appIp !== null) {
            try {
                $rows = $fresh->get('/tool/ping', ['address' => $appIp, 'count' => 3]);
                $pingOk = $this->pingSucceeded($rows);
            } catch (\Throwable) {
                $pingOk = false;
            }

            $steps[] = [
                'component' => 'verification', 'action' => 'ping-app-server', 'name' => $appIp,
                'status' => $pingOk ? 'ok' : 'failed',
                'error' => $pingOk ? null : "Router could not ping app server {$appIp}.",
            ];

            if (! $pingOk) {
                return [
                    'status' => 'warning',
                    'detail' => "management connection verified, but the router could not ping the app server at {$appIp} (ICMP may be filtered); no rollback was triggered.",
                ];
            }
        }

        return ['status' => 'ok', 'detail' => 'management connection verified on a fresh connection.'];
    }

    protected function appServerIp(Router $router): ?string
    {
        $configured = $router->tenant?->setting('router.app_server_ip');

        if (is_string($configured) && filter_var($configured, FILTER_VALIDATE_IP)) {
            return $configured;
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && filter_var($host, FILTER_VALIDATE_IP) ? $host : null;
    }

    protected function pingSucceeded(mixed $rows): bool
    {
        foreach ($this->rowsOf($rows) as $row) {
            if (isset($row['received']) && is_numeric($row['received']) && (int) $row['received'] > 0) {
                return true;
            }
            if (! empty($row['time'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Roll back managed objects to a pre-apply state snapshot:
     * restores updated managed rows, deletes managed rows created
     * since the snapshot, and recreates managed rows deleted since.
     * Unmanaged objects are never touched. A fresh pre-rollback
     * snapshot is taken first, so a rollback can itself be rolled
     * back. Export snapshots are download-only backups (full
     * restores go through WebFig/Files import) and are refused here.
     *
     * @return array{run: ConfigRun, actions: array<int, string>, steps: array<int, array<string, mixed>>, failed: int}
     */
    public function rollback(Router $router, User $actor, RouterSnapshot $snapshot, ?RouterClient $client = null): array
    {
        return Cache::lock($router->lockKey(), 180)->block(30, fn () => $this->rollbackLocked($router, $actor, $snapshot, $client));
    }

    /**
     * @return array{run: ConfigRun, actions: array<int, string>, steps: array<int, array<string, mixed>>, failed: int}
     */
    protected function rollbackLocked(Router $router, User $actor, RouterSnapshot $snapshot, ?RouterClient $client = null): array
    {
        $client ??= $this->factory->make($router);

        if ($snapshot->router_id !== $router->id) {
            throw new RouterException('That snapshot belongs to a different router.');
        }

        if ($snapshot->type !== 'state') {
            throw new RouterException('Export snapshots are download-only backups and cannot be rolled back automatically. Rollback uses the state snapshots taken before each apply; for a full restore, download the export and import it via WebFig → Files.');
        }

        $decoded = json_decode($snapshot->payload, true);
        $before = is_array($decoded) && isset($decoded['components']) && is_array($decoded['components'])
            ? $decoded['components']
            : (is_array($decoded) ? $decoded : []);

        if ($before === []) {
            throw new RouterException('This state snapshot has no component data to roll back to.');
        }

        $components = array_values(array_intersect(array_keys($before), self::COMPONENTS));

        // Safety rail: snapshot the current state first (reversible).
        $router->snapshots()->create([
            'team_id' => $router->team_id,
            'type' => 'export',
            'payload' => $client->export(),
            'taken_at' => now(),
        ]);
        $router->snapshots()->create([
            'team_id' => $router->team_id,
            'type' => 'state',
            'payload' => (string) json_encode([
                'captured_at' => now()->toISOString(),
                'components' => $this->captureState($client, $components),
            ]),
            'taken_at' => now(),
        ]);

        $actions = [];
        $steps = [];
        $failed = 0;

        $record = function (string $component, string $action, ?string $name, string $status, ?string $error) use (&$actions, &$steps, &$failed) {
            $steps[] = ['component' => $component, 'action' => $action, 'name' => $name, 'status' => $status, 'error' => $error];
            if ($status === 'ok') {
                $actions[] = "{$component}:{$action}:{$name}";
            } else {
                $failed++;
            }
        };

        $currentByComponent = $this->captureState($client, $components);

        // Phase 1: restore managed rows that were updated since.
        foreach ($components as $key) {
            $path = $this->pathFor($key);
            $beforeRows = $this->rowsOf($before[$key] ?? null);
            $currentRows = $currentByComponent[$key] ?? [];

            foreach ($beforeRows as $beforeRow) {
                if (! $this->isManaged($beforeRow)) {
                    continue;
                }

                $match = $this->findMatch($key, $currentRows, $beforeRow);
                $name = $this->rowLabel($beforeRow);

                if ($match === null || empty($match['.id']) || $this->matches($match, $this->writableRow($beforeRow), $this->matchKey($beforeRow))) {
                    continue;
                }

                try {
                    $client->put($path.'/'.$match['.id'], $this->writableRow($beforeRow));
                    $record($key, 'update', $name, 'ok', null);
                } catch (\Throwable $e) {
                    $record($key, 'update', $name, 'failed', $e->getMessage());
                }
            }
        }

        // Phase 2: delete managed rows created since the snapshot
        // (reverse dependency order).
        foreach (array_reverse($components) as $key) {
            $path = $this->pathFor($key);
            $beforeRows = $this->rowsOf($before[$key] ?? null);
            $currentRows = $currentByComponent[$key] ?? [];

            foreach ($currentRows as $currentRow) {
                if (! $this->isManaged($currentRow)) {
                    continue;
                }

                if ($this->findMatch($key, $beforeRows, $currentRow) !== null) {
                    continue;
                }

                $name = $this->rowLabel($currentRow);

                if (empty($currentRow['.id'])) {
                    $record($key, 'delete', $name, 'failed', 'Row has no RouterOS id.');

                    continue;
                }

                try {
                    $client->delete($path.'/'.$currentRow['.id']);
                    $record($key, 'delete', $name, 'ok', null);
                } catch (\Throwable $e) {
                    $record($key, 'delete', $name, 'failed', $e->getMessage());
                }
            }
        }

        // Phase 3: recreate managed rows deleted since the snapshot
        // (dependency order).
        foreach ($components as $key) {
            $path = $this->pathFor($key);
            $beforeRows = $this->rowsOf($before[$key] ?? null);
            $currentRows = $currentByComponent[$key] ?? [];

            foreach ($beforeRows as $beforeRow) {
                if (! $this->isManaged($beforeRow)) {
                    continue;
                }

                if ($this->findMatch($key, $currentRows, $beforeRow) !== null) {
                    continue;
                }

                $name = $this->rowLabel($beforeRow);

                try {
                    $client->post($path, $this->writableRow($beforeRow));
                    $record($key, 'create', $name, 'ok', null);
                } catch (\Throwable $e) {
                    $record($key, 'create', $name, 'failed', $e->getMessage());
                }
            }
        }

        $verifyNote = '';

        try {
            $this->factory->make($router)->systemInfo();
            $steps[] = [
                'component' => 'verification', 'action' => 'verify', 'name' => 'management-connection',
                'status' => 'ok', 'error' => null,
            ];
        } catch (\Throwable $e) {
            $steps[] = [
                'component' => 'verification', 'action' => 'verify', 'name' => 'management-connection',
                'status' => 'failed', 'error' => $e->getMessage(),
            ];
            $verifyNote = ' LOCKOUT SUSPECTED — router unreachable after rollback ('.$e->getMessage().'); a pre-rollback snapshot was taken first for recovery.';
        }

        $run = ConfigRun::create([
            'team_id' => $router->team_id,
            'router_id' => $router->id,
            'type' => ConfigRunType::Rollback,
            'dry_run' => false,
            'diff' => ['actions' => $actions, 'steps' => $steps, 'snapshot_id' => $snapshot->id],
            'result' => 'Rolled back to snapshot #'.$snapshot->id.': '.implode(', ', $actions ?: ['none']).($failed > 0 ? " ({$failed} step(s) failed)" : '').$verifyNote,
            'user_id' => $actor->id,
        ]);

        $this->activity->log('router.config.rolled_back', $router->tenant, $actor, $router, [
            'snapshot_id' => $snapshot->id,
            'actions' => $actions,
            'failed' => $failed,
        ]);

        $this->scanner->scan($router, $actor, $client);

        return ['run' => $run, 'actions' => $actions, 'steps' => $steps, 'failed' => $failed];
    }

    /**
     * Current rows for the given components, keyed by component.
     *
     * @param  array<int, string>  $components
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function captureState(RouterClient $client, array $components): array
    {
        $state = [];

        foreach ($components as $key) {
            try {
                $rows = $client->get($this->pathFor($key));
            } catch (\Throwable) {
                $rows = [];
            }

            $state[$key] = $this->rowsOf($rows);
        }

        return $state;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function rowsOf(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        if ($rows !== [] && ! array_is_list($rows)) {
            return [$rows];
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function isManaged(array $row): bool
    {
        return ($row['comment'] ?? null) === 'managed-by:aldidswifi';
    }

    /**
     * Strip read-only RouterOS fields before writing a row back.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function writableRow(array $row): array
    {
        foreach (['.id', 'dynamic', 'invalid', 'default', 'actual-interface', 'status', 'creation-time'] as $key) {
            unset($row[$key]);
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function rowLabel(array $row): ?string
    {
        foreach (['name', 'dst-host', 'interface', 'address'] as $candidate) {
            if (isset($row[$candidate]) && is_scalar($row[$candidate])) {
                return (string) $row[$candidate];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function desiredState(Router $router, array $inputs = []): array
    {
        $settings = $router->tenant?->setting('router', []) ?? [];
        $inputs = array_merge(is_array($settings) ? $settings : [], $inputs);

        $plans = Plan::query()->where('team_id', $router->team_id)->where('active', true)->orderBy('sort')->get();

        $profiles = $plans->map(fn (Plan $plan) => array_filter([
            'name' => $plan->router_profile_name,
            'shared-users' => $plan->shared_users > 1 ? (string) $plan->shared_users : null,
            'session-timeout' => $plan->duration_minutes ? $this->rateLimits->duration($plan->duration_minutes) : null,
            'rate-limit' => $this->rateLimits->forPlan($plan),
            'comment' => 'managed-by:aldidswifi',
        ], fn ($value) => $value !== null))->values()->all();

        $garden = collect($this->scanner->walledGardenHosts($router))
            ->map(fn (string $host) => [
                'dst-host' => $host,
                'action' => 'accept',
                'comment' => 'managed-by:aldidswifi',
                'name' => 'wg-'.preg_replace('/[^a-z0-9]+/i', '-', $host),
            ])
            ->values()
            ->all();

        // Fresh-router networking (bridge/ports/LAN/DHCP/hotspot
        // server) is opt-in: only included when network inputs are
        // supplied, so applying on an already-configured router
        // keeps today's behaviour and conflicts are surfaced, never
        // overwritten.
        $hasNetwork = collect(['bridge_name', 'lan_ports', 'lan_ip', 'wan_interface', 'hotspot_profile_name', 'hotspot_server_name'])
            ->contains(fn (string $key) => ! empty($inputs[$key]));

        $bridge = $inputs['bridge_name'] ?? 'bridge1';
        $lanPorts = [];
        foreach ((array) ($inputs['lan_ports'] ?? ['ether2', 'ether3', 'ether4', 'ether5', 'wlan1']) as $port) {
            if (is_string($port) && $port !== '') {
                $lanPorts[] = $port;
            }
        }
        $lanIpCidr = $inputs['lan_ip'] ?? '192.168.88.1/24';
        $lanIp = str_contains((string) $lanIpCidr, '/') ? explode('/', (string) $lanIpCidr)[0] : (string) $lanIpCidr;
        $lanNetwork = preg_replace('/\.\d+$/', '.0', $lanIp).'/24';
        $wan = $inputs['wan_interface'] ?? 'ether1';
        $hotspotProfile = $inputs['hotspot_profile_name'] ?? 'hotspot-profile';
        $hotspotServer = $inputs['hotspot_server_name'] ?? 'hotspot1';
        $hotspotDns = $inputs['hotspot_dns'] ?? $router->hotspot_dns_name ?? 'hotspot.local';
        $dhcpRange = $inputs['dhcp_range'] ?? preg_replace('/\.\d+$/', '.100', $lanIp).'-'.preg_replace('/\.\d+$/', '.200', $lanIp);

        $network = $hasNetwork ? [
            'bridge' => [[
                'name' => $bridge,
                'comment' => 'managed-by:aldidswifi',
            ]],
            'bridge-ports' => collect($lanPorts)->map(fn (string $port) => [
                'interface' => $port,
                'bridge' => $bridge,
                'comment' => 'managed-by:aldidswifi',
            ])->values()->all(),
            'lan-address' => [[
                'address' => str_contains((string) $lanIpCidr, '/') ? (string) $lanIpCidr : $lanIpCidr.'/24',
                'interface' => $bridge,
                'comment' => 'managed-by:aldidswifi',
            ]],
            'dhcp-server' => [[
                'name' => 'dhcp-hotspot',
                'interface' => $bridge,
                'address-pool' => 'hotspot-pool',
                'comment' => 'managed-by:aldidswifi',
            ]],
            'dhcp-network' => [[
                'address' => $lanNetwork,
                'gateway' => $lanIp,
                'dns-server' => $lanIp,
                'comment' => 'managed-by:aldidswifi',
            ]],
        ] : [];

        $hotspotSetup = $hasNetwork ? [
            'hotspot-server-profile' => [[
                'name' => $hotspotProfile,
                'hotspot-address' => $lanIp,
                'dns-name' => $hotspotDns,
                'html-directory' => 'hotspot',
                'login-by' => 'http-chap,cookie',
                'comment' => 'managed-by:aldidswifi',
            ]],
            'hotspot-server' => [[
                'name' => $hotspotServer,
                'interface' => $bridge,
                'profile' => $hotspotProfile,
                'address-pool' => 'hotspot-pool',
                'comment' => 'managed-by:aldidswifi',
            ]],
        ] : [];

        // Dependency order: bridge/ports/LAN IP -> pool -> DHCP ->
        // DNS/NAT -> hotspot profile/server -> user profiles -> garden.
        return array_merge(
            array_intersect_key($network, array_flip(['bridge', 'bridge-ports', 'lan-address'])),
            [
                'ip-pool' => [[
                    'name' => 'hotspot-pool',
                    'ranges' => $dhcpRange,
                    'comment' => 'managed-by:aldidswifi',
                ]],
                'dns' => [[
                    'name' => 'dns',
                    'allow-remote-requests' => 'yes',
                    'servers' => $inputs['dns_servers'] ?? '8.8.8.8,1.1.1.1',
                    'comment' => 'managed-by:aldidswifi',
                ]],
                'nat' => [[
                    'name' => 'nat-hotspot',
                    'chain' => 'srcnat',
                    'out-interface' => $wan,
                    'action' => 'masquerade',
                    'comment' => 'managed-by:aldidswifi',
                ]],
            ],
            array_intersect_key($network, array_flip(['dhcp-server', 'dhcp-network'])),
            $hotspotSetup,
            [
                'hotspot-user-profiles' => $profiles,
                'walled-garden' => $garden,
            ],
        );
    }

    protected function pathFor(string $key): string
    {
        return match ($key) {
            'bridge' => '/interface/bridge',
            'bridge-ports' => '/interface/bridge/port',
            'lan-address' => '/ip/address',
            'ip-pool' => '/ip/pool',
            'dhcp-server' => '/ip/dhcp-server',
            'dhcp-network' => '/ip/dhcp-server/network',
            'dns' => '/ip/dns',
            'nat' => '/ip/firewall/nat',
            'hotspot-server-profile' => '/ip/hotspot/profile',
            'hotspot-server' => '/ip/hotspot/server',
            'hotspot-user-profiles' => '/ip/hotspot/user-profile',
            'walled-garden' => '/ip/hotspot/walled-garden',
            default => throw new RouterException("No path mapping for component {$key}"),
        };
    }

    /**
     * Identity field used to match a desired entry to an existing row.
     *
     * @param  array<string, mixed>  $entry
     */
    protected function matchKey(array $entry): string
    {
        foreach (['dst-host', 'name', 'interface', 'address'] as $candidate) {
            if (isset($entry[$candidate])) {
                return $candidate;
            }
        }

        return 'name';
    }

    /**
     * @param  array<int, mixed>  $existingRows
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>|null
     */
    protected function findMatch(string $component, array $existingRows, array $entry): ?array
    {
        if ($component === 'dns') {
            // Singleton settings row: prefer a row that already allows
            // remote requests, else the first row to update in place.
            foreach ($existingRows as $row) {
                if (is_array($row) && ($row['allow-remote-requests'] ?? null) === 'yes') {
                    return $row;
                }
            }

            foreach ($existingRows as $row) {
                if (is_array($row)) {
                    return $row;
                }
            }

            return null;
        }

        $key = $this->matchKey($entry);
        $needle = $entry[$key] ?? null;

        foreach ($existingRows as $row) {
            if (is_array($row) && $needle !== null && ($row[$key] ?? null) === $needle) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $desired
     */
    protected function matches(array $existing, array $desired, ?string $skipKey = null): bool
    {
        foreach ($desired as $key => $value) {
            if ($key === 'name' || $key === $skipKey) {
                continue; // identity field, matched already
            }
            if (array_key_exists($key, $existing) && (string) $existing[$key] !== (string) $value) {
                return false;
            }
        }

        return true;
    }
}
