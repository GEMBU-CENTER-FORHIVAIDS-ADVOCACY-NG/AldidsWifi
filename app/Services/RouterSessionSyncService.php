<?php

namespace App\Services;

use App\Enums\VoucherStatus;
use App\Models\HourlyActiveSession;
use App\Models\Router;
use App\Models\TenantSetting;
use App\Models\Voucher;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Support\ActivityLogger;
use App\Support\RateLimitBuilder;
use Illuminate\Support\Facades\Cache;

/**
 * Pull sync (router -> app): active hotspot/Userman sessions mark
 * vouchers active; router-disabled users mark vouchers disabled.
 * Read-only towards the router; idempotent.
 *
 * Caller must set the tenant context (commands do per tenant).
 */
class RouterSessionSyncService
{
    public function __construct(
        protected RouterClientFactory $factory,
        protected RateLimitBuilder $rateLimits,
    ) {}

    /**
     * @return array{checked: int, activated: int, disabled: int, usage_updated: int, mac_mismatch_disabled: int}
     */
    public function sync(Router $router, ?RouterClient $client = null): array
    {
        if ($router->isDisconnected()) {
            return ['checked' => 0, 'activated' => 0, 'disabled' => 0, 'usage_updated' => 0, 'mac_mismatch_disabled' => 0];
        }

        $client ??= $this->factory->make($router);

        $active = []; // username => mac|null

        foreach ($this->rows($client, '/ip/hotspot/active') as $row) {
            $user = $row['user'] ?? $row['name'] ?? null;
            if (is_string($user) && $user !== '') {
                $active[$user] = $row['mac-address'] ?? $row['mac'] ?? null;
            }
        }

        foreach ($this->rows($client, '/tool/user-manager/session') as $row) {
            if (($row['active'] ?? null) !== 'true') {
                continue;
            }
            $user = $row['user'] ?? null;
            if (is_string($user) && $user !== '' && ! isset($active[$user])) {
                $active[$user] = $row['calling-station-id'] ?? null;
            }
        }

        $disabledCodes = [];
        foreach ($this->rows($client, '/ip/hotspot/user') as $row) {
            $disabled = strtolower((string) ($row['disabled'] ?? ''));
            if (($row['name'] ?? null) && in_array($disabled, ['yes', 'true'], true)) {
                $disabledCodes[] = (string) $row['name'];
            }
        }

        $codes = array_values(array_unique(array_merge(array_keys($active), $disabledCodes)));
        $counts = ['checked' => 0, 'activated' => 0, 'disabled' => 0, 'usage_updated' => 0, 'mac_mismatch_disabled' => 0];
        $macBinding = (bool) $router->tenant?->setting('mac_binding_enabled', false);

        $this->recordHourlyActive($router, count($active));

        if ($codes === []) {
            return $counts;
        }

        $vouchers = Voucher::query()
            ->where('team_id', $router->team_id)
            ->whereIn('code', $codes)
            ->whereIn('status', [VoucherStatus::Unused->value, VoucherStatus::Sold->value, VoucherStatus::Active->value])
            ->get();

        foreach ($vouchers as $voucher) {
            $counts['checked']++;

            if (in_array($voucher->code, $disabledCodes, true)) {
                if ($voucher->status !== VoucherStatus::Disabled) {
                    $voucher->update(['status' => VoucherStatus::Disabled]);
                    $counts['disabled']++;
                }

                continue;
            }

            // MAC binding (tenant setting): a voucher activated on one
            // device must not be used from another MAC. Shared-user
            // plans are exempt. Disables locally and on the router.
            $seenMac = $active[$voucher->code] ?? null;
            $sharedUsers = (int) $voucher->plan->shared_users;

            if ($macBinding && $sharedUsers <= 1 && $voucher->mac_address && is_string($seenMac) && $seenMac !== ''
                && strcasecmp($voucher->mac_address, $seenMac) !== 0) {
                $expectedMac = $voucher->mac_address;
                $voucher->update(['status' => VoucherStatus::Disabled]);
                $counts['disabled']++;
                $counts['mac_mismatch_disabled']++;

                try {
                    app(RouterProvisioner::class)->disable($voucher);
                } catch (\Throwable) {
                    // Best effort: app-side disable already recorded.
                }

                app(ActivityLogger::class)->log('voucher.mac_mismatch_disabled', $router->tenant, null, $voucher, [
                    'expected_mac' => $expectedMac,
                    'seen_mac' => $seenMac,
                ]);

                continue;
            }

            if (isset($active[$voucher->code]) && $voucher->status !== VoucherStatus::Active) {
                $voucher->update([
                    'status' => VoucherStatus::Active,
                    'activated_at' => $voucher->activated_at ?? now(),
                    'mac_address' => $voucher->mac_address ?? $active[$voucher->code],
                ]);
                $counts['activated']++;
            }
        }

        // Usage figures from User Manager (download+upload, uptime),
        // shown on the public ticket-status page.
        $usageByUser = collect($this->rows($client, '/tool/user-manager/user'))
            ->mapWithKeys(function (array $row) {
                $username = $row['username'] ?? null;

                return is_string($username) && $username !== '' ? [$username => $row] : [];
            });

        if ($usageByUser->isNotEmpty()) {
            $usageVouchers = Voucher::query()
                ->where('team_id', $router->team_id)
                ->whereIn('code', $usageByUser->keys()->all())
                ->get();

            foreach ($usageVouchers as $voucher) {
                $row = $usageByUser->get($voucher->code);
                $dataUsed = (int) ($row['download-used'] ?? 0) + (int) ($row['upload-used'] ?? 0);
                $uptimeMinutes = $this->rateLimits->parseDuration((string) ($row['uptime-used'] ?? ''));

                $updates = [];
                if ($dataUsed !== (int) $voucher->data_used_bytes) {
                    $updates['data_used_bytes'] = $dataUsed;
                }
                if ($uptimeMinutes !== null && $uptimeMinutes * 60 !== (int) $voucher->uptime_used_seconds) {
                    $updates['uptime_used_seconds'] = $uptimeMinutes * 60;
                }

                if ($updates !== []) {
                    $voucher->update($updates);
                    $counts['usage_updated']++;
                }
            }
        }

        TenantSetting::put($router->team_id, 'last_session_sync_at', now()->toISOString());
        TenantSetting::put($router->team_id, 'last_active_sessions', (string) count($active));

        return $counts;
    }

    /**
     * Record the highest simultaneous-session count seen this hour
     * (peak-hours analytics on the dashboard).
     */
    protected function recordHourlyActive(Router $router, int $activeCount): void
    {
        try {
            $hour = now()->startOfHour();

            $existing = HourlyActiveSession::query()
                ->where('team_id', $router->team_id)
                ->where('router_id', $router->id)
                ->where('hour', $hour)
                ->first();

            HourlyActiveSession::query()->updateOrCreate(
                [
                    'team_id' => $router->team_id,
                    'router_id' => $router->id,
                    'hour' => $hour,
                ],
                [
                    'active_count' => max($existing ? $existing->active_count : 0, $activeCount),
                ],
            );
        } catch (\Throwable) {
            // Analytics must never break session sync.
        }
    }

    /**
     * Live active sessions from hotspot + Userman (for the Router
     * page session table). Read-only.
     *
     * @return array<int, array{username: string, source: string, sessionId: string|null, ip: string|null, mac: string|null, uptime: string|null, bytesIn: string|null, bytesOut: string|null}>
     */
    public function listActiveSessions(Router $router, ?RouterClient $client = null): array
    {
        $client ??= $this->factory->make($router);
        $sessions = [];

        foreach ($this->rows($client, '/ip/hotspot/active') as $row) {
            $sessions[] = [
                'username' => $this->stringOrNull($row['user'] ?? $row['name'] ?? null) ?? '?',
                'source' => 'hotspot',
                'sessionId' => $this->stringOrNull($row['.id'] ?? null),
                'ip' => $this->stringOrNull($row['address'] ?? $row['ip'] ?? null),
                'mac' => $this->stringOrNull($row['mac-address'] ?? $row['mac'] ?? null),
                'uptime' => $this->stringOrNull($row['uptime'] ?? null),
                'bytesIn' => $this->stringOrNull($row['bytes-in'] ?? null),
                'bytesOut' => $this->stringOrNull($row['bytes-out'] ?? null),
            ];
        }

        foreach ($this->rows($client, '/tool/user-manager/session') as $row) {
            if (($row['active'] ?? null) !== 'true') {
                continue;
            }
            $sessions[] = [
                'username' => $this->stringOrNull($row['user'] ?? null) ?? '?',
                'source' => 'userman',
                'sessionId' => $this->stringOrNull($row['.id'] ?? null),
                'ip' => $this->stringOrNull($row['user-ip'] ?? null),
                'mac' => $this->stringOrNull($row['calling-station-id'] ?? null),
                'uptime' => $this->stringOrNull($row['uptime'] ?? null),
                'bytesIn' => $this->stringOrNull($row['download'] ?? null),
                'bytesOut' => $this->stringOrNull($row['upload'] ?? null),
            ];
        }

        return $sessions;
    }

    /**
     * Kick a session under the per-router write lock: hotspot active
     * rows are removed directly; Userman (RADIUS) sessions end by
     * disabling the Userman user (there is no session-remove command
     * for accounting sessions), so the account stays disabled until
     * staff re-enable it.
     */
    public function kick(Router $router, string $source, ?string $sessionId, ?string $username = null, ?RouterClient $client = null): bool
    {
        $client ??= $this->factory->make($router);

        return Cache::lock($router->lockKey(), 60)->block(
            10,
            fn () => $this->kickLocked($client, $source, $sessionId, $username),
        );
    }

    protected function kickLocked(RouterClient $client, string $source, ?string $sessionId, ?string $username): bool
    {
        if ($source === 'hotspot' && $sessionId) {
            $client->delete('/ip/hotspot/active/'.$sessionId);

            return true;
        }

        if ($source === 'userman' && $username) {
            foreach ($this->rows($client, '/tool/user-manager/user') as $row) {
                if (($row['username'] ?? null) === $username && ! empty($row['.id'])) {
                    $client->put('/tool/user-manager/user/'.$row['.id'], ['disabled' => 'yes']);

                    return true;
                }
            }
        }

        return false;
    }

    protected function stringOrNull(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function rows(RouterClient $client, string $path): array
    {
        try {
            $result = $client->get($path);
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($result)) {
            return [];
        }

        if ($result !== [] && ! array_is_list($result)) {
            return [$result];
        }

        return array_values(array_filter($result, 'is_array'));
    }
}
